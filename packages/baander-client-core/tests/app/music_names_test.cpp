#include "baander/client/app/music_names.h"

#include "baander/client/app/favorite_names.h"
#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"catalog", "activity"};
        addFavoriteNames(names, clock.loop, api, live);
        addMusicNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    void call(std::string_view name, const char *parameters)
    {
        outcomes.clear();
        connection = names.call(name, {.parameters = json(parameters)}, [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); });
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }
    void answer(const char *body, int status = 200) { http.last().answer(status, json(body)); }
    const Json &value() { REQUIRE(outcomes.size() == 1); REQUIRE(outcomes[0]); return outcomes[0]->value; }

    Registry names;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "each kind of media has its own answer for what was played last")
{
    call("activity.recent", R"({"mediaType": "podcasts", "limit": 5})");
    CHECK(asked() == "GET /api/user/recent?limit=5&mediaType=podcasts");
    call("activity.recent", R"({"mediaType": "movies", "limit": 5})");
    CHECK(asked() == "GET /api/user/movies/recent?limit=5");
    answer(R"({"data": [{"publicId": "m", "title": "Mamma Mia!", "year": 2008}]})");
    CHECK(value()["rows"].at(0)["openId"] == Json("m"));
}

TEST_CASE_FIXTURE(Fixture, "the offered media types follow the libraries")
{
    std::vector<Json> offered;
    const auto commands = std::make_shared<Signal<WatchCommand>>();
    connection = names.watch("library.mediaTypes", {.commands = commands}, [&offered](const NamedOutcome &outcome) {
        REQUIRE(outcome);
        offered.push_back(outcome->value["value"]["types"]);
    });
    const Json usual = Json::array({"music", "movies", "tv"});
    CHECK(offered == std::vector{usual});
    CHECK(asked() == "GET /api/libraries");
    answer(R"({"data": [{"publicId": "m", "type": "music"}]})");
    CHECK(offered.size() == 1);

    (*commands)(WatchCommand::Refresh);
    answer(R"({"data": [{"publicId": "m", "type": "music"}, {"publicId": "p", "type": "podcast"}]})");
    CHECK(offered == std::vector{usual, Json::array({"music", "movies", "tv", "podcasts"})});

    (*commands)(WatchCommand::Refresh);
    answer(R"({"error": {"message": "Down"}})", 500);
    CHECK(offered.size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "one call for the offered media types waits for the libraries")
{
    call("library.mediaTypes", "{}");
    CHECK(outcomes.empty());
    answer(R"({"data": [{"publicId": "p", "type": "podcast"}]})");
    CHECK(value()["value"]["types"] == Json::array({"music", "movies", "tv", "podcasts"}));
}

TEST_CASE_FIXTURE(Fixture, "the history reads on past a part that holds films only")
{
    call("activity.periods", R"({"limit": 1, "utcOffset": 60})");
    CHECK(asked() == "GET /api/activity/history?limit=1&offset=0");
    answer(R"({"data": [{"publicId": "f", "movieId": "m"}], "meta": {"total": 3}})");
    CHECK(outcomes.empty());
    CHECK(asked() == "GET /api/activity/history?limit=1&offset=1");
    answer(R"({"data": [{"publicId": "e", "songId": "s", "songTitle": "SOS"}], "meta": {"total": 3}})");
    const Json &period = value()["rows"].at(0);
    CHECK(period["label"] == Json("Older"));
    CHECK(period["items"].at(0)["song"]["title"] == Json("SOS"));
    CHECK(value()["complete"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "similar albums and a timeline are rows of their own")
{
    call("library.albumDuplicates", R"({"publicId": "a"})");
    CHECK(asked() == "GET /api/albums/a/duplicates");
    answer(R"({"data": [{"albums": [{"publicId": "b"}, {"publicId": "a"}]}]})");
    CHECK(value()["rows"].size() == 2);
    CHECK(value()["rows"].at(0)["publicId"] == Json("a"));
    CHECK(value()["total"] == Json(2));

    call("library.timeline", "{}");
    CHECK(asked() == "GET /api/albums/?limit=100&order=asc&page=1&sort=year");
    answer(R"({"data": [{"publicId": "a", "year": 1976}], "meta": {"last_page": 2, "total": 2}})");
    CHECK(outcomes.empty());
    answer(R"({"data": [{"publicId": "b", "year": 1977}], "meta": {"last_page": 2, "total": 2}})");
    CHECK(value()["rows"].size() == 1);
    CHECK(value()["rows"].at(0)["years"].size() == 2);
    CHECK(value()["total"] == Json(2));

    call("recommendations.forYou", R"({"limit": 12})");
    CHECK(asked() == "GET /api/recommendations/for-you?limit=12");
    answer(R"({"data": [{"song": null}, {"song": {"public_id": "s"}}]})");
    CHECK(value()["rows"].size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a favorite is saved also when its screen has gone")
{
    call("favorites.set", R"({"kind": "song", "publicId": "s", "favorite": true})");
    CHECK(asked() == "PUT /api/user/songs/loved/s");
    connection.disconnect();
    CHECK_FALSE(http.last().cancelled);

    call("favorites.set", R"({"kind": "song", "publicId": "s", "favorite": false})");
    answer("{}");
    CHECK(value() == json(R"({"favorite": false, "message": "Removed from Favorites."})"));

    call("favorites.state", R"({"kind": "song", "publicId": "s"})");
    CHECK(asked() == "GET /api/user/songs/loved/state?songIds=s");
    call("favorites.artists", R"({"page": 2})");
    CHECK(asked() == "GET /api/user/artists/loved?limit=48&page=2");
}

TEST_CASE_FIXTURE(Fixture, "what to play is told by name")
{
    call("music.tracks", R"({"kind": "songs", "songs": [{"publicId": "a", "available": false}, {"publicId": "b"}], "index": 1, "name": "Songs", "sourceId": "songs"})");
    CHECK(value()["index"] == Json(0));
    CHECK(value()["tracks"].at(0)["publicId"] == Json("b"));
    call("music.tracks", R"({"kind": "album", "item": {"publicId": "a", "title": "Arrival"}, "shuffle": true})");
    CHECK(asked() == "GET /api/albums/a");
    call("music.tracks", R"({"kind": "radio"})");
    CHECK(outcomes[0].error().code == "missing_parameter");
}

TEST_CASE_FIXTURE(Fixture, "a slug is made of the name of a genre")
{
    call("genres.slug", R"({"name": "Dansk Pop!"})");
    CHECK(value()["slug"] == Json("dansk-pop"));
}
