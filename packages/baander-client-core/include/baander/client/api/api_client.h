#pragma once

#include "baander/client/api/answer.h"
#include "baander/client/api/failure.h"
#include "baander/client/api/tokens.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/base/url.h"
#include "baander/client/platform/http.h"
#include "baander/client/platform/keys.h"

#include <cstdint>
#include <deque>
#include <functional>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What a request shows the server about its sender. */
enum class Credentials {
    None,
    /** A proof of the client's key, as sign-in needs it. */
    Key,
    /** The access token, with a proof bound to it. */
    Member,
};

struct ApiRequest
{
    std::string method = "GET";
    /** A path on the server or a whole address. One of another server gets no credentials. */
    std::string path;
    std::string body;
    std::string contentType;
    Credentials credentials = Credentials::Member;
    /** Replace the ones the client sets. */
    HttpHeaders headers;
    milliseconds inactivityTimeout{0};
    /** A request with credentials or a body is never redirected, whatever this says. */
    bool followRedirects = true;
    std::size_t maximumBody = kMaximumBody;
    /** Takes the body of a 2xx answer. Any other answer arrives whole. */
    std::shared_ptr<HttpSink> sink;
    /**
     * Gives up its place: such requests are signed one at a time, each when the loop has nothing else to do, and they
     * take at most two thirds of the connections, so that no other request waits for one of them to end.
     */
    bool canWait = false;
};

ApiRequest jsonRequest(std::string method, std::string path, const Json &body);

/**
 * Talks to one server for one signed-in member. It signs every request with a fresh DPoP proof,
 * keeps the server's next nonce, answers `use_dpop_nonce` with one retry, and refreshes the access
 * token once for all requests that wait for it: shortly before it expires, or after a 401.
 *
 * Requests with credentials or a body are never redirected, because a redirect would carry them to
 * whatever address the answer names. Answers arrive after send() has returned.
 */
class ApiClient
{
public:
    using Callback = std::function<void(const ApiAnswer &)>;
    using RequestId = std::uint64_t;

    ApiClient(Loop &loop, Http &http);
    ApiClient(const ApiClient &) = delete;
    ApiClient &operator=(const ApiClient &) = delete;

    void setServer(Url server) { server_ = std::move(server); }
    const Url &server() const { return server_; }

    /** The name this client has at the server's OAuth endpoints. */
    void setOAuthClient(std::string clientId) { clientId_ = std::move(clientId); }
    /** The endpoint that refreshes is the one that gave the tokens, and it answers in the same shape. */
    void setTokenShape(TokenShape shape) { shape_ = shape; }

    /** Another key means another account: nothing the earlier one started is sent or stored under it. */
    void setKey(std::shared_ptr<DpopKey> key);
    const std::shared_ptr<DpopKey> &key() const { return key_; }

    void setTokens(Tokens tokens) { tokens_ = std::move(tokens); }
    const Tokens &tokens() const { return tokens_; }

    void setNonce(std::string nonce) { nonce_ = std::move(nonce); }
    const std::string &nonce() const { return nonce_; }

    /** For requests that name none, refreshes included. */
    void setInactivityTimeout(milliseconds timeout) { inactivityTimeout_ = timeout; }

    RequestId send(ApiRequest request, Callback callback);
    /** Posts to the OAuth token endpoint, with a proof and no access token. */
    RequestId requestToken(const Json &parameters, Callback callback);
    /** Asks whether the server takes requests. One that is silent for five seconds or shutting down does not. */
    RequestId checkLive(std::function<void(bool live)> callback);
    /**
     * Asks whether a Bånder server is at the address, before anybody signs in there. The answer is what is
     * wrong, or nothing. A redirect counts as another address, because a sign-in would not follow it.
     */
    RequestId checkServer(std::function<void(const std::optional<Failure> &problem)> callback);
    /** No callback follows, and an unknown or finished request is ignored. */
    void cancel(RequestId id);
    /** How many requests can be on their way to the server at once. */
    std::size_t connections() const { return http_.connections(); }
    /** Cancels the request when the connection goes, which may be after this client has gone. */
    [[nodiscard]] Connection cancelAtEnd(RequestId id);

    /** Emitted before the requests that waited for the new tokens are sent. */
    Signal<> tokensChanged;
    /** The code and the server's words when it will not refresh these tokens again: the member has to sign in. */
    Signal<const std::string &, const std::string &> refreshRejected;

private:
    struct Request;
    using RequestPtr = std::shared_ptr<Request>;
    /** Gets the answer that failed the refresh, or nothing when there are new tokens. */
    using RefreshWaiter = std::function<void(const ApiAnswer *failure)>;

    RequestPtr find(RequestId id) const;
    void dispatch(const RequestPtr &request);
    void start(const RequestPtr &request);
    void signAndSend(const RequestPtr &request);
    void sendNextInLine();
    /** Goes on with the line when there is somebody in it and a place on the way. */
    void moveLine();
    /** Gives the place of a request that is not on its way any more to the next one in the line. */
    void leaveWay(Request &request);
    void startAfterRefresh(const RequestPtr &request);
    void answered(const RequestPtr &request, HttpResult result);
    void refuse(const RequestPtr &request, NotSent reason, std::string detail);
    void finish(const RequestPtr &request, const ApiAnswer &answer);

    bool tokensNeedRefresh() const;
    void refresh(RefreshWaiter waiter);
    void refreshed(const ApiAnswer &answer);

    Loop &loop_;
    Http &http_;
    Url server_;
    std::string clientId_;
    TokenShape shape_ = TokenShape::OAuth;
    std::shared_ptr<DpopKey> key_;
    Tokens tokens_;
    std::string nonce_;
    milliseconds inactivityTimeout_{0};

    RequestId lastRequest_ = 0;
    std::map<RequestId, RequestPtr> requests_;
    /** The requests that wait for their signature. One that was cancelled meanwhile is not among `requests_` any more. */
    std::deque<RequestId> line_;
    /** How many requests of the line have been sent and not answered. */
    std::size_t onTheirWay_ = 0;
    /** A timer that is due runs after every task of the loop that waits. */
    Timer nextInLine_{loop_, [this] { sendNextInLine(); }};
    bool refreshing_ = false;
    std::vector<RefreshWaiter> refreshWaiters_;
    Scope scope_;
};

} // namespace baander::client
