#include "baander/client/library/own_changes.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>
#include <utility>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        goLive();
        resource.setShown(true);
        changes.follow(resource, scope);
        resource.open({.path = "/api/things/a", .families = {"playlists"}});
    }

    void send(OwnChanges::Show show = {})
    {
        outcome.reset();
        changes.send(jsonRequest("PATCH", "/api/things/a", Json::object({{"name", "b"}})), "It could not be saved.",
                     [this](std::expected<Json, Failure> told) {
            seenLoading = resource.state().loading;
            outcome = std::move(told);
        }, std::move(show));
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }
    Json name() const { return resource.state().value["name"]; }

    OwnChanges changes{clock.loop, api};
    Resource resource{clock.loop, api, live};
    std::optional<std::expected<Json, Failure>> outcome;
    bool seenLoading = false;
    Scope scope;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a change is read again before the one who asked hears of it")
{
    http.last().answer(200, json(R"({"data": {"name": "a"}})"));
    send();
    http.last().answer(200, json(R"({"data": {"saved": true}})"));
    CHECK((**outcome)["saved"] == Json(true));
    CHECK(asked() == "GET /api/things/a");
    CHECK(name() == Json("a"));
    http.last().answer(200, json(R"({"data": {"name": "b"}})"));
    CHECK(name() == Json("b"));
}

TEST_CASE_FIXTURE(Fixture, "an answer from before a change is asked for once more")
{
    auto &before = http.last();
    send();
    http.last().answer(204);
    CHECK(before.cancelled);
    CHECK(seenLoading);
    CHECK(asked() == "GET /api/things/a");
}

TEST_CASE_FIXTURE(Fixture, "a change that can be shown as it is takes no further read")
{
    http.last().answer(200, json(R"({"data": {"publicId": "a", "name": "a"}})"));
    send([](Resource &shown, const Json &saved) { shown.merge(Json::object({{"publicId", "a"}, {"name", saved["name"]}})); });
    http.last().answer(200, json(R"({"data": {"name": "b"}})"));
    CHECK(name() == Json("b"));
    CHECK(asked() == "PATCH /api/things/a");
}

TEST_CASE_FIXTURE(Fixture, "a change cannot be shown in what has not been read yet, which is asked for once more")
{
    auto &before = http.last();
    send([](Resource &shown, const Json &) { shown.merge(Json::object({{"publicId", "a"}, {"name", "b"}})); });
    http.last().answer(200, json(R"({"data": {}})"));
    CHECK(before.cancelled);
    CHECK(asked() == "GET /api/things/a");
}

TEST_CASE_FIXTURE(Fixture, "a refusal says why, and reads again when the server has something else")
{
    http.last().answer(200, json(R"({"data": {"name": "a"}})"));
    const auto refused = [this](int status, const char *body) {
        send();
        http.last().answer(status, json(body));
        return outcome->error().message;
    };
    CHECK(refused(500, "{}") == "It could not be saved.");
    CHECK(refused(422, R"({"error": {"message": "The name is taken."}})") == "The name is taken.");
    CHECK(asked() == "PATCH /api/things/a");
    CHECK(refused(409, "{}") == "It could not be saved.");
    CHECK(asked() == "GET /api/things/a");
}

TEST_CASE_FIXTURE(Fixture, "what is shown stays as it is until the last of several changes is through")
{
    http.last().answer(200, json(R"({"data": {"name": "a"}})"));
    std::optional<Connection> together = changes.hold();
    send();
    http.last().answer(204);
    CHECK(asked() == "PATCH /api/things/a");
    change("playlists");
    clock.advance(std::chrono::seconds(1));
    CHECK(asked() == "PATCH /api/things/a");

    // One that comes to be shown meanwhile waits as well.
    Resource late{clock.loop, api, live};
    late.setShown(true);
    changes.follow(late, scope);
    late.open({.path = "/api/things/late"});
    CHECK(asked() == "GET /api/things/late");
    const auto count = http.count();
    together.reset();
    CHECK(http.count() == count + 2);
}

TEST_CASE_FIXTURE(Fixture, "two changes of the same thing reach the server one after the other, so that the last one stays")
{
    http.last().answer(200, json(R"({"data": {"name": "a"}})"));
    const auto rename = [this](const char *name) {
        changes.send(jsonRequest("PATCH", "/api/things/a", Json::object({{"name", name}})), "", [this](std::expected<Json, Failure> told) { outcome = std::move(told); });
        return http.count();
    };
    const auto count = rename("b");
    CHECK(rename("c") == count);
    // Another thing need not wait.
    changes.send(jsonRequest("PATCH", "/api/things/other", {}), "", [](std::expected<Json, Failure>) {});
    auto &other = http.last();
    CHECK(other.target().ends_with("/api/things/other"));
    other.answer(204);
    CHECK(http.count() == count + 1);

    // A refusal does not hold up the ones behind it, and what is shown is read once, at the end.
    http.at(count - 1).answer(500);
    CHECK_FALSE(outcome->has_value());
    CHECK(*Json::parse(http.last().request.body) == Json::object({{"name", "c"}}));
    CHECK(http.count() == count + 2);
    http.last().answer(204);
    CHECK(outcome->has_value());
    CHECK(asked() == "GET /api/things/a");
}

TEST_CASE("a change is saved also when the one who asked has gone")
{
    test::LiveDataFixture with;
    with.goLive();
    OwnChanges changes(with.clock.loop, with.api);
    {
        Scope asking;
        changes.send(jsonRequest("DELETE", "/api/things/a", {}), "", asking.callback([](std::expected<Json, Failure>) { FAIL("it has gone"); }));
    }
    CHECK(with.http.last().isOpen());
    with.http.last().answer(204);
}
