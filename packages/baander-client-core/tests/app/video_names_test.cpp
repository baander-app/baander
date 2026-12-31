#include "baander/client/app/video_names.h"

#include "baander/client/app/favorite_names.h"
#include "library/live_data_fixture.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"catalog", "activity"};
        addFavoriteNames(names, clock.loop, api, live, std::make_shared<Favorites>(clock.loop, api));
        addVideoNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
        before = http.count();
    }

    struct Watch
    {
        const Json &value() const { return outcomes.back()->value; }
        const Json &row(std::size_t index) const { return value()["rows"].at(index); }
        std::vector<NamedOutcome> outcomes;
        std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
        Connection connection;
    };

    std::unique_ptr<Watch> watch(std::string_view name, const char *parameters)
    {
        auto watch = std::make_unique<Watch>();
        watch->connection = names.watch(name, {.parameters = *Json::parse(parameters), .commands = watch->commands},
                                        [watch = watch.get()](NamedOutcome outcome) { watch->outcomes.push_back(std::move(outcome)); });
        return watch;
    }
    void call(std::string_view name, const char *parameters)
    {
        connection = names.call(name, {.parameters = *Json::parse(parameters)}, [this](NamedOutcome outcome) { answers.push_back(std::move(outcome)); });
    }
    /** A request since the start, or the last one. */
    test::FakeHttp::Exchange &request(std::size_t index) { return http.at(before + index); }
    std::string asked(std::size_t index) { return askedBy(request(index)); }
    std::string asked() { return askedBy(http.last()); }
    static std::string askedBy(const test::FakeHttp::Exchange &call)
    {
        return call.request.method + ' ' + call.target().substr(std::string_view("https://music.baander.app").size());
    }
    static Json data(const char *json) { return Json::object({{"data", *Json::parse(json)}}); }

    Registry names;
    std::size_t before = 0;
    std::vector<NamedOutcome> answers;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "rows to resume are read as far as they are shown and leave when their time runs out")
{
    const auto rows = watch("viewing.continueWatching", R"({"kind": "movie"})");
    CHECK(asked() == "GET /api/user/continue-watching?kind=movie&limit=20&offset=0");
    const std::string soon = isoTime(clock.loop.wallNow() + 1min);
    const auto item = [](const char *id, const std::string &expiresAt) {
        return Json::object({{"titleKind", "movie"}, {"titleId", id}, {"videoId", "v"}, {"title", id}, {"positionSeconds", 65}, {"expiresAt", expiresAt}});
    };
    const auto page = [](Json::Array items, Json next) {
        return Json::object({{"data", Json::object({{"items", std::move(items)}, {"nextOffset", std::move(next)}, {"expiresAt", nullptr}})}});
    };
    http.last().answer(200, page({item("a", soon)}, 20));
    CHECK(rows->row(0)["positionText"] == Json("1:05"));
    CHECK(rows->value()["complete"] == Json(false));
    (*rows->commands)(WatchCommand::More);
    CHECK(asked() == "GET /api/user/continue-watching?kind=movie&limit=20&offset=20");
    http.last().answer(200, page({item("b", "2100-01-01T00:00:00Z")}, nullptr));
    CHECK(rows->value()["rows"].size() == 2);
    CHECK(rows->value()["complete"] == Json(true));

    pass(1min);
    CHECK(asked() == "GET /api/user/continue-watching?kind=movie&limit=20&offset=0");
    http.last().answer(200, page({item("b", "2100-01-01T00:00:00Z")}, nullptr));
    CHECK(rows->value()["rows"].size() == 1);
    CHECK(rows->row(0)["titleId"] == Json("b"));
}

TEST_CASE_FIXTURE(Fixture, "a watched mark is on every row of the title once the server has it")
{
    const auto list = watch("movies.list", R"({"sort": "title_asc"})");
    CHECK(asked(0) == "GET /api/movies/?limit=24&page=1&sort=title_asc");
    request(0).answer(200, data(R"([{"publicId": "a", "watched": false}, {"publicId": "b", "watched": false}])"));
    const auto movie = watch("movies.movie", R"({"movieId": "b"})");
    request(1).answer(200, data(R"({"publicId": "b", "watched": false})"));

    call("viewing.setWatched", R"({"kind": "movie", "publicId": "b", "watched": true})");
    CHECK(asked() == "PUT /api/activity/watched/movie/b");
    CHECK(http.last().json() == *Json::parse(R"({"watched": true})"));
    CHECK(list->row(1)["watched"] == Json(false));
    SUBCASE("after its answer")
    {
        auto &write = http.last();
        change("catalog");
        pass(1s);
        REQUIRE(http.count() == before + 5);
        write.answer(200, data(R"({"watched": true})"));
        // The answers of the reads before it could bring the old value back.
        CHECK(request(3).cancelled);
        CHECK(request(4).cancelled);
        CHECK(answers.back().has_value());
        CHECK(list->row(1)["watched"] == Json(true));
        CHECK(list->row(0)["watched"] == Json(false));
        CHECK(movie->value()["value"]["watched"] == Json(true));
    }
    SUBCASE("and not after a refusal")
    {
        http.last().answer(500, Json::object());
        CHECK(answers.back().error().message == "Could not update the watched state. Try again.");
        CHECK(list->row(1)["watched"] == Json(false));
        CHECK(movie->value()["value"]["watched"] == Json(false));
    }
}

TEST_CASE_FIXTURE(Fixture, "a favorite changes after the server's answer and stays on a refusal")
{
    const auto state = watch("favorites.state", R"({"kind": "movie", "publicId": "a"})");
    CHECK(asked() == "GET /api/user/movies/loved/state?movieIds=a");
    http.last().answer(200, data(R"({"a": false})"));
    CHECK(state->value()["value"]["favorite"] == Json(false));

    call("favorites.set", R"({"kind": "movie", "publicId": "a", "favorite": true})");
    CHECK(asked() == "PUT /api/user/movies/loved/a");
    http.last().answer(503, Json::object());
    CHECK(answers.back().error().message == "Could not update Favorites. Try again.");
    CHECK(state->value()["value"]["favorite"] == Json(false));

    call("favorites.set", R"({"kind": "movie", "publicId": "a", "favorite": true})");
    http.last().answer(200, data("{}"));
    CHECK(state->value()["value"]["favorite"] == Json(true));
    CHECK(answers.back()->value["message"] == Json("Added to Favorites."));

    const auto list = watch("favorites.movies", R"({"limit": 24})");
    CHECK(asked() == "GET /api/user/movies/loved?limit=24&page=1");
    http.last().answer(200, data(R"([{"publicId": "a", "year": 2016}])"));
    CHECK(list->row(0)["cardLine"] == Json("2016"));
    call("favorites.set", R"({"kind": "movie", "publicId": "a", "favorite": false})");
    CHECK(asked() == "DELETE /api/user/movies/loved/a");
    http.last().answer(200, data("{}"));
    CHECK(state->value()["value"]["favorite"] == Json(false));
    CHECK(asked() == "GET /api/user/movies/loved?limit=24&page=1");
}

TEST_CASE_FIXTURE(Fixture, "a collection shows its new order and name, and an order over another client's is refused")
{
    const auto collection = watch("movies.collection", R"({"collectionId": "c"})");
    CHECK(asked() == "GET /api/movies/collections/c");
    http.last().answer(200, data(R"({"publicId": "c", "name": "Crime", "revision": 3, "count": 2, "movies": [{"publicId": "a", "year": 1995}, {"publicId": "b"}]})"));
    CHECK(collection->value()["value"]["countText"] == Json("2 movies"));
    CHECK(collection->row(0)["cardLine"] == Json("1995"));

    call("movies.orderCollection", R"({"collectionId": "c", "revision": 3, "movieIds": ["b", "a"]})");
    CHECK(asked() == "PUT /api/movies/collections/c/order");
    CHECK(http.last().json() == *Json::parse(R"({"revision": 3, "movieIds": ["b", "a"]})"));
    http.last().answer(200, data(R"({"publicId": "c", "name": "Crime", "revision": 4, "count": 2, "movies": [{"publicId": "b"}, {"publicId": "a", "year": 1995}]})"));
    CHECK(collection->row(0)["publicId"] == Json("b"));
    CHECK(collection->row(1)["cardLine"] == Json("1995"));
    CHECK(collection->value()["value"]["revision"] == Json(4));

    call("movies.renameCollection", R"({"collectionId": "c", "name": "Krimi"})");
    CHECK(asked() == "PATCH /api/movies/collections/c");
    http.last().answer(200, data(R"({"publicId": "c", "name": "Krimi", "revision": 5, "count": 2})"));
    CHECK(collection->value()["value"]["name"] == Json("Krimi"));
    CHECK(collection->value()["rows"].size() == 2);

    call("movies.orderCollection", R"({"collectionId": "c", "revision": 3, "movieIds": ["a", "b"]})");
    http.last().answer(409, *Json::parse(R"({"error": {"message": "Stale revision."}})"));
    CHECK(answers.back().error().message == "This collection changed. Reload it before changing its order.");
    CHECK(answers.back().error().status == 409);
    CHECK(collection->row(0)["publicId"] == Json("b"));
}

TEST_CASE_FIXTURE(Fixture, "a series opens at the season of its next episode once that is known")
{
    const auto series = watch("series.series", R"({"seriesId": "s"})");
    CHECK(asked(0) == "GET /api/user/continue-watching?kind=episode&limit=20&offset=0");
    CHECK(asked(1) == "GET /api/user/up-next?limit=20&offset=0");
    CHECK(asked(2) == "GET /api/tv/series/s");
    request(2).answer(200, data(R"({"publicId": "s", "name": "Severance", "seasons": [{"publicId": "s1", "number": 1}, {"publicId": "s2", "number": 2}]})"));
    CHECK(series->value()["loading"] == Json(false));
    CHECK(series->value()["value"]["opensAt"].isNull());
    SUBCASE("which is the one in progress, that the server leaves out of those to watch next")
    {
        request(1).answer(200, data(R"({"nextOffset": null, "items": []})"));
        CHECK(series->value()["value"]["opensAt"].isNull());
        request(0).answer(200, data(R"({"nextOffset": null, "items": [
            {"titleKind": "episode", "titleId": "ep", "videoId": "v", "title": "Troy", "seriesTitle": "Severance", "seasonNumber": 2, "episodeNumber": 5, "positionSeconds": 60}]})"));
        CHECK(series->value()["value"]["opensAt"] == Json("s2"));
        CHECK(series->value()["value"]["nextEpisode"]["resumes"] == Json(true));
        CHECK(series->value()["value"]["nextEpisode"]["positionText"] == Json("1:00"));
    }
    SUBCASE("which another series has not")
    {
        request(0).answer(200, data(R"({"nextOffset": null, "items": []})"));
        request(1).answer(200, data(R"({"nextOffset": null, "items": [
            {"titleKind": "episode", "titleId": "x", "videoId": "v", "title": "Pilot", "seriesTitle": "Lost", "seasonNumber": 1, "episodeNumber": 1},
            {"titleKind": "episode", "titleId": "ep", "videoId": "v", "title": "Troy", "seriesTitle": "Severance", "seasonNumber": 2, "episodeNumber": 5}]})"));
        CHECK(series->value()["value"]["opensAt"] == Json("s2"));
        CHECK(series->value()["value"]["nextEpisode"]["title"] == Json("Troy"));
        CHECK(series->value()["value"]["nextEpisode"]["label"] == Json("S02 E05"));
    }
    SUBCASE("or at the first one when nobody can say")
    {
        request(0).answer(500, Json::object());
        request(1).answer(500, Json::object());
        CHECK(series->value()["value"]["opensAt"] == Json("s1"));
        CHECK(series->value()["value"]["nextEpisode"].isNull());
    }
}

TEST_CASE_FIXTURE(Fixture, "the episodes of a season and those without one are lists")
{
    const auto season = watch("series.episodes", R"({"seriesId": "s", "season": "s2", "page": 3})");
    CHECK(asked() == "GET /api/tv/series/s/episodes?limit=50&page=3&season=s2");
    const auto loose = watch("series.episodes", R"({"seriesId": "s", "season": "unseasoned"})");
    CHECK(asked() == "GET /api/tv/series/s/episodes?limit=50&page=1&unseasoned=true");
}

namespace {

/** Asks for the episodes beside one of a series with the specials and three seasons. */
struct NeighboursFixture : Fixture
{
    void ask(const char *episode, const char *season)
    {
        call("series.neighbours", Json::object({{"episode", Json::object({{"publicId", episode}, {"seriesPublicId", "s"}, {"seasonKey", season}})}}).dump().c_str());
    }
    static Json row(const std::string &id, bool hasVideo = true)
    {
        Json videos = Json::array();
        if (hasVideo) videos.append(Json::object({{"publicId", "video-" + id}}));
        return Json::object({{"publicId", id}, {"name", "The " + id}, {"seriesPublicId", "s"}, {"videos", std::move(videos)}});
    }
    void answerEpisodes(std::initializer_list<Json> rows) { http.last().answer(200, Json::object({{"data", Json::array(rows)}})); }
    void answerSeries()
    {
        http.last().answer(200, data(R"({"publicId": "s", "name": "Severance", "seasons": [{"publicId": "s0", "number": 0}, {"publicId": "s2", "number": 2},
            {"publicId": "s1", "number": 1}, {"publicId": "s3", "number": 3}]})"));
    }
    std::string previous() const { return answers.at(0)->value["previous"]["publicId"].string(); }
    std::vector<std::string> following() const
    {
        std::vector<std::string> ids;
        for (const Json &episode : answers.at(0)->value["following"].items()) ids.push_back(episode["publicId"].string());
        return ids;
    }
};

using Ids = std::vector<std::string>;

} // namespace

TEST_CASE_FIXTURE(NeighboursFixture, "the episodes beside one are those of its season that have a video")
{
    ask("c", "s2");
    CHECK(asked() == "GET /api/tv/series/s/episodes?limit=100&page=1&season=s2");
    answerEpisodes({row("a"), row("b", false), row("c"), row("d"), row("e", false), row("f")});
    REQUIRE(answers.size() == 1);
    REQUIRE(answers[0]);
    CHECK(previous() == "a");
    CHECK(following() == Ids{"d", "f"});
    CHECK(answers[0]->value["following"].at(0)["playsVideoId"] == Json("video-d"));
    CHECK(answers[0]->value["previous"]["displayName"] == Json("The a"));
}

TEST_CASE_FIXTURE(NeighboursFixture, "at the end of a season the episodes of the next one follow, and at its start the last one of the season before")
{
    SUBCASE("in a season between two")
    {
        ask("a", "s2");
        answerEpisodes({row("a")});
        CHECK(asked() == "GET /api/tv/series/s");
        answerSeries();
        CHECK(asked() == "GET /api/tv/series/s/episodes?limit=100&page=1&season=s1");
        answerEpisodes({row("x"), row("y"), row("z", false)});
        CHECK(asked() == "GET /api/tv/series/s/episodes?limit=100&page=1&season=s3");
        answerEpisodes({row("m"), row("n")});
        REQUIRE(answers.size() == 1);
        CHECK(previous() == "y");
        CHECK(following() == Ids{"m", "n"});
    }
    SUBCASE("in the first season, which the specials do not precede")
    {
        ask("a", "s1");
        answerEpisodes({row("a"), row("b")});
        answerSeries();
        REQUIRE(answers.size() == 1);
        CHECK(previous().empty());
        CHECK(following() == Ids{"b"});
    }
    SUBCASE("in the last season")
    {
        ask("b", "s3");
        answerEpisodes({row("a"), row("b")});
        answerSeries();
        REQUIRE(answers.size() == 1);
        CHECK(previous() == "a");
        CHECK(following().empty());
    }
    SUBCASE("among those without a season, which stand in no order with the others")
    {
        ask("a", "unseasoned");
        CHECK(asked() == "GET /api/tv/series/s/episodes?limit=100&page=1&unseasoned=true");
        answerEpisodes({row("a")});
        answerSeries();
        REQUIRE(answers.size() == 1);
        CHECK(answers[0]->value["previous"].isNull());
        CHECK(following().empty());
    }
}

TEST_CASE_FIXTURE(NeighboursFixture, "a long season is read to its end, and an episode that is not in it has nothing beside it")
{
    ask("e100", "s2");
    Json rows = Json::array();
    for (int i = 0; i < 100; ++i) rows.append(row("e" + std::to_string(i)));
    http.last().answer(200, Json::object({{"data", std::move(rows)}}));
    CHECK(asked() == "GET /api/tv/series/s/episodes?limit=100&page=2&season=s2");
    SUBCASE("with it")
    {
        answerEpisodes({row("e100"), row("e101")});
        REQUIRE(answers.size() == 1);
        CHECK(previous() == "e99");
        CHECK(following() == Ids{"e101"});
    }
    SUBCASE("without it")
    {
        answerEpisodes({});
        REQUIRE(answers.size() == 1);
        CHECK(answers[0]->value["previous"].isNull());
        CHECK(following().empty());
    }
    SUBCASE("unless the server refuses")
    {
        http.last().answer(500, Json::object());
        REQUIRE(answers.size() == 1);
        CHECK(answers[0].error().status == 500);
    }
}
