#include "baander/client/api/api_client.h"

#include "baander/client/auth/dpop_proof.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr seconds kLiveTimeout{5};
/** The other requests wait for a refresh. The server takes the same refresh token again for a while after a lost answer. */
constexpr seconds kTokenTimeout{10};
/** A token that expires within this time is refreshed. */
constexpr seconds kRefreshLeeway{30};

bool isRedirect(int status)
{
    return status == 301 || status == 302 || status == 303 || status == 307 || status == 308;
}

void setHeader(HttpHeaders &headers, std::string_view name, std::string value)
{
    std::erase_if(headers, [name](const auto &header) { return equalsIgnoringCase(header.first, name); });
    headers.emplace_back(name, std::move(value));
}

/** What every Bånder server answers to anybody. */
ApiRequest liveRequest()
{
    ApiRequest request;
    request.path = "/live";
    request.credentials = Credentials::None;
    request.inactivityTimeout = kLiveTimeout;
    return request;
}

/** Without its query, which can hold a signature. */
std::string redirectTarget(const Url &asked, std::string_view location)
{
    const auto target = Url::parse(location);
    if (!target) return "an address that cannot be read";
    const Url resolved = asked.resolved(*target);
    return resolved.origin() != asked.origin() ? resolved.origin() : resolved.withoutUserInfo().withoutQueryAndFragment().text();
}

} // namespace

struct ApiClient::Request
{
    RequestId id = 0;
    ApiRequest request;
    Url url;
    Callback callback;
    /** The key of the account that made the request; every sign-in has its own. */
    std::shared_ptr<DpopKey> key;
    std::string usedAccessToken;
    bool nonceRetried = false;
    bool refreshRetried = false;
    /** Whether it holds one of the places of the requests that can wait. */
    bool onItsWay = false;
    HttpHead head;
    std::unique_ptr<HttpCall> call;
};

ApiRequest jsonRequest(std::string method, std::string path, const Json &body)
{
    ApiRequest request;
    request.method = std::move(method);
    request.path = std::move(path);
    request.body = body.dump();
    request.contentType = "application/json";
    return request;
}

ApiClient::ApiClient(Loop &loop, Http &http) : loop_(loop), http_(http) {}

void ApiClient::setKey(std::shared_ptr<DpopKey> key)
{
    if (key_ == key) return;
    key_ = std::move(key);
    // The refresh on its way is the earlier account's, and its answer is ignored.
    refreshing_ = false;
    if (refreshWaiters_.empty()) return;
    scope_.post(loop_, [waiters = std::exchange(refreshWaiters_, {})] {
        ApiAnswer answer;
        answer.notSent = NotSent::AccountChanged;
        for (const RefreshWaiter &waiter : waiters) waiter(&answer);
    });
}

ApiClient::RequestId ApiClient::send(ApiRequest request, Callback callback)
{
    loop_.checkThread();
    auto pending = std::make_shared<Request>();
    pending->id = ++lastRequest_;
    pending->request = std::move(request);
    pending->callback = std::move(callback);
    pending->key = key_;
    if (const auto path = Url::parse(pending->request.path)) pending->url = server_.resolved(*path);
    if (pending->url.origin() != server_.origin()) pending->request.credentials = Credentials::None;
    requests_.emplace(pending->id, pending);
    dispatch(pending);
    return pending->id;
}

ApiClient::RequestId ApiClient::requestToken(const Json &parameters, Callback callback)
{
    ApiRequest request = jsonRequest("POST", "/api/oauth/token", parameters);
    request.credentials = Credentials::Key;
    request.inactivityTimeout = kTokenTimeout;
    return send(std::move(request), std::move(callback));
}

ApiClient::RequestId ApiClient::checkLive(std::function<void(bool live)> callback)
{
    return send(liveRequest(), [callback = std::move(callback)](const ApiAnswer &answer) {
        callback(answer.ok() && !answer.json()["draining"].boolean());
    });
}

ApiClient::RequestId ApiClient::checkServer(std::function<void(const std::optional<Failure> &problem)> callback)
{
    ApiRequest request = liveRequest();
    request.followRedirects = false;
    return send(std::move(request), [this, callback = std::move(callback)](const ApiAnswer &answer) {
        if (answer.ok() && answer.json()["status"].string() == "alive" && answer.json()["checks"].isArray()) return callback(std::nullopt);
        const bool answered = answer.error == HttpError::None && answer.notSent == NotSent::None && answer.movedTo.empty();
        // A proxy whose server is away has a transient status, and the server may be a Bånder server.
        if (!answered || isTransientStatus(answer.status)) return callback(failureOf(answer, loop_.wallNow()));
        callback(failure("no_baander_server", "There is no Bånder server at this address."));
    });
}

void ApiClient::cancel(RequestId id)
{
    if (const RequestPtr request = find(id)) leaveWay(*request);
    requests_.erase(id);
}

Connection ApiClient::cancelAtEnd(RequestId id)
{
    return Connection(scope_.callback([this, id] { cancel(id); }));
}

ApiClient::RequestPtr ApiClient::find(RequestId id) const
{
    const auto found = requests_.find(id);
    return found == requests_.end() ? nullptr : found->second;
}

bool ApiClient::tokensNeedRefresh() const
{
    if (tokens_.refreshToken.empty()) return false;
    return tokens_.accessToken.empty() || !tokens_.expiresAt || *tokens_.expiresAt <= loop_.wallNow() + kRefreshLeeway;
}

void ApiClient::dispatch(const RequestPtr &request)
{
    if (request->request.credentials != Credentials::Member) return start(request);
    if (tokens_.empty()) return refuse(request, NotSent::SignedOut, {});
    if (!key_ || !tokensNeedRefresh()) return start(request);
    startAfterRefresh(request);
}

void ApiClient::startAfterRefresh(const RequestPtr &request)
{
    refresh([this, request](const ApiAnswer *failure) {
        if (failure != nullptr) finish(request, *failure);
        else if (find(request->id)) start(request);
    });
}

void ApiClient::start(const RequestPtr &request)
{
    if (!request->request.canWait) return signAndSend(request);
    line_.push_back(request->id);
    moveLine();
}

void ApiClient::moveLine()
{
    // Two of six connections stay free for a page, which often asks for two things at once.
    const std::size_t most = std::max<std::size_t>(1, http_.connections() * 2 / 3);
    if (!line_.empty() && onTheirWay_ < most && !nextInLine_.isActive()) nextInLine_.start(milliseconds(0));
}

void ApiClient::leaveWay(Request &request)
{
    if (!std::exchange(request.onItsWay, false)) return;
    --onTheirWay_;
    moveLine();
}

void ApiClient::sendNextInLine()
{
    RequestPtr next;
    while (!next && !line_.empty()) {
        next = find(line_.front());
        line_.pop_front();
    }
    if (next) {
        next->onItsWay = true;
        ++onTheirWay_;
        signAndSend(next);
    }
    // Behind the timers that have become due during the signature.
    moveLine();
}

void ApiClient::signAndSend(const RequestPtr &request)
{
    const ApiRequest &asked = request->request;
    if (!request->url.isHttp()) return refuse(request, NotSent::NoServer, {});

    HttpRequest http;
    http.method = asked.method;
    http.url = request->url;
    http.body = asked.body;
    http.followRedirects = asked.followRedirects && asked.credentials == Credentials::None && asked.body.empty();
    http.inactivityTimeout = asked.inactivityTimeout > milliseconds(0) ? asked.inactivityTimeout : inactivityTimeout_;
    http.maximumBody = asked.maximumBody;
    http.sink = asked.sink;
    http.headers = {{"Accept", "application/json"}};
    if (!asked.contentType.empty()) http.headers.emplace_back("Content-Type", asked.contentType);
    for (const auto &[name, value] : asked.headers) setHeader(http.headers, name, value);

    if (asked.credentials != Credentials::None) {
        if (request->key != key_) return refuse(request, NotSent::AccountChanged, {});
        if (!key_) return refuse(request, NotSent::KeyFailed, {});
        request->usedAccessToken = asked.credentials == Credentials::Member ? tokens_.accessToken : std::string();
        auto proof = dpopProof(*key_, {
            .method = asked.method,
            .url = request->url,
            .accessToken = request->usedAccessToken,
            .nonce = nonce_,
            .id = loop_.uuid(),
            .issuedAt = loop_.wallNow(),
        });
        if (!proof) return refuse(request, NotSent::KeyFailed, std::move(proof.error()));
        setHeader(http.headers, "DPoP", std::move(*proof));
        if (!request->usedAccessToken.empty()) setHeader(http.headers, "Authorization", "DPoP " + request->usedAccessToken);
    }

    request->head = {};
    // The call belongs to the request and the request to this client, so neither handler outlives them.
    request->call = http_.start(std::move(http), {
        .head = [this, id = request->id](const HttpHead &head) {
            const RequestPtr current = find(id);
            current->head = head;
            const std::string_view nonce = headerValue(head.headers, "DPoP-Nonce");
            if (!nonce.empty() && current->url.origin() == server_.origin()) nonce_ = nonce;
            const bool success = head.status >= 200 && head.status < 300;
            if (current->request.sink) current->call->receive(success ? HttpBody::Sink : HttpBody::Memory);
        },
        .done = [this, id = request->id](HttpResult result) { answered(find(id), std::move(result)); },
    });
}

void ApiClient::answered(const RequestPtr &request, HttpResult result)
{
    leaveWay(*request);
    ApiAnswer answer;
    answer.status = request->head.status;
    answer.headers = std::move(request->head.headers);
    answer.body = std::move(result.body);
    answer.error = result.error;
    answer.detail = std::move(result.detail);
    answer.server = request->url.origin();
    if (isRedirect(answer.status)) answer.movedTo = redirectTarget(request->url, answer.header("Location"));

    const Credentials credentials = request->request.credentials;
    if (answer.status == 400 && credentials != Credentials::None && !request->nonceRetried
        && !answer.header("DPoP-Nonce").empty() && answer.oauthError() == "use_dpop_nonce") {
        request->nonceRetried = true;
        return start(request);
    }
    if (answer.status == 401 && credentials == Credentials::Member && !request->refreshRetried) {
        // Another request may have brought new tokens while this one was on its way.
        const bool renewed = !tokens_.accessToken.empty() && tokens_.accessToken != request->usedAccessToken;
        if (renewed || !tokens_.refreshToken.empty()) request->refreshRetried = true;
        if (renewed) return start(request);
        if (!tokens_.refreshToken.empty() && key_) return startAfterRefresh(request);
    }
    finish(request, answer);
}

void ApiClient::refuse(const RequestPtr &request, NotSent reason, std::string detail)
{
    ApiAnswer answer;
    answer.notSent = reason;
    answer.detail = std::move(detail);
    scope_.post(loop_, [this, request, answer = std::move(answer)] { finish(request, answer); });
}

void ApiClient::finish(const RequestPtr &request, const ApiAnswer &answer)
{
    leaveWay(*request);
    // The callback may destroy this client.
    if (requests_.erase(request->id) > 0) request->callback(answer);
}

void ApiClient::refresh(RefreshWaiter waiter)
{
    refreshWaiters_.push_back(scope_.callback(std::move(waiter)));
    if (std::exchange(refreshing_, true)) return;

    // An answer that arrives after another account signed in belongs to nobody.
    const auto answered = [this, key = key_](const ApiAnswer &answer) {
        if (key == key_) refreshed(answer);
    };
    if (shape_ == TokenShape::FirstParty) {
        ApiRequest request = jsonRequest("POST", "/api/auth/refresh", Json::object({{"refreshToken", tokens_.refreshToken}}));
        request.credentials = Credentials::Key;
        request.inactivityTimeout = kTokenTimeout;
        send(std::move(request), answered);
        return;
    }
    Json parameters = Json::object({{"grant_type", "refresh_token"}, {"refresh_token", tokens_.refreshToken}});
    if (!clientId_.empty()) parameters.set("client_id", clientId_);
    requestToken(parameters, answered);
}

void ApiClient::refreshed(const ApiAnswer &answer)
{
    // A listener or a waiting request may destroy this client.
    const std::vector<RefreshWaiter> waiters = std::exchange(refreshWaiters_, {});
    refreshing_ = false;
    ApiAnswer failure = answer;
    bool renewed = false;
    if (answer.ok()) {
        if (auto tokens = tokensFromAnswer(shape_, answer.json(), loop_.wallNow(), tokens_.refreshToken)) {
            tokens_ = std::move(*tokens);
            renewed = true;
            tokensChanged();
        } else {
            failure.error = HttpError::Invalid;
            failure.detail = tokens.error();
        }
    } else {
        const std::string code = answer.oauthError();
        const bool rejected = code == "invalid_grant" || code == "invalid_client" || code == "unauthorized_client"
            || (shape_ == TokenShape::FirstParty && answer.status == 401 && answer.isFromBaander());
        const std::string description = answer.oauthErrorDescription();
        if (rejected) {
            refreshRejected(shape_ == TokenShape::FirstParty ? "refresh_rejected" : code,
                            !description.empty() ? description : answer.json()["error"]["message"].string());
        }
    }
    for (const RefreshWaiter &waiter : waiters) waiter(renewed ? nullptr : &failure);
}

} // namespace baander::client
