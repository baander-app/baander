#include "baander/client/auth/account_session.h"

#include "baander/client/auth/pending_key.h"
#include "baander/client/auth/server_address.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <tuple>
#include <utility>

namespace baander::client {

namespace {

using enum AccountOperation;

constexpr std::string_view kInvalidGuestLink =
    "This setup link is not valid. A newer link may have replaced it. Ask the person who sent it for a new link.";
constexpr std::string_view kInvalidClientRequest =
    "This sign-in request is not valid, so you can't continue. Go back to the app and try again.";
constexpr const char *kWrongDeviceCode = "Enter the 8-character code shown on your device.";
constexpr std::size_t kDeviceCodeLength = 8;

ApiRequest withFirstPartyHeader(ApiRequest request, Credentials credentials)
{
    request.credentials = credentials;
    request.headers.emplace_back("X-Requested-With", "XMLHttpRequest");
    return request;
}

ApiRequest bare(std::string method, std::string path, Credentials credentials = Credentials::Member)
{
    ApiRequest request;
    request.method = std::move(method);
    request.path = std::move(path);
    return withFirstPartyHeader(std::move(request), credentials);
}

ApiRequest post(std::string path, const Json &body, Credentials credentials = Credentials::Member)
{
    return withFirstPartyHeader(jsonRequest("POST", std::move(path), body), credentials);
}

const Json &dataOf(const ApiAnswer &answer)
{
    const Json &data = answer.json()["data"];
    return data.isObject() ? data : answer.json();
}

std::string noticeOf(const ApiAnswer &answer, const char *fallback)
{
    return answer.json()["data"]["message"].maybeString().value_or(fallback);
}

std::vector<std::string> stringsOf(const Json &list)
{
    std::vector<std::string> strings;
    for (const Json &item : list.items()) {
        if (auto text = item.maybeString()) strings.push_back(std::move(*text));
    }
    return strings;
}

Account accountOf(const Json &profile)
{
    return {
        .id = profile["publicId"].string(),
        .name = profile["name"].string(),
        .email = profile["email"].string(),
        .roles = stringsOf(profile["roles"]),
        .guest = profile["guest"].boolean(),
        .hasPassword = profile["hasPassword"].boolean(),
        .totpEnabled = profile["totpEnabled"].boolean(),
        .emailVerifiedAt = profile["emailVerifiedAt"].string(),
        // A profile that does not state it holds nobody back.
        .awaitsVerification = profile.contains("emailVerifiedAt") && profile["emailVerifiedAt"].isNull(),
        .pendingEmail = profile["pendingEmail"].string(),
        .guestExpiresAt = profile["guestExpiresAt"].string(),
    };
}

bool isPasswordLength(std::string_view password)
{
    const std::size_t count = characterCount(password);
    return count >= 8 && count <= 255;
}

/** The letters and digits of a code as a person typed it. */
std::string deviceUserCode(std::string_view text)
{
    std::string code;
    for (const char c : uppered(text)) {
        if ((c >= 'A' && c <= 'Z') || (c >= '0' && c <= '9')) code += c;
        if (code.size() == kDeviceCodeLength) break;
    }
    return code;
}

/** Why a setup link was refused, with a sentence in the failure when the server gave only the reason. */
std::string guestRefusalOf(Failure &failure)
{
    const std::string refusal = failure.reason.empty() ? "invalid" : failure.reason;
    if (failure.explained && failure.message != failure.reason) return refusal;
    if (refusal == "used") {
        failure.message = "This setup link has already been used. If you cannot sign in, ask the person who sent it for a new link.";
    } else if (refusal == "expired") {
        failure.message = "This setup link has expired. Ask the person who sent it for a new link.";
    } else {
        failure.message = kInvalidGuestLink;
    }
    return refusal;
}

/** The address that leads back to an app, empty when it is not one of the app's, as far as that is known. */
std::string clientAddress(std::string_view candidate, std::string_view registered)
{
    constexpr std::array<std::string_view, 6> kBlockedSchemes{"javascript", "data", "vbscript", "blob", "file", "about"};
    const auto address = Url::parse(candidate);
    if (!address || !address->isAbsolute() || std::ranges::contains(kBlockedSchemes, address->scheme())) return {};
    if (!registered.empty()) {
        const auto expected = Url::parse(registered);
        if (!expected || address->scheme() != expected->scheme() || address->host() != expected->host()
            || address->port() != expected->port() || address->path() != expected->path()) {
            return {};
        }
    }
    return address->text();
}

} // namespace

bool Account::hasRole(std::string_view role) const
{
    return std::ranges::contains(roles, role);
}

/** A sign-in the server has yet to accept. */
struct AccountSession::SignIn
{
    PendingKey key;
    ApiClient api;
};

AccountSession::AccountSession(Loop &loop, Http &http, Http &logoutHttp, Storage &storage, KeyStorage &keys, Log &log)
    : loop_(loop), http_(http), keys_(keys), log_(log), store_(storage), logouts_(loop, logoutHttp, storage, keys, log), api_(loop, http)
{
    api_.setTokenShape(TokenShape::FirstParty);
    scope_.connect(api_.tokensChanged, [this] {
        persist();
        sessionChanged();
    });
    scope_.connect(api_.refreshRejected, [this](const auto &, const auto &) { expire(); });
}

AccountSession::~AccountSession() = default;

void AccountSession::start(Url server)
{
    api_.setServer(std::move(server));
    restore();
    logouts_.deliver();
}

void AccountSession::restore()
{
    auto stored = store_.load(api_.server());
    if (!stored) return setFailure(client::failure({}, std::move(stored.error())));
    if (!*stored || (*stored)->server != api_.server().origin()) return;
    StoredSession &session = **stored;
    auto key = keys_.load(session.key);
    if (!key) return setFailure(client::failure({}, std::move(key.error())));

    api_.setKey(std::move(*key));
    api_.setTokens(std::move(session.tokens));
    api_.setNonce(std::move(session.nonce));
    setProfile(session.profile);
    key_ = std::move(session.key);
    initializing_ = true;
    authenticatedChanged();
    sessionChanged();
    initializingChanged();
    readProfile(scope_, false, [this, key = key_](bool) {
        if (key_ == key) change(initializing_, false, initializingChanged);
    });
}

void AccountSession::readProfile(const Scope &life, bool silent, std::function<void(bool ok)> done)
{
    send(life, bare("GET", "/api/auth/me"), [this, silent, key = key_, done = std::move(done)](const ApiAnswer &answer) {
        if (key_ == key && answer.status == 401 && answer.isFromBaander()) expire();
        if (key_ != key) return done(false);
        if (answer.ok()) {
            if (const Json &profile = dataOf(answer); !profile.members().empty()) {
                setProfile(profile);
                persist();
            }
            if (!silent) clearError();
        } else if (!silent) {
            setFailure(failureOf(answer, loop_.wallNow()));
            retry_ = [this] { refreshProfile(); };
        }
        done(answer.ok());
    });
}

void AccountSession::refreshProfile()
{
    if (!key_) return refuse(RefreshProfile, "Sign in to refresh your profile.", "signInRequired");
    if (loading_) return;
    clearError();
    take(loadingLane_, RefreshProfile);
    change(loading_, true, loadingChanged);
    readProfile(loadingLane_.life, false, [this](bool ok) {
        finish(RefreshProfile, ok, ok || !failure_ ? std::string() : failure_->message);
    });
}

void AccountSession::refreshProfileSilently(std::function<void(bool ok)> done)
{
    if (key_) readProfile(scope_, true, std::move(done));
    else scope_.post(loop_, [done = std::move(done)] { done(false); });
}

void AccountSession::signIn(AccountOperation operation, std::string path, const Json &body, std::string welcome,
                            std::function<void(Failure)> refused)
{
    begin(operation);
    const KeyStorage::Status before = keys_.status();
    auto key = PendingKey::create(keys_, loop_);
    if (keys_.status() != before) keyStorageChanged();
    if (!key) return fail(operation, client::failure({}, std::move(key.error())));

    signIn_ = std::unique_ptr<SignIn>(new SignIn{std::move(*key), ApiClient(loop_, http_)});
    signIn_->api.setServer(api_.server());
    signIn_->api.setKey(signIn_->key.key());
    signIn_->api.send(post(std::move(path), body, Credentials::Key),
                      [this, operation, welcome = std::move(welcome), refused = std::move(refused)](const ApiAnswer &answer) {
        // It ends here, and its key with it when the server did not accept it.
        auto signIn = std::exchange(signIn_, nullptr);
        if (!answer.ok()) {
            signIn.reset();
            return refused(failureOf(answer, loop_.wallNow()));
        }
        const Json &user = answer.json()["data"]["user"];
        auto tokens = tokensFromAnswer(TokenShape::FirstParty, answer.json(), loop_.wallNow());
        if (user.members().empty() || !tokens) {
            signIn.reset();
            return fail(operation, client::failure({}, tokens ? "The sign-in answer did not include the signed-in user." : tokens.error()));
        }
        adopt(*signIn, std::move(*tokens), user);
        change(secondFactorRequired_, false, secondFactorRequiredChanged);
        succeed(operation, welcome);
    });
}

void AccountSession::adopt(SignIn &signIn, Tokens tokens, const Json &profile)
{
    if (key_) dropApprovals();
    api_.setKey(signIn.key.key());
    api_.setNonce(signIn.api.nonce());
    api_.setTokens(std::move(tokens));
    setProfile(profile);
    key_ = signIn.key.keep();
    endReplacedSession();
    persist();
    authenticatedChanged();
    sessionChanged();
    change(initializing_, false, initializingChanged);
}

void AccountSession::persist()
{
    if (!key_) return;
    const auto saved = store_.save({
        .key = *key_,
        .tokens = api_.tokens(),
        .profile = profile_,
        .nonce = api_.nonce(),
        .server = api_.server().origin(),
    });
    if (!saved) log_.warning("Could not save the session: " + saved.error());
}

void AccountSession::endReplacedSession()
{
    auto stored = store_.load({});
    if (!stored || !*stored || (*stored)->key == key_) return;
    logouts_.add({
        .createdAt = loop_.wallNow(),
        .server = Url::parse((*stored)->server).value_or(Url()),
        .key = std::move((*stored)->key),
        .tokens = std::move((*stored)->tokens),
    });
}

void AccountSession::endRevokedSession()
{
    std::ignore = keys_.remove(*key_);
    endSession();
}

void AccountSession::endSession()
{
    if (const auto cleared = store_.clear(); !cleared) log_.warning("Could not remove the stored session: " + cleared.error());
    forgetSession();
}

void AccountSession::forgetSession()
{
    api_.setTokens({});
    api_.setKey(nullptr);
    api_.setNonce({});
    key_.reset();
    profile_ = {};
    account_ = {};
    authenticatedChanged();
    profileChanged();
    sessionChanged();
    change(initializing_, false, initializingChanged);
}

void AccountSession::expire()
{
    if (!key_) return;
    endRevokedSession();
    setFailure(client::failure("session_expired", "Your session has expired. Sign in again."));
    clearNotice();
    sessionExpired();
}

void AccountSession::dropRequests()
{
    signIn_.reset();
    abandon(loadingLane_);
    dropApprovals();
}

void AccountSession::dropApprovals()
{
    abandon(deviceLane_);
    abandon(clientLane_);
    if (device_.state == DeviceAuthorization::State::LookingUp) setDevice({});
    if (client_.state == ClientAuthorization::State::Loading) setClient({});
}

void AccountSession::abandon(Lane &lane)
{
    lane.life.restart();
    if (const auto operation = std::exchange(lane.running, std::nullopt)) abandoned(*operation);
}

void AccountSession::take(Lane &lane, AccountOperation operation)
{
    abandon(lane);
    lane.running = operation;
}

void AccountSession::login(const std::string &email, const std::string &password, const std::string &secondFactor,
                           const std::string &trap)
{
    if (loading_) return;
    Json body = Json::object({{"email", email}, {"password", password}});
    if (!secondFactor.empty()) body.set("totpCode", secondFactor);
    if (!trap.empty()) body.set("username", trap);
    signIn(Login, "/api/auth/login", body, {}, [=, this](Failure failure) {
        if (failure.code == "AUTH_TOTP_REQUIRED") {
            change(secondFactorRequired_, true, secondFactorRequiredChanged);
        } else if (failure.code == "AUTH_INVALID_CREDENTIALS" && !secondFactor.empty() && secondFactorRequired_) {
            failure.message = "That code was not accepted. Wait for the next code and try again.";
        } else if (failure.status == 429) {
            failure.message = "Too many sign-in attempts. Wait a minute and try again.";
        }
        fail(Login, failure, [=, this] { login(email, password, secondFactor, trap); });
    });
}

void AccountSession::registerUser(const std::string &name, const std::string &email, const std::string &password)
{
    if (loading_) return;
    begin(Register);
    const Json body = Json::object({{"name", name}, {"email", email}, {"password", password}});
    send(loadingLane_.life, post("/api/auth/register", body, Credentials::None), [=, this](const ApiAnswer &answer) {
        if (answer.ok()) {
            setRegistration({.open = true, .checked = true});
            return succeed(Register, noticeOf(answer, "Registration received. Check your email for the next step."));
        }
        const Failure failure = failureOf(answer, loop_.wallNow());
        if (failure.reason == "registration_closed") setRegistration({.open = false, .checked = true});
        fail(Register, failure, [=, this] { registerUser(name, email, password); });
    });
}

void AccountSession::checkRegistrationOpen()
{
    registrationLife_.restart();
    send(registrationLife_, bare("GET", "/api/auth/registration", Credentials::None), [this](const ApiAnswer &answer) {
        setRegistration({.open = !answer.ok() || answer.json()["data"]["open"].boolean(true), .checked = true});
    });
}

void AccountSession::requestPasswordReset(const std::string &email)
{
    if (loading_) return;
    begin(RequestPasswordReset);
    const Json body = Json::object({{"email", email}});
    send(loadingLane_.life, post("/api/auth/password/reset-request", body, Credentials::None), [=, this](const ApiAnswer &answer) {
        if (!answer.ok()) return fail(RequestPasswordReset, failureOf(answer, loop_.wallNow()), [=, this] { requestPasswordReset(email); });
        succeed(RequestPasswordReset, noticeOf(answer, "If that address belongs to an account, a reset link is on its way. Check your inbox and spam folder."));
    });
}

void AccountSession::resetPassword(const std::string &token, const std::string &password)
{
    constexpr const char *kInvalidLink = "This password reset link is invalid or has expired.";
    if (loading_) return;
    if (trimmed(token).empty()) return refuse(ResetPassword, kInvalidLink, "invalid_link");
    if (!isPasswordLength(password)) return refuse(ResetPassword, "Use 8 to 255 characters.", "password_length");
    begin(ResetPassword);
    const Json body = Json::object({{"token", token}, {"password", password}});
    send(loadingLane_.life, post("/api/auth/password/reset", body, Credentials::None), [this](const ApiAnswer &answer) {
        if (answer.ok()) {
            // The server has ended every session of the account.
            if (key_) endRevokedSession();
            return succeed(ResetPassword, noticeOf(answer, "Your password has been reset. Log in with your new password."));
        }
        Failure failure = failureOf(answer, loop_.wallNow());
        if (failure.status == 400 && (!failure.explained || lowered(failure.message).contains("token"))) failure.message = kInvalidLink;
        fail(ResetPassword, failure);
    });
}

void AccountSession::verifyEmail(const std::string &token)
{
    constexpr const char *kInvalidLink = "This verification link is invalid or has expired.";
    const auto again = [=, this] { verifyEmail(token); };
    if (!key_) {
        retry_ = again;
        return refuse(VerifyEmail, "Sign in to the account this link was sent for to verify the address.", "signInRequired");
    }
    if (loading_) return;
    if (trimmed(token).empty()) return refuse(VerifyEmail, kInvalidLink, "invalid_link");
    begin(VerifyEmail);
    emailChanged_ = false;
    emailChangedChanged();
    send(loadingLane_.life, post("/api/auth/email/verify", Json::object({{"token", token}})), [this, again](const ApiAnswer &answer) {
        if (answer.ok()) {
            emailChanged_ = dataOf(answer)["emailChanged"].boolean();
            emailChangedChanged();
            succeed(VerifyEmail, emailChanged_ ? "Your account now uses this email address, and your other sessions were signed out."
                                               : noticeOf(answer, "Your email address is verified."));
            return refreshProfileSilently([](bool) {});
        }
        Failure failure = failureOf(answer, loop_.wallNow());
        if (failure.reason == "verification_link_other_account") {
            failure.message = "This verification link was sent for another account. Sign out and continue to verify it.";
        } else if (failure.status == 400 || failure.status == 422) {
            failure.message = kInvalidLink;
        } else if (failure.status == 403) {
            failure.reason = "verification_link_other_account";
        }
        fail(VerifyEmail, failure, again);
    });
}

void AccountSession::resendVerificationEmail()
{
    if (!key_) return refuse(ResendVerificationEmail, "Log in to request a new verification link.", "signInRequired");
    if (loading_) return;
    begin(ResendVerificationEmail);
    send(loadingLane_.life, bare("POST", "/api/auth/me/email/verification"), [this](const ApiAnswer &answer) {
        if (!answer.ok()) return fail(ResendVerificationEmail, failureOf(answer, loop_.wallNow()), [this] { resendVerificationEmail(); });
        succeed(ResendVerificationEmail, noticeOf(answer, "If your email address still needs verification, a new link is on its way. Check your inbox and spam folder."));
    });
}

void AccountSession::refuseGuestLink(AccountOperation operation)
{
    GuestSetup refused;
    refused.status = GuestSetup::Status::Refused;
    refused.refusal = "invalid";
    setGuestSetup(std::move(refused));
    refuse(operation, std::string(kInvalidGuestLink), "invalid");
}

void AccountSession::guestSetupInspect(std::string_view token)
{
    const std::string link(trimmed(token));
    take(guestSetupLane_, GuestSetupInspect);
    if (link.empty()) return refuseGuestLink(GuestSetupInspect);
    GuestSetup checking;
    checking.status = GuestSetup::Status::Checking;
    setGuestSetup(std::move(checking));
    clearError();
    const Json body = Json::object({{"token", link}});
    send(guestSetupLane_.life, post("/api/auth/guest-setup/inspect", body, Credentials::None), [this, link](const ApiAnswer &answer) {
        GuestSetup setup;
        if (answer.ok()) {
            const Json &data = dataOf(answer);
            setup.status = GuestSetup::Status::Ready;
            setup.name = data["name"].string();
            setup.expiresAt = data["expiresAt"].string();
            const std::string name = setup.name;
            setGuestSetup(std::move(setup));
            clearError();
            return report(GuestSetupInspect, true, name);
        }
        Failure failure = failureOf(answer, loop_.wallNow());
        if (failure.status == 410 || failure.status == 422) {
            setup.status = GuestSetup::Status::Refused;
            setup.refusal = guestRefusalOf(failure);
        } else {
            setup.status = GuestSetup::Status::Unreadable;
            if (!failure.explained) failure.message = "The setup link could not be checked. Check your connection and try again.";
        }
        setGuestSetup(std::move(setup));
        retry_ = [this, link] { guestSetupInspect(link); };
        setFailure(failure);
        report(GuestSetupInspect, false, failure.message);
    });
}

void AccountSession::guestSetupPassword(std::string_view token, const std::string &email, const std::string &password)
{
    if (key_) return refuse(GuestSetupPassword, "You are signed in. Sign out to set up this guest account.", "signedIn");
    if (loading_) return;
    const std::string link(trimmed(token));
    if (link.empty()) return refuseGuestLink(GuestSetupPassword);
    if (!isPasswordLength(password)) return refuse(GuestSetupPassword, "Use 8 to 255 characters.", "password_length");
    const Json body = Json::object({{"token", link}, {"email", email}, {"password", password}});
    signIn(GuestSetupPassword, "/api/auth/guest-setup/password", body, "Your guest account is set up.", [this](Failure failure) {
        if (failure.status == 410) {
            GuestSetup setup = guestSetup_;
            setup.status = GuestSetup::Status::Refused;
            setup.refusal = guestRefusalOf(failure);
            setGuestSetup(std::move(setup));
        }
        fail(GuestSetupPassword, failure);
    });
}

void AccountSession::logout()
{
    dropRequests();
    clearError();
    clearNotice();
    if (key_) {
        signingOut();
        logouts_.add({.createdAt = loop_.wallNow(), .server = api_.server(), .key = *key_, .tokens = api_.tokens()});
        endSession();
    }
    finish(Logout, true, {});
}

void AccountSession::retry()
{
    if (loading_) return;
    if (const auto again = retry_) again();
    else if (key_) refreshProfile();
}

void AccountSession::setServer(std::expected<Url, std::string> server)
{
    if (!server) return refuse(SetServer, server.error(), "server_address");
    const bool moved = *server != api_.server();
    if (moved) {
        dropRequests();
        registrationLife_.restart();
        abandon(guestSetupLane_);
        change(loading_, false, loadingChanged);
        if (key_) forgetSession();
        api_.setServer(std::move(*server));
        serverChanged();
        // What the earlier server said does not hold for this one.
        change(secondFactorRequired_, false, secondFactorRequiredChanged);
        setRegistration({});
        setGuestSetup({});
        setDevice({});
        setClient({});
    }
    clearError();
    const std::string notice = savedSentence(api_.server());
    change(notice_, notice, noticeChanged);
    if (moved) restore();
    report(SetServer, true, notice);
}

void AccountSession::verifyDeviceCode(std::string_view userCode)
{
    const std::string code = deviceUserCode(userCode);
    take(deviceLane_, VerifyDeviceCode);
    if (code.size() != kDeviceCodeLength || !key_) {
        DeviceAuthorization device;
        device.error = key_ || code.size() != kDeviceCodeLength ? kWrongDeviceCode : "Sign in to connect a device.";
        setDevice(device);
        return report(VerifyDeviceCode, false, device.error);
    }
    DeviceAuthorization lookingUp;
    lookingUp.state = DeviceAuthorization::State::LookingUp;
    setDevice(std::move(lookingUp));
    send(deviceLane_.life, bare("GET", Query{{"user_code", code}}.appendedTo("/api/oauth/device/verify")), [this](const ApiAnswer &answer) {
        DeviceAuthorization device;
        if (answer.ok()) {
            const Json &data = dataOf(answer);
            device.state = DeviceAuthorization::State::Confirm;
            device.request = {
                .userCode = data["userCode"].string(),
                .clientId = data["clientId"].string(),
                .clientName = data["clientName"].string(),
                .scopes = stringsOf(data["scopes"]),
                .expiresAt = data["expiresAt"].string(),
                .readsAllLibraries = data["readsAllLibraries"].boolean(),
            };
        } else {
            const Failure failure = failureOf(answer, loop_.wallNow());
            retry_ = nullptr;
            device.error = failure.status == 400 && !failure.explained ? "This code is unknown or has expired." : failure.message;
            if (failure.status == 400) device.errorReason = failure.reason;
        }
        setDevice(device);
        report(VerifyDeviceCode, answer.ok(), device.error);
    });
}

void AccountSession::decideDeviceAuthorization(std::string_view userCode, AuthorizationDecision decision)
{
    if (device_.deciding) return;
    const std::string code = deviceUserCode(userCode);
    DeviceAuthorization device = device_;
    device.error.clear();
    device.errorReason.clear();
    if (!key_ || code.size() != kDeviceCodeLength) {
        device.error = key_ ? kWrongDeviceCode : "Sign in to connect a device.";
        setDevice(device);
        return report(DecideDeviceAuthorization, false, device.error);
    }
    device.deciding = true;
    setDevice(std::move(device));
    take(deviceLane_, DecideDeviceAuthorization);
    const Json body = Json::object({{"userCode", code}, {"decision", decision == AuthorizationDecision::Approve ? "approve" : "deny"}});
    send(deviceLane_.life, post("/api/oauth/device/approve", body), [this](const ApiAnswer &answer) {
        DeviceAuthorization decided = device_;
        decided.deciding = false;
        std::string message;
        if (answer.ok()) {
            const Json &data = dataOf(answer);
            decided.state = data["decision"].string() == "denied" ? DeviceAuthorization::State::Denied : DeviceAuthorization::State::Approved;
            message = data["message"].string();
        } else {
            const Failure failure = failureOf(answer, loop_.wallNow());
            decided.state = DeviceAuthorization::State::Idle;
            decided.error = message = failure.message;
            decided.errorReason = failure.reason;
        }
        setDevice(std::move(decided));
        if (answer.ok()) change(notice_, message, noticeChanged);
        report(DecideDeviceAuthorization, answer.ok(), message);
    });
}

void AccountSession::resetDeviceAuthorization()
{
    abandon(deviceLane_);
    setDevice({});
}

void AccountSession::lookupAuthorization(const std::string &clientId, const std::string &requestUri)
{
    take(clientLane_, LookupAuthorization);
    ClientAuthorization client;
    if (!key_) {
        client.state = ClientAuthorization::State::Failed;
        client.error = "Sign in to allow access.";
    } else if (clientId.empty() || requestUri.empty()) {
        client.state = ClientAuthorization::State::Rejected;
        client.error = kInvalidClientRequest;
        client.errorCode = "invalid_request";
    }
    if (!client.error.empty()) {
        setClient(client);
        return report(LookupAuthorization, false, client.error);
    }
    client.state = ClientAuthorization::State::Loading;
    setClient(std::move(client));
    const std::string path = Query{{"client_id", clientId}, {"request_uri", requestUri}}.appendedTo("/api/oauth/authorize");
    send(clientLane_.life, bare("GET", path), [this](const ApiAnswer &answer) {
        if (!answer.ok()) return leaveForClient(LookupAuthorization, answer);
        const Json &json = answer.json();
        ClientAuthorization found;
        found.request = {
            .clientId = json["client_id"].string(),
            .clientName = json["client_name"].string(),
            .clientType = json["client_type"].string(),
            .scopes = stringsOf(json["scopes"]),
            .redirectUri = json["redirect_uri"].string(),
        };
        found.state = ClientAuthorization::State::Consent;
        if (found.request->clientName.empty() || !json["scopes"].isArray() || found.request->redirectUri.empty()) {
            found = {};
            found.state = ClientAuthorization::State::Failed;
            found.error = "The authorization endpoint returned an unexpected answer.";
        }
        setClient(found);
        report(LookupAuthorization, found.error.empty(), found.error);
    });
}

void AccountSession::decideAuthorization(const std::string &clientId, const std::string &requestUri, AuthorizationDecision decision)
{
    if (client_.deciding) return;
    ClientAuthorization client = client_;
    client.error.clear();
    client.errorCode.clear();
    client.redirectUri.clear();
    if (!key_) {
        client.state = ClientAuthorization::State::Failed;
        client.error = "Sign in to allow access.";
        setClient(client);
        return report(DecideAuthorization, false, client.error);
    }
    client.deciding = true;
    setClient(std::move(client));
    take(clientLane_, DecideAuthorization);
    const Json body = Json::object({
        {"client_id", clientId},
        {"request_uri", requestUri},
        {"decision", decision == AuthorizationDecision::Approve ? "approve" : "deny"},
    });
    send(clientLane_.life, post("/api/oauth/authorize", body), [this](const ApiAnswer &answer) { leaveForClient(DecideAuthorization, answer); });
}

void AccountSession::resetAuthorization()
{
    abandon(clientLane_);
    setClient({});
}

void AccountSession::leaveForClient(AccountOperation operation, const ApiAnswer &answer)
{
    using enum ClientAuthorization::State;
    ClientAuthorization client = client_;
    client.deciding = false;
    const std::string candidate = answer.json()["redirect_uri"].string();
    if (answer.ok() || (answer.status == 400 && !candidate.empty())) {
        client.redirectUri = clientAddress(candidate, client.request ? client.request->redirectUri : std::string());
        client.state = client.redirectUri.empty() ? UnsafeRedirect : Leaving;
        if (client.state == UnsafeRedirect) {
            client.error = "The server answered with an unexpected return address, so you were not sent back to the app. "
                           "Close this page and start signing in again from the app.";
        }
    } else {
        const Failure failure = failureOf(answer, loop_.wallNow());
        client.state = answer.status == 400 ? Rejected : Failed;
        client.error = client.state == Rejected && !failure.explained ? std::string(kInvalidClientRequest) : failure.message;
        client.errorCode = failure.code;
    }
    setClient(client);
    if (client.state == Leaving) authorizationRedirectRequested(client.redirectUri);
    report(operation, client.state == Leaving, client.error);
}

void AccountSession::clearError()
{
    if (!failure_) return;
    failure_.reset();
    failureChanged();
}

void AccountSession::clearNotice()
{
    change(notice_, {}, noticeChanged);
}

void AccountSession::send(const Scope &life, ApiRequest request, ApiClient::Callback callback)
{
    api_.send(std::move(request), life.callback(std::move(callback)));
}

void AccountSession::begin(AccountOperation operation)
{
    take(loadingLane_, operation);
    change(loading_, true, loadingChanged);
    clearError();
    clearNotice();
}

void AccountSession::succeed(AccountOperation operation, const std::string &notice)
{
    clearError();
    change(notice_, notice, noticeChanged);
    finish(operation, true, notice);
}

void AccountSession::fail(AccountOperation operation, const Failure &failure, std::function<void()> retry)
{
    retry_ = std::move(retry);
    setFailure(failure);
    finish(operation, false, failure.message);
}

void AccountSession::finish(AccountOperation operation, bool ok, const std::string &message)
{
    change(loading_, false, loadingChanged);
    report(operation, ok, message);
}

void AccountSession::report(AccountOperation operation, bool ok, const std::string &message)
{
    if (ok) retry_ = nullptr;
    for (Lane *lane : {&loadingLane_, &guestSetupLane_, &deviceLane_, &clientLane_}) {
        if (lane->running == operation) lane->running.reset();
    }
    finished(operation, ok, message);
}

void AccountSession::refuse(AccountOperation operation, const std::string &message, std::string code)
{
    setFailure(client::failure(std::move(code), message));
    report(operation, false, message);
}

void AccountSession::setProfile(const Json &profile)
{
    profile_ = profile;
    account_ = accountOf(profile);
    profileChanged();
}

void AccountSession::setFailure(Failure failure)
{
    failure_ = std::move(failure);
    failureChanged();
}

void AccountSession::setRegistration(const Registration &registration)
{
    registration_ = registration;
    registrationChanged();
}

void AccountSession::setGuestSetup(GuestSetup guestSetup)
{
    guestSetup_ = std::move(guestSetup);
    guestSetupChanged();
}

void AccountSession::setDevice(DeviceAuthorization device)
{
    device_ = std::move(device);
    deviceAuthorizationChanged();
}

void AccountSession::setClient(ClientAuthorization client)
{
    client_ = std::move(client);
    clientAuthorizationChanged();
}

} // namespace baander::client
