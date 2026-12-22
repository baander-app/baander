#include "baander/client/auth/device_flow.h"

#include "baander/client/api/failure.h"

#include <algorithm>
#include <tuple>

namespace baander::client {

namespace {

constexpr seconds kRetryInterval{5};
constexpr seconds kSlowDown{5};
constexpr std::int64_t kLongestTime = 86'400;

/** 0 for what is no time. */
seconds timeOf(const Json &value)
{
    return seconds(std::clamp<std::int64_t>(value.integer(), 0, kLongestTime));
}

} // namespace

DeviceFlow::DeviceFlow(Loop &loop, ApiClient &api, KeyStorage &keys, MemberStore &members, Client client)
    : loop_(loop), api_(api), keys_(keys), members_(members), client_(std::move(client))
    , pollTimer_(loop, [this] { poll(); })
    , expiryTimer_(loop, [this] { if (state_ == State::WaitingForApproval) requestCode(); })
    , retryTimer_(loop, [this] { retryNow(); })
{
    api_.setOAuthClient(client_.id);
}

DeviceFlow::~DeviceFlow()
{
    api_.setTokens({});
    api_.setKey(nullptr);
}

void DeviceFlow::startNewMemberSignIn()
{
    cancel();
    auto key = PendingKey::create(keys_, loop_);
    if (!key) return fail(key.error());
    newKey_.emplace(std::move(*key));
    start(newKey_->key());
}

void DeviceFlow::startReapproval(std::string memberId)
{
    cancel();
    memberId_ = std::move(memberId);
    const auto member = members_.find(memberId_);
    if (!member) return fail("The member entry does not exist.");
    auto key = keys_.load(member->key);
    if (!key) return fail(key.error());
    start(std::move(*key));
}

void DeviceFlow::retryNow()
{
    if (state_ == State::ServerUnreachable) {
        retryTimer_.stop();
        (this->*std::exchange(retryStep_, nullptr))();
    } else if (state_ == State::Idle || state_ == State::Failed || state_ == State::SubjectMismatch) {
        if (memberId_.empty()) startNewMemberSignIn();
        else startReapproval(memberId_);
    }
}

void DeviceFlow::cancel()
{
    release();
    memberId_.clear();
    change(error_, {}, errorChanged);
    change(notice_, {}, noticeChanged);
    change(mismatchDisplayName_, {}, mismatchChanged);
    change(state_, State::Idle, stateChanged);
}

void DeviceFlow::setActive(bool active)
{
    if (std::exchange(active_, active) == active) return;
    if (!active) return pause();
    if (retryStep_ != nullptr) return retryNow();
    if (deviceCode_.empty()) return;
    if (loop_.now() >= codeExpires_) return requestCode();
    resume();
}

void DeviceFlow::start(std::shared_ptr<DpopKey> key)
{
    api_.setKey(std::move(key));
    requestCode();
}

void DeviceFlow::requestCode()
{
    clearCode();
    if (api_.server().origin().empty()) return fail("No server address is configured.");
    change(error_, {}, errorChanged);
    change(state_, State::RequestingCode, stateChanged);
    ApiRequest request = jsonRequest("POST", "/api/oauth/device/authorize", Json::object({
        {"client_id", client_.id},
        {"scope", client_.scopes},
        {"device_name", client_.deviceName},
    }));
    request.credentials = Credentials::Key;
    send(std::move(request), &DeviceFlow::showCode);
}

void DeviceFlow::showCode(const ApiAnswer &answer)
{
    if (isUnreachable(answer, &DeviceFlow::requestCode)) return;
    if (!answer.ok()) return fail(failureOf(answer, loop_.wallNow()).message);
    const Json &json = answer.json();
    Code code{
        .userCode = json["user_code"].string(),
        .verificationUri = json["verification_uri"].string(),
        .verificationUriComplete = json["verification_uri_complete"].maybeString().value_or(json["verification_uri"].string()),
        .qr = {},
    };
    deviceCode_ = json["device_code"].string();
    const seconds lifetime = timeOf(json["expires_in"]);
    interval_ = timeOf(json["interval"]);
    if (deviceCode_.empty() || code.userCode.empty() || code.verificationUri.empty() || lifetime == seconds(0) || interval_ == seconds(0)) {
        return fail("The server's sign-in response is incomplete.");
    }
    auto qr = qrCode(code.verificationUriComplete);
    if (!qr) return fail(qr.error());
    code.qr = std::move(*qr);

    code_ = std::move(code);
    codeExpires_ = loop_.now() + lifetime;
    codeChanged();
    change(state_, State::WaitingForApproval, stateChanged);
    pollDue_ = loop_.now() + interval_;
    if (active_) resume();
}

void DeviceFlow::poll()
{
    pollDue_.reset();
    change(error_, {}, errorChanged);
    change(state_, State::WaitingForApproval, stateChanged);
    request_.restart();
    api_.requestToken(Json::object({
        {"grant_type", "urn:ietf:params:oauth:grant-type:device_code"},
        {"client_id", client_.id},
        {"device_code", deviceCode_},
    }), request_.callback([this](const ApiAnswer &answer) { polled(answer); }));
}

void DeviceFlow::polled(const ApiAnswer &answer)
{
    if (isUnreachable(answer, &DeviceFlow::poll)) return;
    if (answer.ok()) {
        auto tokens = tokensFromAnswer(TokenShape::OAuth, answer.json(), loop_.wallNow());
        if (!tokens) return fail(tokens.error());
        api_.setTokens(std::move(*tokens));
        // The code has done its work, so its end does not matter any more.
        deviceCode_.clear();
        expiryTimer_.stop();
        return identify();
    }
    const std::string error = answer.oauthError();
    if (error == "authorization_pending") return schedulePoll();
    if (error == "slow_down") {
        interval_ += kSlowDown;
        codeChanged();
        return schedulePoll();
    }
    if (error == "expired_token") return requestCode();
    if (error == "access_denied") {
        change(notice_, "The sign-in request was denied. Showing a new code.", noticeChanged);
        return requestCode();
    }
    fail(failureOf(answer, loop_.wallNow()).message);
}

void DeviceFlow::identify()
{
    change(error_, {}, errorChanged);
    change(state_, State::WaitingForApproval, stateChanged);
    ApiRequest request;
    request.path = "/api/auth/me";
    send(std::move(request), &DeviceFlow::identified);
}

void DeviceFlow::identified(const ApiAnswer &answer)
{
    if (isUnreachable(answer, &DeviceFlow::identify)) return;
    if (!answer.ok()) return fail(failureOf(answer, loop_.wallNow()).message);
    const Json &data = answer.json()["data"];
    Member approved;
    approved.subject = data["publicId"].string();
    if (approved.subject.empty()) return fail("The approved account has no public id.");
    approved.displayName = data["name"].maybeString().value_or(approved.subject);
    approved.avatar = data["avatar"].maybeString().value_or(data["avatarUrl"].string());

    if (!memberId_.empty()) {
        const auto expected = members_.find(memberId_);
        if (!expected) return fail("The member entry no longer exists.");
        if (expected->subject != approved.subject) return refuseMismatch(*expected, approved);
    }
    const auto stored = store(std::move(approved));
    if (!stored) return fail(stored.error());
    release();
    change(notice_, {}, noticeChanged);
    change(state_, State::Completed, stateChanged);
    memberSignedIn(*stored);
}

std::expected<std::string, std::string> DeviceFlow::store(Member approved)
{
    const auto known = memberId_.empty() ? members_.findBySubject(approved.subject) : members_.find(memberId_);
    approved.id = known ? known->id : newKey_->ref().id;
    approved.key = newKey_ ? newKey_->ref() : known->key;
    const auto stored = (known ? std::expected<void, std::string>() : members_.add(approved))
        .and_then([&] { return members_.saveTokens(approved.id, api_.tokens()); })
        // A new member is announced again, with tokens this time.
        .and_then([&] { return members_.update(approved); });
    if (!stored) {
        if (!known) std::ignore = members_.remove(approved.id);
        return std::unexpected(stored.error());
    }
    if (newKey_) newKey_->keep();
    if (known && known->key != approved.key) std::ignore = keys_.remove(known->key);
    return approved.id;
}

void DeviceFlow::refuseMismatch(const Member &expected, const Member &approved)
{
    const Tokens &tokens = api_.tokens();
    api_.send(jsonRequest("POST", "/api/oauth/revoke", Json::object({
        {"token", tokens.refreshToken.empty() ? tokens.accessToken : tokens.refreshToken},
    })), [](const ApiAnswer &) {});
    release();
    change(mismatchDisplayName_, approved.displayName, mismatchChanged);
    change(state_, State::SubjectMismatch, stateChanged);
    subjectMismatch(expected.id, approved.subject, approved.displayName);
}

bool DeviceFlow::isUnreachable(const ApiAnswer &answer, Step step)
{
    if (answer.error == HttpError::None && answer.status != 503) return false;
    retryStep_ = step;
    std::string message = failureOf(answer, loop_.wallNow()).message;
    if (answer.error != HttpError::Unreachable) message = "The server cannot be reached: " + message;
    change(error_, message, errorChanged);
    change(state_, State::ServerUnreachable, stateChanged);
    if (active_) startTimer(retryTimer_, kRetryInterval);
    return true;
}

void DeviceFlow::fail(const std::string &message)
{
    release();
    change(error_, message, errorChanged);
    change(state_, State::Failed, stateChanged);
    failed(message);
}

void DeviceFlow::send(ApiRequest request, void (DeviceFlow::*answered)(const ApiAnswer &))
{
    request_.restart();
    api_.send(std::move(request), request_.callback([this, answered](const ApiAnswer &answer) { (this->*answered)(answer); }));
}

void DeviceFlow::release()
{
    request_.restart();
    pause();
    retryStep_ = nullptr;
    newKey_.reset();
    api_.setTokens({});
    api_.setKey(nullptr);
    clearCode();
}

void DeviceFlow::clearCode()
{
    pollTimer_.stop();
    expiryTimer_.stop();
    deviceCode_.clear();
    interval_ = seconds(0);
    if (!code_) return;
    code_.reset();
    codeChanged();
}

void DeviceFlow::schedulePoll()
{
    pollDue_ = loop_.now() + interval_;
    if (active_) startTimer(pollTimer_, interval_);
}

void DeviceFlow::resume()
{
    if (pollDue_) startTimer(pollTimer_, *pollDue_ - loop_.now());
    startTimer(expiryTimer_, codeExpires_ - loop_.now());
}

void DeviceFlow::pause()
{
    pollTimer_.stop();
    expiryTimer_.stop();
    retryTimer_.stop();
}

void DeviceFlow::startTimer(Timer &timer, milliseconds delay)
{
    timer.start(milliseconds(static_cast<std::int64_t>(static_cast<double>(std::max(delay, milliseconds(0)).count()) * timeScale_)));
}

} // namespace baander::client
