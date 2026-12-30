#include "baander/client/app/search_names.h"

#include "baander/client/app/audiobook_names.h"
#include "baander/client/app/library_names.h"
#include "baander/client/app/music_names.h"
#include "baander/client/app/podcast_names.h"
#include "baander/client/app/radio_names.h"
#include "baander/client/app/video_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"catalog"};
        addSearchNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    Registry::Report receive()
    {
        return [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); };
    }
    void answer(int status = 200)
    {
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (http.at(i).isOpen() && http.at(i).target().contains("?")) {
                http.at(i).answer(status, *Json::parse(R"({"data": [{"publicId": "x", "title": "X"}]})"));
            }
        }
    }

    Registry names;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

const Json kWords = *Json::parse(R"({"q": "abba"})");

Json json(const char *text) { return *Json::parse(text); }

/** The names that `search.kinds` and `search.found` read. */
struct KindsFixture : test::LiveDataFixture
{
    KindsFixture()
    {
        families = {"catalog", "libraries", "activity", "radio"};
        addSearchNames(names, clock.loop, api, live);
        addAudiobookNames(names, clock.loop, api, live);
        addLibraryNames(names, clock.loop, api, live);
        addMusicNames(names, clock.loop, api, live);
        addPodcastNames(names, clock.loop, api, live);
        addRadioNames(names, clock.loop, api, live);
        addVideoNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    void watch(std::string_view name, Json parameters = {})
    {
        outcomes.clear();
        connection = names.watch(name, {.parameters = std::move(parameters), .commands = commands}, [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); });
    }
    void find(const char *kind, const char *words) { watch("search.found", Json::object({{"kind", kind}, {"q", words}})); }
    std::string asked() { return http.last().target().substr(std::string_view("https://music.baander.app").size()); }
    void answer(const char *data, int status = 200) { http.last().answer(status, Json::object({{"data", json(data)}})); }
    /** The answer of a kind to these rows of the server. */
    Json found(const char *kind, const char *rows)
    {
        find(kind, "a&b");
        answer(rows);
        return state()["rows"];
    }
    const Json &state() const { return outcomes.back()->value; }
    std::string kinds() const
    {
        std::string ids;
        for (const Json &kind : state()["rows"].items()) ids += kind["id"].string() + ' ';
        return ids;
    }

    Registry names;
    std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a watched search follows the server while it is shown")
{
    auto commands = std::make_shared<Signal<WatchCommand>>();
    connection = names.watch("search.music", {.parameters = kWords, .commands = commands}, receive());
    REQUIRE(outcomes.size() == 1);
    CHECK(outcomes[0]->value["loading"] == Json(true));
    answer();
    CHECK(outcomes.back()->value["loading"] == Json(false));
    CHECK(outcomes.back()->value["value"]["albums"].at(0)["title"] == Json("X"));

    const auto count = http.count();
    (*commands)(WatchCommand::Hide);
    change("catalog");
    pass(1s);
    CHECK(http.count() == count);
    (*commands)(WatchCommand::Show);
    pass(1s);
    CHECK(http.count() == count + 3);
    connection.disconnect();
    CHECK(http.last().cancelled);
}

TEST_CASE_FIXTURE(Fixture, "a call searches once")
{
    connection = names.call("search.music", {.parameters = kWords}, receive());
    CHECK(outcomes.empty());
    SUBCASE("and finds something")
    {
        answer();
        REQUIRE(outcomes.size() == 1);
        CHECK(outcomes[0]->value["value"]["songs"].size() == 1);
    }
    SUBCASE("or fails")
    {
        answer(500);
        REQUIRE(outcomes.size() == 1);
        CHECK(outcomes[0].error().message == "Could not search music. Try again.");
    }
}

TEST_CASE_FIXTURE(Fixture, "movies come with people, franchises and collections, and how many films each has")
{
    connection = names.call("search.movies", {.parameters = kWords}, receive());
    CHECK(http.last().target() == "https://music.baander.app/api/movies/search?q=abba");
    http.last().answer(200, *Json::parse(R"({"data": {"people": [{"name": "Meryl Streep", "movieCount": 1}], "franchises": [{"name": "Mamma Mia!", "count": 2}]}})"));
    REQUIRE(outcomes.size() == 1);
    const Json &value = outcomes[0]->value["value"];
    CHECK(value["people"].at(0)["countText"] == Json("1 movie"));
    CHECK(value["franchises"].at(0)["countText"] == Json("2 movies"));
    CHECK(value["movies"].isArray());
    CHECK(value["collections"].empty());
}

TEST_CASE_FIXTURE(KindsFixture, "a search has the kinds that the libraries of the member have, and the radio")
{
    watch("search.kinds");
    CHECK(asked() == "/api/libraries");
    CHECK(state()["loading"] == Json(true));
    CHECK(state()["rows"].empty());
    answer(R"([{"publicId": "f", "type": "movie"}, {"publicId": "m", "type": "music"}])");
    CHECK(state()["loading"] == Json(false));
    CHECK(kinds() == "albums artists songs movies stations ");
    CHECK(state()["rows"].at(3) == json(R"({"id": "movies", "title": "Movies", "kind": "movie", "shape": "poster"})"));

    // Another name of a library is no news.
    const auto told = outcomes.size();
    (*commands)(WatchCommand::Refresh);
    answer(R"([{"publicId": "f", "type": "movie", "name": "Film"}, {"publicId": "m", "type": "music"}])");
    CHECK(outcomes.size() == told);

    (*commands)(WatchCommand::Refresh);
    answer(R"([{"publicId": "t", "type": "tv_show"}, {"publicId": "p", "type": "podcast"}, {"publicId": "b", "type": "audiobook"}, {"publicId": "r", "type": "publication"}])");
    CHECK(kinds() == "series shows episodes books authors bookSeries stations ");
    (*commands)(WatchCommand::Refresh);
    answer("[]");
    CHECK(kinds() == "stations ");
}

TEST_CASE_FIXTURE(KindsFixture, "without an answer about the libraries every kind is searched")
{
    watch("search.kinds");
    http.last().answer(500);
    CHECK(kinds() == "albums artists songs movies series shows episodes books authors bookSeries stations ");
    CHECK(state()["failure"].isNull());
}

TEST_CASE_FIXTURE(KindsFixture, "each kind is asked for at its own list, and nothing without words")
{
    for (const auto &[kind, target] : {
             std::pair("albums", "/api/albums/?limit=20&order=asc&page=1&q=a%26b&sort=title"),
             std::pair("artists", "/api/artists/?limit=20&order=asc&page=1&q=a%26b&sort=name"),
             std::pair("songs", "/api/songs/?limit=20&order=asc&q=a%26b&sort=title"),
             std::pair("movies", "/api/movies/?limit=20&page=1&q=a%26b"),
             std::pair("series", "/api/tv/series?limit=20&page=1&q=a%26b"),
             std::pair("shows", "/api/podcasts/shows?limit=20&page=1&q=a%26b"),
             std::pair("episodes", "/api/podcasts/episodes?limit=20&page=1&q=a%26b"),
             std::pair("books", "/api/audiobooks?limit=20&page=1&q=a%26b"),
             std::pair("authors", "/api/audiobooks/authors?limit=20&page=1&q=a%26b"),
             std::pair("bookSeries", "/api/audiobooks/series?limit=20&page=1&q=a%26b"),
             std::pair("stations", "/api/radio/stations?limit=20&offset=0&q=a%26b"),
         }) {
        find(kind, " a&b ");
        CHECK(asked() == target);
    }
    const auto count = http.count();
    find("stations", "  ");
    CHECK(http.count() == count);
    CHECK(state()["loading"] == Json(false));
    CHECK(state()["rows"].empty());
    find("magazines", "a");
    CHECK(outcomes.back().error().message == "The parameter kind is missing.");
}

TEST_CASE_FIXTURE(KindsFixture, "a kind that fails says so and is searched again")
{
    find("stations", "kysten");
    CHECK(state()["loading"] == Json(true));
    http.last().answer(500);
    CHECK(state()["failure"]["message"] == Json("The stations could not be loaded."));
    (*commands)(WatchCommand::Retry);
    CHECK(state()["loading"] == Json(true));
    answer(R"([{"publicId": "k", "name": "Radio Kysten", "country": "Denmark", "genres": ["Jazz"]}])");
    CHECK(state()["failure"].isNull());
    CHECK(state()["rows"].at(0)["placeText"] == Json("Denmark · Jazz"));
}

TEST_CASE_FIXTURE(KindsFixture, "a result says under its name what tells it from another")
{
    CHECK(found("albums", R"([{"publicId": "a", "title": "Arrival", "artists": [{"name": "ABBA"}, {"name": "Benny"}], "year": 1976, "coverImage": {"url": "/api/images/a/file"}},
                              {"publicId": "b", "title": "Best", "year": 1980}, {"publicId": "c", "title": "Collected", "type": "compilation", "coverImage": null}])")
          == json(R"([{"kind": "album", "publicId": "a", "title": "Arrival", "subtitle": "ABBA, Benny", "artworkUrl": "/api/images/a/file"},
                      {"kind": "album", "publicId": "b", "title": "Best", "subtitle": "1980", "artworkUrl": ""},
                      {"kind": "album", "publicId": "c", "title": "Collected", "subtitle": "compilation", "artworkUrl": ""}])"));
    CHECK(found("artists", R"([{"publicId": "abba", "name": "ABBA", "disambiguation": "Swedish pop group", "coverImage": {"url": "/api/images/abba/file"}}])")
          == json(R"([{"kind": "artist", "publicId": "abba", "title": "ABBA", "subtitle": "Swedish pop group", "artworkUrl": "/api/images/abba/file"}])"));
    CHECK(found("songs", R"([{"publicId": "queen", "title": "Dancing Queen", "artistName": "ABBA", "albumName": "Arrival", "albumId": "a", "length": 230.5, "available": false},
                             {"publicId": "sos", "title": "SOS", "albumName": "ABBA", "albumId": "b"}])")
          == json(R"([{"kind": "song", "publicId": "queen", "title": "Dancing Queen", "subtitle": "ABBA", "artistName": "ABBA", "albumName": "Arrival", "albumId": "a",
                       "length": 230.5, "available": false, "artworkUrl": "/api/albums/a/cover?preset=small"},
                      {"kind": "song", "publicId": "sos", "title": "SOS", "subtitle": "ABBA", "artistName": "", "albumName": "ABBA", "albumId": "b",
                       "length": 0, "available": true, "artworkUrl": "/api/albums/b/cover?preset=small"}])"));
    CHECK(found("movies", R"([{"publicId": "arrival", "title": "Arrival", "year": 2016, "posterUrl": "/api/images/poster/file"}])")
          == json(R"([{"kind": "movie", "publicId": "arrival", "title": "Arrival", "subtitle": "2016", "artworkUrl": "/api/images/poster/file"}])"));
    CHECK(found("series", R"([{"publicId": "matador", "name": "Matador", "overview": "A town between two wars.", "posterUrl": null}])")
          == json(R"([{"kind": "series", "publicId": "matador", "title": "Matador", "subtitle": "A town between two wars.", "artworkUrl": ""}])"));
}

TEST_CASE_FIXTURE(KindsFixture, "an episode that is marked as finished says so in the results at once")
{
    find("episodes", "pier");
    answer(R"([{"publicId": "e", "title": "The Old Pier", "durationMs": 60000, "listening": {"finishedAt": null}}])");
    CHECK(state()["rows"].at(0)["isFinished"] == Json(false));
    const Connection change = names.call("podcasts.setFinished", {.parameters = json(R"({"episodeId": "e", "finished": true})")}, [](const NamedOutcome &) {});
    http.last().answer(200, json(R"({"data": {}})"));
    pass(1s);
    CHECK(asked() == "/api/podcasts/episodes?limit=20&page=1&q=pier");
    answer(R"([{"publicId": "e", "title": "The Old Pier", "durationMs": 60000, "listening": {"finishedAt": "2026-12-29T10:00:00Z"}}])");
    CHECK(state()["rows"].at(0)["isFinished"] == Json(true));
}
