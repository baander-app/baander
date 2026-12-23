#include "baander/client/app/admin_people_names.h"

#include "baander/client/admin/oauth_clients.h"
#include "baander/client/admin/users.h"
#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/library/named_routes.h"

#include <algorithm>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

/** An operation of several requests, one after another. It ends the one that is on its way when it goes. */
class Steps
{
public:
    using Answer = std::expected<Json, Failure>;

    Steps(Loop &loop, ApiClient &api, Registry::Report report) : loop_(loop), api_(api), report_(std::move(report)) {}

    /** `then` gets the data of the answer, and may ask for the next step or end the operation. */
    void ask(std::expected<ApiRequest, Failure> request, std::function<void(Answer)> then)
    {
        if (!request) return end(std::unexpected(std::move(request.error())));
        request_ = api_.cancelAtEnd(api_.send(std::move(*request), [this, then = std::move(then)](const ApiAnswer &answer) {
            if (answer.ok()) then(answer.json()["data"]);
            else then(std::unexpected(failureOf(answer, loop_.wallNow())));
        }));
    }

    /** Nothing may follow, because the receiver may end the operation. */
    void end(Answer answer)
    {
        const Registry::Report report = report_;
        NamedOutcome outcome;
        if (answer) outcome->value = std::move(*answer);
        else outcome = std::unexpected(std::move(answer.error()));
        report(std::move(outcome));
    }

private:
    Loop &loop_;
    ApiClient &api_;
    Registry::Report report_;
    Connection request_;
};

void addSteps(Registry &names, Loop &loop, ApiClient &api, std::string name, std::function<void(Steps &, const Json &)> begin)
{
    names.addOperation(std::move(name), [&loop, &api, begin = std::move(begin)](const NamedCall &call, Registry::Report report) {
        auto steps = std::make_shared<Steps>(loop, api, std::move(report));
        begin(*steps, call.parameters);
        return Connection([steps]() mutable { steps.reset(); });
    });
}

/** The language first, so that nothing is saved when it is refused. */
void updateUser(Steps &steps, const Json &form)
{
    auto changed = changedUser(form);
    if (!changed) return steps.end(std::unexpected(std::move(changed.error())));
    const Json &user = form["user"]["publicId"];
    changed->set("publicId", user);
    const auto save = [&steps, account = std::move(*changed)] {
        steps.ask(filledRequest("PATCH", "/api/admin/users/{publicId}", account), [&steps](Steps::Answer answer) { steps.end(std::move(answer)); });
    };
    const Json &language = form["languageSetting"];
    const auto choice = settingChoice(language, form["language"]);
    if (!choice) return save();
    const bool reset = choice->value.isNull();
    Json parameters = Json::object({{"publicId", user}, {"key", language["key"]}});
    parameters.setPresent("value", choice->value);
    steps.ask(filledRequest(reset ? "DELETE" : "PUT", "/api/admin/users/{publicId}/settings/{key}", std::move(parameters)),
              [&steps, save, reset](Steps::Answer answer) {
        if (answer) return save();
        answer.error().message.insert(0, reset ? "Could not reset the language: " : "Could not save the language: ");
        steps.end(std::move(answer));
    });
}

/** Goes on after a refusal, and names the libraries that were not saved at the end. */
void setNextLibrary(Steps &steps, const Json &user, const Json::Array &changes, std::size_t place, std::vector<std::string> refused)
{
    if (place == changes.size()) {
        if (refused.empty()) return steps.end(Json());
        return steps.end(std::unexpected(failure("access_not_saved", "Access to " + join(refused, ", ") + " was not saved.")));
    }
    const Json &change = changes[place];
    const Json parameters = Json::object({{"userId", user}, {"libraryId", change["libraryId"]}});
    steps.ask(filledRequest(change["granted"].boolean() ? "PUT" : "DELETE", "/api/admin/users/{userId}/libraries/{libraryId}", parameters),
              [&steps, user, changes, place, refused](const Steps::Answer &answer) mutable {
        if (!answer) refused.push_back(changes[place]["name"].string());
        setNextLibrary(steps, user, changes, place + 1, std::move(refused));
    });
}

void toggleHosting(Steps &steps, const Json &form)
{
    Json parameters = Json::object({{"publicId", form["publicId"]}});
    steps.ask(filledPath("/api/admin/users/{publicId}/settings", parameters).transform(getRequest), [&steps, user = form["publicId"]](const Steps::Answer &answer) {
        if (!answer) return steps.end(answer);
        const auto &settings = answer->items();
        const auto hosting = std::ranges::find(settings, Json("party.may_host"), [](const Json &setting) { return setting["key"]; });
        if (hosting == settings.end()) {
            return steps.end(std::unexpected(failure("setting_missing", "This user has no party hosting permission setting.")));
        }
        const bool mayHost = !(*hosting)["value"].boolean();
        const Json change = Json::object({{"publicId", user}, {"key", (*hosting)["key"]}, {"value", mayHost}});
        steps.ask(filledRequest("PUT", "/api/admin/users/{publicId}/settings/{key}", change), [&steps, mayHost](Steps::Answer saved) {
            steps.end(std::move(saved).transform([mayHost](const Json &) { return Json::object({{"mayHost", mayHost}}); }));
        });
    });
}

/** What the settings of the server let an administrator do who is no super admin. */
NamedOutcome permissionsIn(NamedOutcome settings)
{
    if (!settings) return settings;
    const bool createUsers = std::ranges::any_of(settings->value["rows"].items(), [](const Json &setting) {
        return setting["key"] == Json("admin.can_create_users") && setting["value"].boolean();
    });
    settings->value.set("value", Json::object({{"createUsers", createUsers}}));
    settings->value.set("rows", Json::array());
    return settings;
}

void addUsers(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    routes.read("admin.users", {.path = "/api/admin/users", .parts = Parts::Offset, .size = 50, .families = {"admin-users"},
                                .describeRow = describeUser, .failure = "Unable to load users."});
    routes.read("admin.settings", {.path = "/api/admin/settings", .families = {"admin-settings"}, .failure = "Unable to load the settings."});
    names.addState("admin.userPermissions", [&names](const NamedCall &call, Registry::Report report) {
        const auto tell = [report = std::move(report)](NamedOutcome settings) { report(permissionsIn(std::move(settings))); };
        return call.commands ? names.watch("admin.settings", call, tell) : names.call("admin.settings", call, tell);
    });
    routes.read("admin.userSettings", {.path = "/api/admin/users/{publicId}/settings", .families = {"admin-users"},
                                       .describeRow = describeUserSetting, .failure = "Unable to load the user's settings."});
    routes.read("admin.libraryAccess", {.path = "/api/admin/users/{userId}/libraries", .families = {"admin-users"},
                                        .failure = "Unable to load the libraries."});
    routes.read("library.libraries", {.path = "/api/libraries", .families = {"libraries"}, .failure = "Libraries failed to load."});

    routes.write("users.create", "POST", "/api/admin/users", newUser);
    routes.write("users.createGuest", "POST", "/api/admin/users/guests", newGuest);
    addSteps(names, loop, api, "users.update", updateUser);
    routes.write("users.delete", "DELETE", "/api/admin/users/{publicId}");
    routes.write("users.setRoles", "POST", "/api/admin/users/{publicId}/roles", assignedRoles);
    addSteps(names, loop, api, "users.setLibraries", [](Steps &steps, const Json &form) {
        setNextLibrary(steps, form["userId"], form["libraries"].items(), 0, {});
    });
    routes.write("users.resetPassword", "POST", "/api/admin/users/{publicId}/reset-password", newPassword);
    routes.write("users.resetTotp", "POST", "/api/admin/users/{publicId}/reset-totp");
    routes.write("users.verifyEmail", "POST", "/api/admin/users/{publicId}/verify-email");
    routes.write("users.enable", "POST", "/api/admin/users/{publicId}/enable");
    routes.write("users.disable", "POST", "/api/admin/users/{publicId}/disable");
    routes.write("users.extendGuest", "POST", "/api/admin/users/{publicId}/extend");
    routes.write("users.renewSetupLink", "POST", "/api/admin/users/{publicId}/setup-link");
    addSteps(names, loop, api, "users.toggleHosting", toggleHosting);
    routes.write("users.setSetting", "PUT", "/api/admin/users/{publicId}/settings/{key}", settingValue);
    routes.write("users.resetSetting", "DELETE", "/api/admin/users/{publicId}/settings/{key}");
}

} // namespace

void addAdminPeopleNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    addUsers(names, routes, loop, api);

    routes.read("admin.oauthClients", {.path = "/api/admin/oauth/clients", .families = {"admin-users"},
                                       .describeRow = describeOAuthClient, .failure = "Unable to load OAuth clients."});
    routes.write("oauthClients.create", "POST", "/api/admin/oauth/clients", clientRegistration);
    routes.write("oauthClients.rotateSecret", "POST", "/api/admin/oauth/clients/{clientId}/rotate-secret");
    routes.write("oauthClients.replaceKeys", "POST", "/api/admin/oauth/clients/{clientId}/keys", clientKeys);
    routes.write("oauthClients.revoke", "POST", "/api/admin/oauth/clients/{clientId}/revoke");

    routes.read("admin.loginBlocks", {.path = "/api/admin/login-blocks", .parts = Parts::Offset, .size = 25,
                                      .families = {"admin-security"}, .failure = "Unable to load login blocks."});
    routes.write("loginBlocks.delete", "DELETE", "/api/admin/login-blocks/{publicId}");
    routes.write("loginBlocks.deleteAll", "DELETE", "/api/admin/login-blocks");
}

} // namespace baander::client
