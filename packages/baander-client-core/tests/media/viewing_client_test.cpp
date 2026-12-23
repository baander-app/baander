#include "baander/client/media/viewing_client.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture : test::ApiFixture
{
    ViewingClient viewing{clock.loop, api};
};

Json data(const char *json)
{
    return Json::object({{"data", *Json::parse(json)}});
}

template<class Value>
struct Collected
{
    auto callback()
    {
        return [this](std::expected<Value, Failure> answer) { answers.push_back(std::move(answer)); };
    }
    std::vector<std::expected<Value, Failure>> answers;
};

} // namespace

TEST_CASE("the viewing rows are read for the member")
{
    Fixture f;
    Collected<std::vector<ViewingItem>> rows;
    f.viewing.fetchContinueWatching("movie", rows.callback());
    f.viewing.fetchContinueWatching("", rows.callback());
    f.viewing.fetchUpNext(rows.callback());
    CHECK(f.target(0) == "/api/user/continue-watching?limit=20&kind=movie");
    CHECK(f.target(1) == "/api/user/continue-watching?limit=20");
    CHECK(f.target(2) == "/api/user/up-next?limit=20");
    CHECK(f.http.at(0).header("Authorization") == "DPoP access");

    f.http.at(0).answer(200, data(R"({"items": [{"titleKind": "movie", "titleId": "arrival", "videoId": "video"}, {"titleKind": "song"}]})"));
    REQUIRE(rows.answers.size() == 1);
    REQUIRE(rows.answers[0]);
    REQUIRE(rows.answers[0]->size() == 1);
    CHECK(rows.answers[0]->front().titleId == "arrival");
}

TEST_CASE("a refusal gives the server's words and a broken answer its own")
{
    Fixture f;
    Collected<std::vector<Movie>> movies;
    f.viewing.fetchMovies(movies.callback());
    CHECK(f.target(0) == "/api/movies/?limit=100&sort=title_asc");
    f.http.at(0).answer(500, *Json::parse(R"({"error": "internal_error", "error_description": "Boom"})"));
    f.viewing.fetchMovies(movies.callback());
    f.http.at(1).answer(200, Json::array());
    f.viewing.fetchMovies(movies.callback());
    f.http.at(2).fail(HttpError::Unreachable, "Connection refused");
    REQUIRE(movies.answers.size() == 3);
    CHECK(movies.answers[0].error().message == "Boom");
    CHECK(movies.answers[0].error().status == 500);
    CHECK(movies.answers[1].error().code == "answer_invalid");
    CHECK(movies.answers[1].error().status == 200);
    CHECK(movies.answers[2].error().message == "The server cannot be reached: Connection refused");
}

TEST_CASE("a movie's detail waits for the movie and its credits")
{
    Fixture f;
    Collected<MovieDetail> detail;
    f.viewing.fetchMovieDetail("a/b", detail.callback());
    REQUIRE(f.http.count() == 2);
    CHECK(f.target(0) == "/api/movies/a%2Fb");
    CHECK(f.target(1) == "/api/movies/a%2Fb/credits?limit=100");
    f.http.at(1).answer(200, data(R"([{"name": "Amy Adams"}])"));
    CHECK(detail.answers.empty());
    f.http.at(0).answer(200, data(R"({"publicId": "a/b", "title": "Arrival"})"));
    REQUIRE(detail.answers.size() == 1);
    REQUIRE(detail.answers[0]);
    CHECK(detail.answers[0]->movie.title == "Arrival");
    CHECK(detail.answers[0]->credits.front().name == "Amy Adams");
}

TEST_CASE("the first part of a detail that fails is its only answer")
{
    Fixture f;
    Collected<MovieDetail> detail;
    f.viewing.fetchMovieDetail("arrival", detail.callback());
    f.http.at(0).answer(404, test::refusal("There is no such movie."));
    f.http.at(1).answer(500, test::refusal("Later."));
    REQUIRE(detail.answers.size() == 1);
    CHECK(detail.answers[0].error().message == "There is no such movie.");
}

TEST_CASE("a series is read with its episodes and opens on the next one's season")
{
    Fixture f;
    Collected<std::vector<Series>> list;
    f.viewing.fetchSeries(list.callback());
    CHECK(f.target(0) == "/api/tv/series?limit=100");
    f.http.at(0).answer(200, data(R"([{"publicId": "severance", "name": "Severance"}])"));
    REQUIRE(list.answers.size() == 1);
    CHECK(list.answers[0]->front().name == "Severance");

    ViewingItem next;
    next.titleKind = "episode";
    next.seasonNumber = 2;
    Collected<SeriesDetail> detail;
    f.viewing.fetchSeriesDetail("severance", next, detail.callback());
    REQUIRE(f.http.count() == 4);
    CHECK(f.target(1) == "/api/tv/series/severance");
    CHECK(f.target(2) == "/api/tv/series/severance/episodes?limit=100");
    CHECK(f.target(3) == "/api/tv/series/severance/credits?limit=100");
    f.http.at(1).answer(200, data(R"({"publicId": "severance", "seasons": [{"publicId": "s1", "number": 1}, {"publicId": "s2", "number": 2}]})"));
    f.http.at(2).answer(200, data(R"([{"publicId": "ep-5", "name": "Troy"}])"));
    f.http.at(3).answer(200, data("[]"));
    REQUIRE(detail.answers.size() == 1);
    REQUIRE(detail.answers[0]);
    CHECK(detail.answers[0]->openingSeason == "s2");
    CHECK(detail.answers[0]->episodes.front().name == "Troy");
}

TEST_CASE("a list of more than one part is read to its end")
{
    Fixture f;
    Collected<std::vector<Movie>> movies;
    const auto part = [](const char *id, int last) {
        return Json::object({{"data", Json::array({Json::object({{"publicId", id}})})}, {"meta", Json::object({{"last_page", last}})}});
    };
    f.viewing.fetchMovies(movies.callback());
    f.http.at(0).answer(200, part("a", 3));
    CHECK(movies.answers.empty());
    CHECK(f.target(1) == "/api/movies/?limit=100&sort=title_asc&page=2");
    SUBCASE("which gives all of it")
    {
        // The list has become shorter in the meantime.
        f.http.at(1).answer(200, part("b", 2));
        REQUIRE(movies.answers.size() == 1);
        REQUIRE(movies.answers[0]->size() == 2);
        CHECK(movies.answers[0]->back().publicId == "b");
    }
    SUBCASE("or the failure of a part")
    {
        f.http.at(1).answer(500, test::refusal("Later."));
        REQUIRE(movies.answers.size() == 1);
        CHECK(movies.answers[0].error().message == "Later.");
    }

    Collected<std::vector<Series>> series;
    f.viewing.fetchSeries(series.callback());
    f.http.at(2).answer(200, part("s", 2));
    CHECK(f.target(3) == "/api/tv/series?limit=100&page=2");
    Collected<SeriesDetail> detail;
    f.viewing.fetchSeriesDetail("s", std::nullopt, detail.callback());
    f.http.at(5).answer(200, part("ep", 2));
    CHECK(f.target(7) == "/api/tv/series/s/episodes?limit=100&page=2");
}
