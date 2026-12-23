#include "baander/client/app/search_names.h"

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
