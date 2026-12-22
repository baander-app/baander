#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/auth/pending_logouts.h"
#include "baander/client/auth/session_store.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/url.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <expected>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** An account as its server describes it to itself. */
struct Account
{
    /** The public id. */
    std::string id;
    std::string name;
    std::string email;
    std::vector<std::string> roles;
    bool guest = false;
    bool hasPassword = false;
    bool totpEnabled = false;
    /** Empty until the email address is verified. */
    std::string emailVerifiedAt;
    /** The server refuses the account everything but its own profile until the address is verified. */
    bool awaitsVerification = false;
    /** The address that replaces the email once it is verified. */
    std::string pendingEmail;
    std::string guestExpiresAt;

    bool hasRole(std::string_view role) const;
    bool isSuperAdmin() const { return hasRole("ROLE_SUPER_ADMIN"); }
    bool isAdmin() const { return hasRole("ROLE_ADMIN") || isSuperAdmin(); }

    friend bool operator==(const Account &, const Account &) = default;
};

/** Whether the server takes new accounts. It counts as open until it says otherwise. */
struct Registration
{
    bool open = true;
    /** The server was asked. */
    bool checked = false;

    friend bool operator==(const Registration &, const Registration &) = default;
};

/** What the server said about the token of a guest's setup link. */
struct GuestSetup
{
    enum class Status {
        Idle,
        Checking,
        Ready,
        /** The link cannot be used, for the reason in `refusal`. */
        Refused,
        /** The server did not say, so another try can help. */
        Unreadable,
    };

    Status status = Status::Idle;
    std::string name;
    /** `invalid`, `used` or `expired`. */
    std::string refusal;
    std::string expiresAt;

    friend bool operator==(const GuestSetup &, const GuestSetup &) = default;
};

/** The approval of a device that shows a user code, such as a television. */
struct DeviceAuthorization
{
    enum class State { Idle, LookingUp, Confirm, Approved, Denied };

    struct Request
    {
        std::string userCode;
        std::string clientId;
        std::string clientName;
        std::vector<std::string> scopes;
        std::string expiresAt;

        friend bool operator==(const Request &, const Request &) = default;
    };

    State state = State::Idle;
    std::optional<Request> request;
    std::string error;
    std::string errorReason;

    friend bool operator==(const DeviceAuthorization &, const DeviceAuthorization &) = default;
};

/** The approval of another app that wants to use the account. */
struct ClientAuthorization
{
    enum class State {
        Idle,
        Loading,
        Consent,
        /** The person goes back to the app at `redirectUri`. */
        Leaving,
        /** The server refused the request, and trying again cannot help. */
        Rejected,
        Failed,
        /** The server named an address that is not the app's, and it is not opened. */
        UnsafeRedirect,
    };

    struct Request
    {
        std::string clientId;
        std::string clientName;
        std::string clientType;
        std::vector<std::string> scopes;
        std::string redirectUri;

        friend bool operator==(const Request &, const Request &) = default;
    };

    State state = State::Idle;
    std::optional<Request> request;
    std::string error;
    std::string errorCode;
    std::string redirectUri;

    friend bool operator==(const ClientAuthorization &, const ClientAuthorization &) = default;
};

/** The operations whose end AccountSession::finished reports. */
enum class AccountOperation {
    Login,
    Register,
    RequestPasswordReset,
    ResetPassword,
    VerifyEmail,
    ResendVerificationEmail,
    GuestSetupInspect,
    GuestSetupPassword,
    Logout,
    RefreshProfile,
    SetServer,
    VerifyDeviceCode,
    DecideDeviceAuthorization,
    LookupAuthorization,
    DecideAuthorization,
};

enum class AuthorizationDecision { Approve, Deny };

/**
 * The account one person is signed in with on this device, and every way to get there: a password with
 * a second factor, registration, password reset, email verification and a guest's setup link. It
 * restores the stored session, and approves devices and other apps for the account.
 *
 * A sign-in has a client and a key of its own until the server accepts it, so a refused one leaves the
 * running session as it is. A logout ends the session here at once, and PendingLogouts tells the
 * server. A session of another server than the configured one stays stored and unused until that
 * address returns or someone signs in.
 *
 * One operation that reports `loading` runs at a time, and a command that would start a second one does
 * nothing. A listener of these signals must not destroy the session.
 */
class AccountSession
{
public:
    /** Logouts have an HTTP client of their own, so that they share no connection with the session. */
    AccountSession(Loop &loop, Http &http, Http &logoutHttp, Storage &storage, KeyStorage &keys, Log &log);
    ~AccountSession();

    /** Restores the session of this server, if one is stored, and sends the logouts that wait. */
    void start(Url server);

    /** Sends as the signed-in account. */
    ApiClient &api() { return api_; }

    bool isAuthenticated() const { return key_.has_value(); }
    /** A restored session reads its profile for the first time. */
    bool isInitializing() const { return initializing_; }
    bool isLoading() const { return loading_; }
    const Account &account() const { return account_; }
    /** The account as the server sent it, null without one. */
    const Json &profile() const { return profile_; }
    /** The server wants the code of the second factor with the next login. */
    bool secondFactorRequired() const { return secondFactorRequired_; }
    const std::optional<Failure> &failure() const { return failure_; }
    const std::string &notice() const { return notice_; }
    const Registration &registration() const { return registration_; }
    const GuestSetup &guestSetup() const { return guestSetup_; }
    const DeviceAuthorization &deviceAuthorization() const { return device_; }
    const ClientAuthorization &clientAuthorization() const { return client_; }
    /** The last verified link replaced the account's email address. */
    bool emailChanged() const { return emailChanged_; }

    /** The trap is a field that people do not see, so a server can tell a robot that fills it. */
    void login(const std::string &email, const std::string &password, const std::string &secondFactor = {},
               const std::string &trap = {});
    void registerUser(const std::string &name, const std::string &email, const std::string &password);
    void checkRegistrationOpen();
    void requestPasswordReset(const std::string &email);
    void resetPassword(const std::string &token, const std::string &password);
    void verifyEmail(const std::string &token);
    void resendVerificationEmail();
    void guestSetupInspect(std::string_view token);
    void guestSetupPassword(std::string_view token, const std::string &email, const std::string &password);
    void logout();
    void refreshProfile();
    /** Without `loading`, a failure or `finished`. The answer is whether the profile was read. */
    void refreshProfileSilently(std::function<void(bool ok)> done);
    /** Repeats the operation that failed last, or else reads the profile again. */
    void retry();
    /** Takes the address the app has stored, an empty one for none, or the reason why it did not. */
    void setServer(std::expected<Url, std::string> server);
    void clearError();
    void clearNotice();

    void verifyDeviceCode(std::string_view userCode);
    void decideDeviceAuthorization(std::string_view userCode, AuthorizationDecision decision);
    void resetDeviceAuthorization();
    void lookupAuthorization(const std::string &clientId, const std::string &requestUri);
    void decideAuthorization(const std::string &clientId, const std::string &requestUri, AuthorizationDecision decision);
    void resetAuthorization();

    /** Also when another account takes the place of the one that is signed in. */
    Signal<> authenticatedChanged;
    Signal<> initializingChanged;
    Signal<> loadingChanged;
    /** Comes before `authenticatedChanged` when an account signs in. */
    Signal<> profileChanged;
    /** The account or its tokens. */
    Signal<> sessionChanged;
    Signal<> serverChanged;
    /** Creating a key showed that another store takes new keys now. */
    Signal<> keyStorageChanged;
    Signal<> failureChanged;
    Signal<> noticeChanged;
    Signal<> secondFactorRequiredChanged;
    Signal<> registrationChanged;
    Signal<> guestSetupChanged;
    Signal<> deviceAuthorizationChanged;
    Signal<> clientAuthorizationChanged;
    Signal<> emailChangedChanged;
    /** The message is the failure's or the notice's. */
    Signal<AccountOperation, bool, const std::string &> finished;
    /** Comes instead of `finished` when a logout, another account, another server or a newer request ends it early. */
    Signal<AccountOperation> abandoned;
    /** The app opens this address, which leads back to the app that asked for access. */
    Signal<const std::string &> authorizationRedirectRequested;
    /** The server ended the session. */
    Signal<> sessionExpired;
    /** Requests started now still belong to the session that logout() is about to end. */
    Signal<> signingOut;

private:
    struct SignIn;
    /** Requests of which one runs at a time. */
    struct Lane
    {
        std::optional<AccountOperation> running;
        Scope life;
    };

    void restore();
    void signIn(AccountOperation operation, std::string path, const Json &body, std::string welcome,
                std::function<void(Failure)> refused);
    void adopt(SignIn &signIn, Tokens tokens, const Json &profile);
    void persist();
    /** Ends the stored session of another account or server like a logout, before this one takes its place. */
    void endReplacedSession();
    /** Ends the session on this device, but not its key. */
    void endSession();
    /** Ends a session that the server has ended, whose key is of no use any more. */
    void endRevokedSession();
    /** Forgets the session here and leaves it stored. */
    void forgetSession();
    void expire();
    /** What was asked so far is of the past: its answers do nothing. */
    void dropRequests();
    void dropApprovals();
    void abandon(Lane &lane);
    /** Makes the operation the one that runs in the lane. */
    void take(Lane &lane, AccountOperation operation);
    void readProfile(const Scope &life, bool silent, std::function<void(bool ok)> done);

    void send(const Scope &life, ApiRequest request, ApiClient::Callback callback);
    void begin(AccountOperation operation);
    void succeed(AccountOperation operation, const std::string &notice);
    void fail(AccountOperation operation, const Failure &failure, std::function<void()> retry = {});
    /** Ends `loading` too, which an operation without it leaves alone. */
    void finish(AccountOperation operation, bool ok, const std::string &message);
    void report(AccountOperation operation, bool ok, const std::string &message);
    /** Fails an operation that is not started. */
    void refuse(AccountOperation operation, const std::string &message, std::string code);
    void refuseGuestLink(AccountOperation operation);

    void setProfile(const Json &profile);
    void setFailure(Failure failure);
    void setRegistration(const Registration &registration);
    void setGuestSetup(GuestSetup guestSetup);
    void setDevice(DeviceAuthorization device);
    void setClient(ClientAuthorization client);
    /** Every answer but the details of a request sends the person back to the app or says why not. */
    void leaveForClient(AccountOperation operation, const ApiAnswer &answer);

    Loop &loop_;
    Http &http_;
    KeyStorage &keys_;
    Log &log_;
    SessionStore store_;
    PendingLogouts logouts_;
    ApiClient api_;

    /** The key of the signed-in account. */
    std::optional<KeyRef> key_;
    Json profile_;
    Account account_;
    bool initializing_ = false;
    bool loading_ = false;
    bool secondFactorRequired_ = false;
    std::optional<Failure> failure_;
    std::string notice_;
    Registration registration_;
    GuestSetup guestSetup_;
    DeviceAuthorization device_;
    ClientAuthorization client_;
    bool emailChanged_ = false;
    std::function<void()> retry_;

    std::unique_ptr<SignIn> signIn_;
    /** The operations that report `loading`. */
    Lane loadingLane_;
    Lane guestSetupLane_;
    Lane deviceLane_;
    Lane clientLane_;
    Scope registrationLife_;
    Scope scope_;
};

} // namespace baander::client
