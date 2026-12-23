#include "baander/client/library/title_pages.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

#include <set>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

Json data(const char *json)
{
    return Json::object({{"data", *Json::parse(json)}});
}

struct Fixture : test::ApiFixture
{
    Fixture()
    {
        titles.setApiClient(&api);
        scope.connect(titles.changed, [this](TitlePages::Part part) { told.push_back(part); });
    }

    /** Answers the oldest request for this path that waits. */
    void answer(const std::string &path, const char *json)
    {
        http.at(waiting(path)).answer(200, data(json));
    }

    void refuse(const std::string &path, int status, const char *message)
    {
        http.at(waiting(path)).answer(status, test::refusal(message));
    }

    void lose(const std::string &path, HttpError error) { http.at(waiting(path)).fail(error); }

    std::size_t waiting(const std::string &path)
    {
        for (std::size_t index = 0; index < http.count(); ++index) {
            if (taken.contains(index) || !target(index).starts_with(path)) continue;
            taken.insert(index);
            return index;
        }
        FAIL("Nothing asks for ", path);
        return 0;
    }

    void openSeason()
    {
        titles.openSeries("severance");
        answer("/api/tv/series/severance/episodes",
               R"([{"publicId": "e1", "name": "Good News", "seasonPublicId": "one", "seasonNumber": 1, "episodeNumber": 1, "defaultVideoPublicId": "v1"},
                   {"publicId": "e2", "name": "Half Loop", "seasonPublicId": "one", "seasonNumber": 1, "episodeNumber": 2, "defaultVideoPublicId": "v2",
                    "videos": [{"publicId": "v2"}, {"publicId": "v2disc", "source": {"kind": "disc", "menu": true}}]}])");
        answer("/api/tv/series/severance/credits", R"([{"publicId": "c", "name": "Adam Scott", "role": {"role": "Actor", "characterName": "Mark"}}])");
        answer("/api/tv/series/severance", R"({"publicId": "severance", "name": "Severance", "seasons": [{"publicId": "one", "number": 1, "ownedCount": 2}]})");
    }

    std::set<std::size_t> taken;
    std::vector<TitlePages::Part> told;
    TitlePages titles{clock.loop};
    Scope scope;
};

using Part = TitlePages::Part;

} // namespace

TEST_CASE("a home page loads until both of its rows are there")
{
    Fixture f;
    f.titles.loadMoviesHome();
    CHECK(f.titles.moviesHome().load.loading);
    f.answer("/api/user/up-next", R"({"items": [{"titleKind": "episode", "titleId": "e1", "videoId": "v1", "title": "Good News"}]})");
    CHECK(f.titles.moviesHome().load.loading);
    CHECK(f.titles.upNext().at(0)["title"].string() == "Good News");
    f.answer("/api/user/continue-watching?limit=20&kind=movie", R"({"items": [{"titleKind": "movie", "titleId": "arrival", "videoId": "v", "title": "Arrival"}]})");
    CHECK(f.titles.moviesHome().load == LoadState{});
    CHECK(f.titles.moviesHome().items.at(0)["title"].string() == "Arrival");
    CHECK(f.titles.seriesHome().items.empty());
    CHECK(f.told == std::vector{Part::MoviesHome, Part::MoviesHome, Part::MoviesHome});
}

TEST_CASE("another member sees nothing of the member before, and the open title as they may see it")
{
    Fixture f;
    f.titles.loadMovies();
    f.answer("/api/movies/", R"([{"publicId": "arrival", "title": "Arrival"}])");
    f.openSeason();
    f.titles.changeMember(&f.api);
    CHECK(f.titles.movies().items.empty());
    CHECK(f.titles.movies().load.loading);
    CHECK(f.titles.moviesHome().load.loading);
    CHECK(f.titles.seriesHome().load.loading);
    CHECK(f.titles.series().load.loading);
    CHECK(f.titles.openSeries().id == "severance");
    CHECK(f.titles.openSeries().series.isNull());
    f.refuse("/api/tv/series/severance", 404, "There is no such series.");
    CHECK(f.titles.openSeries().load.error == "There is no such series.");
    CHECK(f.titles.openMovie().id.empty());

    const std::size_t asked = f.http.count();
    f.titles.changeMember(nullptr);
    CHECK_FALSE(f.titles.movies().load.loading);
    CHECK(f.titles.openSeries().id.empty());
    CHECK(f.http.count() == asked);
}

TEST_CASE("a new client is asked what the one before had not answered")
{
    Fixture f;
    f.titles.loadMovies();
    f.answer("/api/movies/", R"([{"publicId": "arrival", "title": "Arrival"}])");
    f.titles.loadSeries();
    f.titles.openMovie("arrival");
    const std::size_t asked = f.http.count();
    f.titles.setApiClient(&f.api);
    CHECK(f.titles.movies().items.items().size() == 1);
    CHECK(f.http.count() == asked + 3);
    CHECK(f.titles.openMovie().id == "arrival");
    f.answer("/api/tv/series", R"([{"publicId": "silo", "name": "Silo"}])");
    CHECK(f.titles.series().load.loading);
    f.answer("/api/tv/series", R"([{"publicId": "severance", "name": "Severance"}])");
    CHECK_FALSE(f.titles.series().load.loading);
    CHECK(f.titles.series().items.items().front()["publicId"].string() == "severance");

    f.titles.setApiClient(nullptr);
    CHECK_FALSE(f.titles.openMovie().load.loading);
    CHECK_FALSE(f.titles.openMovie().load.error.empty());
}

TEST_CASE("the first failure of a home page is the one it shows")
{
    Fixture f;
    f.titles.loadSeriesHome();
    f.refuse("/api/user/continue-watching?limit=20&kind=episode", 403, "Children do not see this.");
    CHECK(f.titles.seriesHome().load == LoadState{.loading = true, .unreachable = false, .error = "Children do not see this."});
    f.lose("/api/user/up-next", HttpError::Unreachable);
    CHECK(f.titles.seriesHome().load == LoadState{.loading = false, .unreachable = true, .error = "Children do not see this."});
}

TEST_CASE("the failure's code says whether the server is away, and not its words")
{
    Fixture f;
    f.titles.loadMovies();
    f.refuse("/api/movies/", 403, "The host of this network cannot be reached by guests.");
    CHECK(f.titles.movies().load == LoadState{.loading = false, .unreachable = false, .error = "The host of this network cannot be reached by guests."});
    f.titles.loadMovies();
    CHECK(f.titles.movies().load == LoadState{.loading = true, .unreachable = false, .error = {}});
    f.lose("/api/movies/", HttpError::TimedOut);
    CHECK(f.titles.movies().load.unreachable);
    f.titles.loadSeries();
    f.lose("/api/tv/series", HttpError::Interrupted);
    CHECK(f.titles.series().load.unreachable);
}

TEST_CASE("a grid keeps its rows while it is read again and when that fails")
{
    Fixture f;
    f.titles.loadMovies();
    f.answer("/api/movies/", R"([{"publicId": "arrival", "title": "Arrival", "year": 2016, "runtime": 116}])");
    REQUIRE(f.titles.movies().items.size() == 1);
    CHECK(f.titles.movies().items.at(0)["runtimeText"].string() == "1h 56m");
    f.titles.loadMovies();
    CHECK(f.titles.movies().items.size() == 1);
    f.lose("/api/movies/", HttpError::Unreachable);
    CHECK(f.titles.movies().items.size() == 1);
}

TEST_CASE("an answer to an earlier question changes nothing")
{
    Fixture f;
    f.titles.openMovie("arrival");
    f.titles.openMovie("dune");
    f.answer("/api/movies/arrival/credits", "[]");
    f.answer("/api/movies/arrival", R"({"publicId": "arrival", "title": "Arrival"})");
    CHECK(f.titles.openMovie().movie.isNull());
    f.answer("/api/movies/dune/credits", "[]");
    f.answer("/api/movies/dune", R"({"publicId": "dune", "title": "Dune"})");
    CHECK(f.titles.openMovie().movie["title"].string() == "Dune");

    f.titles.loadSeries();
    f.titles.openMovie("arrival");
    f.told.clear();
    f.titles.clear();
    CHECK(f.told == std::vector{Part::Everything});
    f.answer("/api/tv/series", R"([{"publicId": "severance", "name": "Severance"}])");
    f.lose("/api/movies/arrival", HttpError::Unreachable);
    CHECK(f.titles.series().items.empty());
    CHECK(f.titles.openMovie().load == LoadState{});
    CHECK(f.told.size() == 1);
}

TEST_CASE("a video of the open movie plays as that movie")
{
    Fixture f;
    CHECK_FALSE(f.titles.movieVideo("v", 0));
    f.titles.openMovie("arrival");
    // The page may start it before its answer is there.
    CHECK(f.titles.movieVideo("v", 0)->title == "arrival");
    f.answer("/api/movies/arrival/credits", R"([{"publicId": "c", "name": "Amy Adams"}, {"publicId": "nobody"}])");
    f.answer("/api/movies/arrival", R"({"publicId": "arrival", "title": "Arrival", "videos": [{"publicId": "v", "source": {"kind": "disc", "menu": true}}, {"publicId": "file"}]})");
    CHECK(f.titles.openMovie().load == LoadState{});
    CHECK(f.titles.openMovie().credits.size() == 1);
    const VideoRequest video = f.titles.movieVideo("v", 12).value();
    CHECK(video.videoId == "v");
    CHECK(video.titleKind == "movie");
    CHECK(video.titleId == "arrival");
    CHECK(video.title == "Arrival");
    CHECK(video.startPosition == 12);
    CHECK(f.titles.hasDiscMenu("v"));
    CHECK_FALSE(f.titles.hasDiscMenu("file"));
    CHECK_FALSE(f.titles.hasDiscMenu(""));
}

TEST_CASE("a video of the open series plays as its episode")
{
    Fixture f;
    f.openSeason();
    CHECK(f.titles.openSeries().series["name"].string() == "Severance");
    CHECK(f.titles.openSeries().series["opensAt"].string() == "one");
    CHECK(f.titles.openSeries().credits.size() == 1);
    CHECK(f.titles.episodeVideo("v1", 0).title == "Good News");
    const VideoRequest second = f.titles.episodeVideo("v2disc", 3);
    CHECK(second.titleKind == "episode");
    CHECK(second.titleId == "e2");
    CHECK(second.title == "Half Loop");
    CHECK(f.titles.hasDiscMenu("v2disc"));
    // A video that no episode lists plays under the name of the series.
    const VideoRequest other = f.titles.episodeVideo("other", 0);
    CHECK(other.titleId == "other");
    CHECK(other.title == "Severance");
}

TEST_CASE("without a client nothing is asked for")
{
    Fixture f;
    f.titles.loadMovies();
    f.answer("/api/movies/", R"([{"publicId": "arrival", "title": "Arrival"}])");
    f.titles.setApiClient(nullptr);
    const std::size_t asked = f.http.count();
    f.titles.loadMovies();
    f.titles.loadMoviesHome();
    f.titles.openMovie("arrival");
    f.titles.openSeries("severance");
    CHECK(f.http.count() == asked);
    CHECK(f.titles.movies().items.empty());
    CHECK(f.titles.openMovie().load.error == kNoClient);
    CHECK_FALSE(f.titles.openSeries().load.loading);
}
