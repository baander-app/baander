#include "baander/client/library/listening.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

/** Ten hours in three chapters, with this listening state. */
Json described(const char *listening = R"({"position": null, "finishedAt": null})", const char *chapters = R"([{"title": "Arrival", "startMs": 0},
    {"title": null, "startMs": 5400000}, {"title": "Fog", "startMs": 18000000}])")
{
    Json item = Json::object({{"durationMs", 36'000'000}, {"listening", *Json::parse(listening)}, {"chapters", *Json::parse(chapters)}});
    describeListening(item);
    return item;
}

constexpr const char *kStarted = R"({"position": {"timeMs": 17820000}, "finishedAt": null})";
constexpr const char *kFinished = R"({"position": null, "finishedAt": "2026-12-29T10:00:00Z"})";

} // namespace

TEST_CASE("a length is told in hours and minutes")
{
    CHECK(hoursText(34'920'000) == "9 h 42 min");
    CHECK(hoursText(32'400'000) == "9 h");
    CHECK(hoursText(2'520'000) == "42 min");
    CHECK(hoursText(3'599'000) == "1 h");
    CHECK(hoursText(1'000) == "1 min");
    CHECK(hoursText(0) == "1 min");
}

TEST_CASE("an item says what of it is left, and what a press of its button does")
{
    const Json fresh = described();
    CHECK(fresh["lengthText"] == Json("10 h"));
    CHECK(fresh["leftText"] == Json(""));
    CHECK(fresh["progressText"] == Json("10 h"));
    CHECK(fresh["progress"] == Json(0.0));
    CHECK(fresh["playText"] == Json("Play"));
    CHECK(fresh["chapterIndex"].isNull());

    const Json started = described(kStarted);
    CHECK(started["isStarted"] == Json(true));
    CHECK(started["leftText"] == Json("5 h 3 min left"));
    CHECK(started["progressText"] == Json("5 h 3 min left"));
    CHECK(started["progress"] == Json(0.495));
    CHECK(started["playText"] == Json("Continue"));
    CHECK(started["chapterIndex"] == Json(1));

    const Json finished = described(kFinished);
    CHECK(finished["isFinished"] == Json(true));
    CHECK(finished["progressText"] == Json("Finished"));
    CHECK(finished["progress"] == Json(0.0));
    CHECK(finished["playText"] == Json("Play"));
}

TEST_CASE("an item offers the marks that change something")
{
    CHECK(described()["marks"] == *Json::parse(R"([{"label": "Mark as finished", "finished": true}])"));
    CHECK(described(kStarted)["marks"] == *Json::parse(R"([{"label": "Mark as finished", "finished": true}, {"label": "Mark as not started", "finished": false}])"));
    CHECK(described(kFinished)["marks"] == *Json::parse(R"([{"label": "Mark as not finished", "finished": false}])"));
}

TEST_CASE("chapters have a number, a name and the time they begin at")
{
    const Json item = described();
    CHECK(item["chapters"].at(0)["name"] == Json("Arrival"));
    CHECK(item["chapters"].at(0)["startText"] == Json("0:00"));
    CHECK(item["chapters"].at(1)["number"] == Json(2));
    CHECK(item["chapters"].at(1)["name"] == Json("Chapter 2"));
    CHECK(item["chapters"].at(1)["start"] == Json(5400));
    CHECK(item["chapters"].at(1)["startText"] == Json("1:30:00"));

    // The first chapter need not begin with the file, and an item may have none.
    const char *begun = R"({"position": {"timeMs": 10}, "finishedAt": null})";
    CHECK(described(begun, R"([{"title": "One", "startMs": 9000}])")["chapterIndex"] == Json(0));
    CHECK(described(begun, "[]")["chapterIndex"].isNull());
}
