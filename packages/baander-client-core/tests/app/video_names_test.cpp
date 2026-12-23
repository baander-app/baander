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
        addFavoriteNames(names, clock.loop, api, live);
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
    CHECK(asked(0) == "GET /api/user/up-next?limit=20&offset=0");
    CHECK(asked(1) == "GET /api/tv/series/s");
    request(1).answer(200, data(R"({"publicId": "s", "name": "Severance", "seasons": [{"publicId": "s1", "number": 1}, {"publicId": "s2", "number": 2}]})"));
    CHECK(series->value()["loading"] == Json(false));
    CHECK(series->value()["value"]["opensAt"].isNull());
    SUBCASE("which another series has not")
    {
        request(0).answer(200, data(R"({"nextOffset": null, "items": [
            {"titleKind": "episode", "titleId": "x", "videoId": "v", "title": "Pilot", "seriesTitle": "Lost", "seasonNumber": 1, "episodeNumber": 1},
            {"titleKind": "episode", "titleId": "ep", "videoId": "v", "title": "Troy", "seriesTitle": "Severance", "seasonNumber": 2, "episodeNumber": 5}]})"));
        CHECK(series->value()["value"]["opensAt"] == Json("s2"));
        CHECK(series->value()["value"]["nextEpisode"]["title"] == Json("Troy"));
        CHECK(series->value()["value"]["nextEpisode"]["label"] == Json("S02 E05"));
    }
    SUBCASE("or at the first one when nobody can say")
    {
        request(0).answer(500, Json::object());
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
