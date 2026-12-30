#include "baander/client/app/shown_title.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

namespace {

struct Fixture : test::ApiFixture
{
    Fixture()
    {
        scope.connect(title.changed, [this] { ++told; });
    }

    void answer(const char *json)
    {
        REQUIRE(http.last().isOpen());
        http.last().answer(200, Json::object({{"data", *Json::parse(json)}}));
        clock.settle();
    }

    /** What the last request that is open asks for. */
    std::string asking()
    {
        clock.settle();
        for (std::size_t index = http.count(); index-- > 0;) {
            if (http.at(index).isOpen()) return target(index);
        }
        return {};
    }

    void openThird()
    {
        title.show(&api, "episode", "e3");
        CHECK(asking() == "/api/tv/episodes/e3");
        answer(R"({"publicId": "e3", "name": "A Light on Skerry Nine", "seriesPublicId": "watch", "seriesName": "Harbour Watch",
                   "seasonPublicId": "one", "seasonNumber": 1, "episodeNumber": 3})");
    }

    int told = 0;
    ShownTitle title{clock.loop};
    Scope scope;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "an episode has its series, its place and the episodes beside it, from where they were left")
{
    openThird();
    CHECK(title.name() == "A Light on Skerry Nine");
    CHECK(title.line() == "Harbour Watch · Season 1 · Episode 3");
    CHECK_FALSE(title.previous());
    CHECK_FALSE(title.next());
    CHECK(title.isReading());
    CHECK(asking() == "/api/tv/series/watch/episodes?limit=100&page=1&season=one");

    const int before = told;
    answer(R"([{"publicId": "e2", "name": "Low Water", "defaultVideoPublicId": "v2", "videos": [{"publicId": "v2", "positionSeconds": 90}]},
               {"publicId": "e3", "name": "A Light on Skerry Nine", "videos": [{"publicId": "v3"}]},
               {"publicId": "e4", "name": "", "episodeNumber": 4, "videos": [{"publicId": "v4"}]}])");
    CHECK(told == before + 1);
    CHECK_FALSE(title.isReading());
    REQUIRE(title.previous());
    CHECK(title.previous()->videoId == "v2");
    CHECK(title.previous()->titleKind == "episode");
    CHECK(title.previous()->titleId == "e2");
    CHECK(title.previous()->title == "Low Water");
    CHECK(title.previous()->startPosition == 90);
    REQUIRE(title.next());
    CHECK(title.next()->videoId == "v4");
    CHECK(title.next()->title == "Episode 4");
}

TEST_CASE_FIXTURE(Fixture, "a movie has its year and length, and nothing beside it")
{
    title.show(&api, "movie", "m1");
    CHECK(asking() == "/api/movies/m1");
    answer(R"({"publicId": "m1", "title": "The Long Tide", "year": 2019, "runtime": 95})");
    CHECK(title.name() == "The Long Tide");
    CHECK(title.line() == "2019 · 1h 35m");
    CHECK_FALSE(title.next());
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "a title is read once, and another one takes the place of what was shown before")
{
    openThird();
    const std::size_t asked = http.count();
    title.show(&api, "episode", "e3");
    CHECK(http.count() == asked);
    CHECK(title.name() == "A Light on Skerry Nine");

    title.show(&api, "episode", "e4");
    CHECK(title.name().empty());
    CHECK(title.line().empty());
    // The episodes beside the one before no longer interest anybody.
    CHECK(asking() == "/api/tv/episodes/e4");
    CHECK_FALSE(http.at(asked - 1).isOpen());
}

TEST_CASE_FIXTURE(Fixture, "an extra, a title without a client and one that cannot be read have nothing to show")
{
    title.show(&api, "extra", "x");
    CHECK(http.count() == 0);
    title.show(nullptr, "movie", "m1");
    CHECK(http.count() == 0);
    title.show(&api, "movie", "m1");
    http.last().answer(404, test::refusal("Not found."));
    clock.settle();
    CHECK(title.name().empty());
    CHECK(title.line().empty());
    CHECK_FALSE(title.isReading());
}
