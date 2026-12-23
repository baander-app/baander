#include "baander/client/app/lyrics_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"lyrics"};
        addLyricsNames(names, clock.loop, api, live);
        goLive();
        clock.settle();
    }

    void call(std::string_view name, const char *parameters)
    {
        outcomes.clear();
        connection = names.call(name, {.parameters = json(parameters)}, [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); });
    }
    std::string asked() { return http.last().request.method + ' ' + http.last().target().substr(std::string_view("https://music.baander.app").size()); }

    Registry names;
    std::vector<NamedOutcome> outcomes;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "lyrics that were found are shown")
{
    const auto commands = std::make_shared<Signal<WatchCommand>>();
    const Json song = json(R"({"publicId": "s"})");
    Json shown;
    const Connection watch = names.watch("lyrics.song", {.parameters = song, .commands = commands},
                                         [&shown](NamedOutcome outcome) { shown = outcome->value; });
    CHECK(asked() == "GET /api/songs/s/lyrics");
    http.last().answer(404);
    CHECK(shown["failure"]["status"] == Json(404));

    call("lyrics.apply", R"({"resultId": 42, "songPublicId": "s"})");
    CHECK(asked() == "POST /api/lyrics/search/42/apply");
    http.last().answer(200, json(R"({"data": {"plainLyrics": "a"}})"));
    CHECK(outcomes.at(0)->value["message"] == Json("Lyrics applied"));
    CHECK(asked() == "GET /api/songs/s/lyrics");
    http.last().answer(200, json(R"({"data": {"syncedLyrics": "[00:01]a"}})"));
    CHECK(shown["value"]["lines"].size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a search that nobody waits for ends, and one for a song goes on")
{
    call("lyrics.search", R"({"q": "abba"})");
    connection = {};
    CHECK(http.last().cancelled);
    call("lyrics.fetch", R"({"publicId": "s"})");
    connection = {};
    CHECK(http.last().isOpen());
}
