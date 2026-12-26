#include "baander/client/app/session_names.h"

#include "baander/client/api/failure.h"
#include "baander/client/base/scope.h"

#include <map>
#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

using enum AccountOperation;

Json listOf(const std::vector<std::string> &texts)
{
    Json list = Json::array();
    for (const std::string &text : texts) list.append(text);
    return list;
}

const char *nameOf(GuestSetup::Status status)
{
    using enum GuestSetup::Status;
    switch (status) {
    case Idle: return "idle";
    case Checking: return "checking";
    case Ready: return "ready";
    case Refused: return "refused";
    case Unreadable: return "unreadable";
    }
    return "";
}

const char *nameOf(DeviceAuthorization::State state)
{
    using enum DeviceAuthorization::State;
    switch (state) {
    case Idle: return "idle";
    case LookingUp: return "lookingUp";
    case Confirm: return "confirm";
    case Approved: return "approved";
    case Denied: return "denied";
    }
    return "";
}

const char *nameOf(ClientAuthorization::State state)
{
    using enum ClientAuthorization::State;
    switch (state) {
    case Idle: return "idle";
    case Loading: return "loading";
    case Consent: return "consent";
    case Leaving: return "leaving";
    case Rejected: return "rejected";
    case Failed: return "failed";
    case UnsafeRedirect: return "unsafeRedirect";
    }
    return "";
}

Json toJson(const Account &account)
{
    return Json::object({
        {"id", account.id},
        {"name", account.name},
        {"email", account.email},
        {"admin", account.isAdmin()},
        {"superAdmin", account.isSuperAdmin()},
        {"guest", account.guest},
        {"hasPassword", account.hasPassword},
        {"totpEnabled", account.totpEnabled},
        {"awaitsVerification", account.awaitsVerification},
        {"pendingEmail", account.pendingEmail},
        {"guestExpiresAt", account.guestExpiresAt},
    });
}

Json toJson(const GuestSetup &setup)
{
    return Json::object({
        {"status", nameOf(setup.status)},
        {"name", setup.name},
        {"refusal", setup.refusal},
        {"expiresAt", setup.expiresAt},
    });
}

Json toJson(const DeviceAuthorization &device)
{
    Json json = Json::object({{"state", nameOf(device.state)}, {"error", device.error}, {"reason", device.errorReason}, {"deciding", device.deciding}, {"request", {}}});
    if (const auto &request = device.request) {
        json.set("request", Json::object({
            {"userCode", request->userCode},
            {"clientName", request->clientName},
            {"scopes", listOf(request->scopes)},
            {"expiresAt", request->expiresAt},
        }));
    }
    return json;
}

Json toJson(const ClientAuthorization &client)
{
    Json json = Json::object({
        {"state", nameOf(client.state)},
        {"error", client.error},
        {"code", client.errorCode},
        {"redirectUri", client.redirectUri},
        {"deciding", client.deciding},
        {"request", {}},
    });
    if (const auto &request = client.request) {
        json.set("request", Json::object({{"clientName", request->clientName}, {"scopes", listOf(request->scopes)}}));
    }
    return json;
}

Json toJson(const AccountSession &session, const Url &server)
{
    return Json::object({
        {"server", server.origin()},
        {"signedIn", session.isAuthenticated()},
        {"restoring", session.isInitializing()},
        {"loading", session.isLoading()},
        {"account", session.isAuthenticated() ? toJson(session.account()) : Json()},
        {"secondFactorRequired", session.secondFactorRequired()},
        {"failure", session.failure() ? toJson(*session.failure()) : Json()},
        {"notice", session.notice()},
        {"registration", Json::object({{"open", session.registration().open}, {"checked", session.registration().checked}})},
        {"emailChanged", session.emailChanged()},
        {"guestSetup", toJson(session.guestSetup())},
        {"device", toJson(session.deviceAuthorization())},
        {"access", toJson(session.clientAuthorization())},
    });
}

/** Gives the end of each operation to the call that started it. */
class SessionCalls
{
public:
    explicit SessionCalls(AccountSession &session) : session_(session)
    {
        scope_.connect(session.finished, [this](AccountOperation operation, bool ok, const std::string &message) {
            if (ok) end(operation, NamedReply{.value = Json::object({{"message", message}})});
            else end(operation, std::unexpected(failureWith(message)));
        });
        scope_.connect(session.abandoned, [this](AccountOperation operation) {
            // A newer call has the place of the one it ends.
            if (operation != starting_) end(operation, abandoned());
        });
    }

    template<class Command>
    Connection start(AccountOperation operation, Registry::Report report, Command command)
    {
        end(operation, abandoned());
        const int id = ++lastId_;
        waiting_.insert_or_assign(operation, Waiting{id, std::move(report)});
        starting_ = operation;
        command();
        starting_.reset();
        return Connection([this, operation, id, life = std::weak_ptr(life_)] {
            if (life.expired()) return;
            if (const auto call = waiting_.find(operation); call != waiting_.end() && call->second.id == id) waiting_.erase(call);
        });
    }

private:
    struct Waiting
    {
        int id = 0;
        Registry::Report report;
    };

    static NamedOutcome abandoned()
    {
        return std::unexpected(failure("abandoned", "Something newer has taken the place of this."));
    }

    Failure failureWith(const std::string &message) const
    {
        const auto &known = session_.failure();
        return known && known->message == message ? *known : failure("refused", message);
    }

    void end(AccountOperation operation, const NamedOutcome &outcome)
    {
        if (const auto call = waiting_.extract(operation)) call.mapped().report(outcome);
    }

    AccountSession &session_;
    std::map<AccountOperation, Waiting> waiting_;
    int lastId_ = 0;
    std::optional<AccountOperation> starting_;
    std::shared_ptr<bool> life_ = std::make_shared<bool>();
    Scope scope_;
};

} // namespace

void addSessionNames(Registry &names, Loop &loop, AccountSession &session, StoredServerAddress &server)
{
    names.addState(
        "session", loop, [&session] { return toJson(session, session.api().server()); }, session.authenticatedChanged,
        session.initializingChanged, session.loadingChanged, session.profileChanged, session.serverChanged,
        session.failureChanged, session.noticeChanged, session.secondFactorRequiredChanged, session.registrationChanged,
        session.guestSetupChanged, session.deviceAuthorizationChanged, session.clientAuthorizationChanged,
        session.emailChangedChanged);

    const auto calls = std::make_shared<SessionCalls>(session);
    using Command = std::function<void(const Json &)>;
    const auto add = [&names, calls](const char *name, AccountOperation operation, Command command) {
        names.addOperation(name, [calls, operation, command = std::move(command)](const NamedCall &call, Registry::Report report) {
            return calls->start(operation, std::move(report), [&] { command(call.parameters); });
        });
    };
    // The session ignores a command while it is loading, so nothing would answer the call.
    const auto addLoading = [&names, &session, calls](const char *name, AccountOperation operation, Command command) {
        names.addOperation(name, [&session, calls, operation, command = std::move(command)](const NamedCall &call, Registry::Report report) {
            if (!session.isLoading()) return calls->start(operation, std::move(report), [&] { command(call.parameters); });
            report(std::unexpected(failure("busy", "Wait until the step before this one has ended.")));
            return Connection();
        });
    };
    const auto addAction = [&names](const char *name, std::function<void()> action) {
        names.addAction(name, [action = std::move(action)](const NamedCall &) {
            action();
            return NamedReply{};
        });
    };
    const auto decision = [](const Json &given) {
        return given["approve"].boolean() ? AuthorizationDecision::Approve : AuthorizationDecision::Deny;
    };

    add("server.set", SetServer, [&session, &server](const Json &given) { session.setServer(server.save(given["address"].string())); });

    addLoading("session.login", Login, [&session](const Json &given) {
        session.login(given["email"].string(), given["password"].string(), given["secondFactor"].string());
    });
    add("session.logout", Logout, [&session](const Json &) { session.logout(); });
    addLoading("session.refresh", RefreshProfile, [&session](const Json &) { session.refreshProfile(); });
    addLoading("session.register", Register, [&session](const Json &given) {
        session.registerUser(given["name"].string(), given["email"].string(), given["password"].string());
    });
    addAction("session.checkRegistration", [&session] { session.checkRegistrationOpen(); });
    addLoading("session.requestPasswordReset", RequestPasswordReset,
               [&session](const Json &given) { session.requestPasswordReset(given["email"].string()); });
    addLoading("session.resetPassword", ResetPassword,
               [&session](const Json &given) { session.resetPassword(given["token"].string(), given["password"].string()); });
    addLoading("session.verifyEmail", VerifyEmail, [&session](const Json &given) { session.verifyEmail(given["token"].string()); });
    addLoading("session.resendVerificationEmail", ResendVerificationEmail, [&session](const Json &) { session.resendVerificationEmail(); });
    add("session.inspectGuestSetup", GuestSetupInspect, [&session](const Json &given) { session.guestSetupInspect(given["token"].string()); });
    addLoading("session.finishGuestSetup", GuestSetupPassword, [&session](const Json &given) {
        session.guestSetupPassword(given["token"].string(), given["email"].string(), given["password"].string());
    });

    add("session.verifyDevice", VerifyDeviceCode, [&session](const Json &given) { session.verifyDeviceCode(given["userCode"].string()); });
    add("session.decideDevice", DecideDeviceAuthorization, [&session, decision](const Json &given) {
        session.decideDeviceAuthorization(given["userCode"].string(), decision(given));
    });
    addAction("session.resetDevice", [&session] { session.resetDeviceAuthorization(); });
    add("session.inspectAccess", LookupAuthorization, [&session](const Json &given) {
        session.lookupAuthorization(given["clientId"].string(), given["requestUri"].string());
    });
    add("session.decideAccess", DecideAuthorization, [&session, decision](const Json &given) {
        session.decideAuthorization(given["clientId"].string(), given["requestUri"].string(), decision(given));
    });
    addAction("session.resetAccess", [&session] { session.resetAuthorization(); });

    addAction("session.retry", [&session] { session.retry(); });
    addAction("session.dismiss", [&session] {
        session.clearError();
        session.clearNotice();
    });
}

} // namespace baander::client
