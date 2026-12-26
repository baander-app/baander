#include "baander/client/library/favorites.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>
#include <utility>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"activity"};
        goLive();
        resource.setShown(true);
    }

    void open(const char *kind, const char *publicId)
    {
        favorites.follow(kind, publicId, resource, scope);
        resource.open(std::string_view(publicId).empty() ? Favorites::all(kind) : Favorites::one(kind, publicId));
    }
    void set(bool favorite, const char *kind = "album", const char *publicId = "a")
    {
        outcome.reset();
        favorites.set(kind, publicId, favorite, [this](std::expected<bool, Failure> told) { outcome = std::move(told); });
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }
    Json shown() const { return resource.state().value["favorite"]; }

    Favorites favorites{clock.loop, api};
    Resource resource{clock.loop, api, live};
    std::optional<std::expected<bool, Failure>> outcome;
    Scope scope;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a favorite changes once the server has it")
{
    open("album", "a");
    CHECK(asked() == "GET /api/user/albums/loved/state?albumIds=a");
    http.last().answer(200, json(R"({"data": {"a": false}})"));
    CHECK(shown() == Json(false));

    set(true);
    CHECK(asked() == "PUT /api/user/albums/loved/a");
    CHECK(shown() == Json(false));
    http.last().answer(200, json(R"({"data": {}})"));
    CHECK(shown() == Json(true));
    CHECK(*outcome == true);

    set(false);
    CHECK(asked() == "DELETE /api/user/albums/loved/a");
    CHECK(http.last().request.body.empty());
    http.last().answer(204);
    CHECK(shown() == Json(false));

    set(true, "album", "b");
    http.last().answer(200);
    set(true, "artist", "a");
    http.last().answer(200);
    CHECK(shown() == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a refusal leaves a favorite as it was")
{
    open("album", "a");
    http.last().answer(200, json(R"({"data": {"a": true}})"));
    set(false);
    http.last().answer(500);
    CHECK(shown() == Json(true));
    CHECK(outcome->error().message == "Could not update Favorites. Try again.");
    set(false);
    http.last().answer(422, json(R"({"error": {"message": "This album is gone."}})"));
    CHECK(outcome->error().message == "This album is gone.");
    CHECK(shown() == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "an answer from before a change does not bring the old value back")
{
    open("album", "a");
    SUBCASE("the first one")
    {
        auto &before = http.last();
        set(true);
        http.last().answer(200);
        CHECK(before.cancelled);
        CHECK(resource.state().loading);
    }
    SUBCASE("one after a change on the server")
    {
        http.last().answer(200, json(R"({"data": {"a": false}})"));
        resource.refresh();
        auto &before = http.last();
        set(true);
        CHECK(before.cancelled);
        http.last().answer(200);
        CHECK(shown() == Json(true));
        pass(1s);
    }
    CHECK(asked() == "GET /api/user/albums/loved/state?albumIds=a");
    http.last().answer(200, json(R"({"data": {"a": true}})"));
    CHECK(shown() == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "a list is read again when one of its kind has changed")
{
    open("song", "");
    CHECK(asked() == "GET /api/user/songs/loved?limit=48&page=1");
    http.last().answer(200, json(R"({"data": [{"publicId": "s"}], "meta": {"last_page": 1, "total": 1}})"));
    const auto count = http.count();
    set(false, "song", "s");
    http.last().answer(204);
    CHECK(http.count() == count + 2);
    CHECK(asked() == "GET /api/user/songs/loved?limit=48&page=1");
    set(false, "album", "a");
    http.last().answer(204);
    CHECK(http.count() == count + 3);
}

TEST_CASE_FIXTURE(Fixture, "nothing is asked about nothing")
{
    const auto count = http.count();
    open("album", "x");
    resource.open(Favorites::one("album", ""));
    CHECK_FALSE(resource.state().loading);
    resource.open(Favorites::one("playlist", "a"));
    CHECK_FALSE(resource.state().loading);
    CHECK(http.count() == count + 1);
    set(true, "playlist", "a");
    CHECK(outcome->error().code == "missing_parameter");
    CHECK(http.count() == count + 1);
    resource.open(Favorites::one("album", "a"));
    http.last().answer(200, json(R"({"data": []})"));
    CHECK(shown().isNull());
}

TEST_CASE_FIXTURE(Fixture, "several favorites are set one after the other")
{
    std::string said;
    const auto set = [&](std::vector<std::string> songs, bool favorite) {
        said.clear();
        favorites.setAll("song", std::move(songs), favorite, [&said](std::expected<Json, Failure> outcome) {
            said = outcome ? (*outcome)["message"].string() : "refused: " + outcome.error().message;
        });
    };
    set({"a", "b"}, true);
    http.last().answer(204);
    CHECK(said.empty());
    CHECK(http.last().target().ends_with("/api/user/songs/loved/b"));
    http.last().answer(204);
    CHECK(said == "2 songs added to Favorites.");
    set({"a", "b", "c"}, false);
    http.last().answer(204);
    http.last().answer(500);
    CHECK(said == "refused: 1 of 3 songs was removed from Favorites. Could not update Favorites. Try again.");
    set({}, true);
    CHECK(said.starts_with("refused"));
}
