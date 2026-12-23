#include "baander/client/app/admin_people_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"admin-users", "admin-settings"};
        addAdminPeopleNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    void call(std::string_view name, const char *parameters)
    {
        outcome.reset();
        connection = names.call(name, {.parameters = json(parameters)}, [this](NamedOutcome answer) { outcome = std::move(answer); });
    }
    /** Watches the state, whose values go into `seen`. */
    void watch(std::string_view name, const char *parameters = "{}")
    {
        watched = names.watch(name, {.parameters = json(parameters), .commands = commands}, [this](NamedOutcome state) { seen.push_back(state->value); });
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().request.url.path(); }
    void answer(const char *data) { http.last().answer(200, Json::object({{"data", json(data)}})); }
    void refuse(int status, const char *message)
    {
        http.last().answer(status, Json::object({{"error", Json::object({{"message", message}})}}));
    }

    static Json json(const char *text) { return *Json::parse(text); }

    Registry names;
    std::optional<NamedOutcome> outcome;
    Connection connection;
    std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
    std::vector<Json> seen;
    Connection watched;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "an open draft keeps its list from being read under it")
{
    watch("admin.userSettings", R"({"publicId": "u1"})");
    CHECK(asked() == "GET /api/admin/users/u1/settings");
    answer(R"([{"key": "download.max_active", "value": 3}])");
    const auto count = http.count();
    const auto states = seen.size();

    (*commands)(WatchCommand::Hold);
    change("admin-users");
    pass(3s);
    CHECK(http.count() == count);
    CHECK(seen.back()["rows"].at(0)["value"] == Json(3));
    CHECK(seen.size() == states + 1);
    CHECK(seen.back()["newerHeld"] == Json(true));

    (*commands)(WatchCommand::Release);
    pass(1s);
    REQUIRE(http.count() == count + 1);
    answer(R"([{"key": "download.max_active", "value": 9}])");
    CHECK(seen.back()["rows"].at(0)["value"] == Json(9));
}

TEST_CASE_FIXTURE(Fixture, "a one-time secret is given once and is in no state afterwards")
{
    const char *list = "admin.oauthClients";
    const char *rows = R"([{"clientId": "c1", "name": "Player", "type": "confidential", "authMethod": "client_secret_post"}])";
    const char *name = "oauthClients.rotateSecret";
    const char *parameters = R"({"clientId": "c1"})";
    const char *given = R"({"clientId": "c1", "clientSecret": "s3cret"})";
    std::string path = "/api/admin/oauth/clients/c1/rotate-secret";
    SUBCASE("of a changed app") {}
    SUBCASE("of a new app")
    {
        name = "oauthClients.create";
        parameters = R"({"name": "Player", "type": "confidential", "redirectUris": "https://player.baander.app/", "authMethod": "client_secret_post"})";
        path = "/api/admin/oauth/clients";
    }
    SUBCASE("of a guest")
    {
        list = "admin.users";
        rows = R"([{"publicId": "u1", "name": "Friend", "email": null, "roles": ["ROLE_USER"]}])";
        name = "users.renewSetupLink";
        parameters = R"({"publicId": "u1"})";
        given = R"({"setupUrl": "https://baander.app/guest-setup#token=s3cret"})";
        path = "/api/admin/users/u1/setup-link";
    }
    watch(list);
    answer(rows);
    call(name, parameters);
    CHECK(asked() == "POST " + path);
    answer(given);
    REQUIRE(outcome);
    CHECK((*outcome)->value.dump().contains("s3cret"));

    (*commands)(WatchCommand::Refresh);
    answer(rows);
    NamedOutcome later;
    const Connection again = names.call(list, {}, [&later](NamedOutcome state) { later = std::move(state); });
    answer(rows);
    CHECK(later->value["rows"].size() == 1);
    CHECK_FALSE(later->value.dump().contains("s3cret"));
    for (const Json &state : seen) CHECK_FALSE(state.dump().contains("s3cret"));
}

TEST_CASE_FIXTURE(Fixture, "nothing is sent for an app or keys that the server would refuse")
{
    const auto count = http.count();
    call("oauthClients.create", R"({"name": "Player", "type": "public", "redirectUris": "http://player.baander.app/"})");
    CHECK(outcome->error().reason == "invalid_registration");
    call("oauthClients.replaceKeys", R"({"clientId": "c1", "jwks": "{\"keys\": [{\"kty\": \"oct\"}]}"})");
    CHECK(outcome->error().reason == "invalid_keys");
    CHECK(http.count() == count);

    call("oauthClients.replaceKeys", R"({"clientId": "c1", "jwksUri": "https://keys.baander.app/jwks.json", "jwks": null})");
    CHECK(asked() == "POST /api/admin/oauth/clients/c1/keys");
    CHECK(http.last().json() == json(R"({"jwksUri": "https://keys.baander.app/jwks.json"})"));
}

TEST_CASE_FIXTURE(Fixture, "a user's language is saved before the name")
{
    const std::string user = R"({"user": {"publicId": "u1", "email": "a@baander.app"}, "name": "Astrid", "email": "a@baander.app", )"
                             R"("languageSetting": {"key": "language", "storedValue": "en", "storedValueValid": true, "options": [{"value": "en"}, {"value": "de"}]}, )";
    SUBCASE("and the account after it")
    {
        call("users.update", (user + R"("language": "de"})").c_str());
        CHECK(asked() == "PUT /api/admin/users/u1/settings/language");
        CHECK(http.last().json() == json(R"({"value": "de"})"));
        answer(R"({"key": "language"})");
        CHECK_FALSE(outcome);
        CHECK(asked() == "PATCH /api/admin/users/u1");
        CHECK(http.last().json() == json(R"({"name": "Astrid", "email": "a@baander.app"})"));
        answer(R"({"publicId": "u1"})");
        CHECK((*outcome)->value["publicId"] == Json("u1"));
    }
    SUBCASE("which stays as it was when the language is refused")
    {
        call("users.update", (user + R"("language": null})").c_str());
        CHECK(asked() == "DELETE /api/admin/users/u1/settings/language");
        CHECK(http.last().request.body.empty());
        const auto count = http.count();
        refuse(409, "Somebody else changed it.");
        CHECK(outcome->error().message == "Could not reset the language: Somebody else changed it.");
        CHECK(outcome->error().status == 409);
        CHECK(http.count() == count);
    }
    SUBCASE("or not at all when it is the same")
    {
        call("users.update", (user + R"("language": "en"})").c_str());
        CHECK(asked() == "PATCH /api/admin/users/u1");
    }
    SUBCASE("until the screen has gone")
    {
        call("users.update", (user + R"("language": "de"})").c_str());
        connection.disconnect();
        CHECK(http.last().cancelled);
        CHECK_FALSE(outcome);
    }
}

TEST_CASE_FIXTURE(Fixture, "the libraries that could not be saved are named")
{
    call("users.setLibraries", R"({"userId": "u1", "libraries": [{"libraryId": "l1", "name": "Music", "granted": true},
        {"libraryId": "l2", "name": "Films", "granted": false}, {"libraryId": "l3", "name": "Series", "granted": true}]})");
    CHECK(asked() == "PUT /api/admin/users/u1/libraries/l1");
    refuse(409, "The library is being removed.");
    CHECK(asked() == "DELETE /api/admin/users/u1/libraries/l2");
    answer("{}");
    CHECK(asked() == "PUT /api/admin/users/u1/libraries/l3");
    CHECK_FALSE(outcome);
    SUBCASE("") { answer("{}"); CHECK(outcome->error().message == "Access to Music was not saved."); }
    SUBCASE("") { http.last().fail(HttpError::Unreachable); CHECK(outcome->error().message == "Access to Music, Series was not saved."); }
}

TEST_CASE_FIXTURE(Fixture, "party hosting is turned to the other value than the server's")
{
    call("users.toggleHosting", R"({"publicId": "u1"})");
    CHECK(asked() == "GET /api/admin/users/u1/settings");
    SUBCASE("")
    {
        answer(R"([{"key": "language", "value": "en"}, {"key": "party.may_host", "value": true}])");
        CHECK(asked() == "PUT /api/admin/users/u1/settings/party.may_host");
        CHECK(http.last().json() == json(R"({"value": false})"));
        answer(R"({"key": "party.may_host", "value": false})");
        CHECK((*outcome)->value == json(R"({"mayHost": false})"));
    }
    SUBCASE("")
    {
        answer(R"([{"key": "language", "value": "en"}])");
        CHECK(outcome->error().message == "This user has no party hosting permission setting.");
    }
    SUBCASE("")
    {
        refuse(403, "Super admin required.");
        CHECK(outcome->error().message == "Super admin required.");
    }
}

TEST_CASE_FIXTURE(Fixture, "whether an administrator may add users follows the settings of the server")
{
    watch("admin.userPermissions");
    CHECK(asked() == "GET /api/admin/settings");
    answer(R"([{"key": "admin.can_view_users", "value": true}, {"key": "admin.can_create_users", "value": true}])");
    CHECK(seen.back()["value"] == json(R"({"createUsers": true})"));
    CHECK(seen.back()["rows"].empty());
    change("admin-settings");
    pass(1s);
    answer(R"([{"key": "admin.can_view_users", "value": true}, {"key": "admin.can_create_users", "value": false}])");
    CHECK(seen.back()["value"] == json(R"({"createUsers": false})"));

    const auto count = http.count();
    watched.disconnect();
    change("admin-settings");
    pass(1s);
    CHECK(http.count() == count);
}
