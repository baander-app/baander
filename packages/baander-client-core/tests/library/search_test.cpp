#include "baander/client/library/search.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"catalog"};
        goLive();
        clock.settle();
        first = http.count();
    }

    void look(const char *words, Json limits = Json::object())
    {
        limits.set("q", words);
        search.emplace(clock.loop, api, live, musicSearch(limits));
    }
    /** The paths and queries of the requests since the last call. */
    std::string asked()
    {
        std::string all;
        for (; first < http.count(); ++first) all += http.at(first).target().substr(std::string_view("https://music.baander.app/api/").size()) + ' ';
        return all;
    }
    test::FakeHttp::Exchange &open(const char *kind)
    {
        for (std::size_t i = http.count(); i-- > 0;) {
            if (http.at(i).isOpen() && http.at(i).target().contains(kind)) return http.at(i);
        }
        FAIL("nothing is open");
        return http.last();
    }
    void answer(const char *kind, const char *title)
    {
        open(kind).answer(200, Json::object({{"data", Json::array({Json::object({{"publicId", title}, {"title", title}, {"name", title}, {"length", 65}})})}}));
    }
    std::string found(const char *kind) const
    {
        const Json value = search->state().value;
        std::string titles;
        for (const Json &row : value[kind].items()) titles += row["title"].string();
        return titles;
    }

    std::optional<SearchedLists> search;
    std::size_t first = 0;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a search is there when all three answers are")
{
    look(" abba ", json(R"({"albums": 8, "artists": 5})"));
    CHECK(asked() == "artists/?limit=5&q=abba albums/?limit=8&q=abba songs/?limit=20&q=abba ");
    CHECK(search->state().loading);
    answer("albums", "Arrival");
    answer("artists", "ABBA");
    CHECK(search->state().loading);
    answer("songs", "SOS");
    CHECK_FALSE(search->state().loading);
    CHECK(found("albums") == "Arrival");
    CHECK(found("artists") == "ABBA");
    CHECK(search->state().value["songs"].at(0)["lengthText"] == Json("1:05"));
    CHECK(search->state().total == 3);
}

TEST_CASE_FIXTURE(Fixture, "the answer to an earlier word is dropped")
{
    look("old");
    auto &late = open("albums");
    look("newer");
    CHECK(late.cancelled);
    answer("albums", "New");
    answer("artists", "New");
    answer("songs", "New");
    late.answer(200, json(R"({"data": [{"title": "Old"}]})"));
    CHECK(found("albums") == "New");
}

TEST_CASE_FIXTURE(Fixture, "one part that fails leaves the others")
{
    look("abba");
    answer("albums", "Arrival");
    open("artists").answer(503, json(R"({"error": {"message": "Search is being rebuilt."}})"));
    open("songs").answer(500);
    CHECK_FALSE(search->state().loading);
    CHECK(search->state().failure->message == "Search is being rebuilt.");
    CHECK(found("albums") == "Arrival");

    search->tell(WatchCommand::Retry);
    answer("albums", "Arrival");
    answer("artists", "ABBA");
    open("songs").answer(500);
    CHECK(search->state().failure->message == "Could not search music. Try again.");
}

TEST_CASE_FIXTURE(Fixture, "no words find nothing")
{
    look("abba");
    CHECK_FALSE(asked().empty());
    look("  ");
    CHECK(asked().empty());
    CHECK_FALSE(search->state().loading);
    CHECK_FALSE(search->state().failure);
    CHECK(search->state().total == 0);
}

TEST_CASE_FIXTURE(Fixture, "a change of the library searches again")
{
    look("abba");
    for (const char *kind : {"albums", "artists", "songs"}) answer(kind, "Old");
    CHECK_FALSE(asked().empty());
    change("catalog");
    pass(1s);
    CHECK_FALSE(search->state().loading);
    for (const char *kind : {"albums", "artists", "songs"}) answer(kind, "New");
    CHECK(found("albums") == "New");
}
