#include "baander/client/media/episode_flow.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("only an intro with a length is a segment to skip")
{
    const auto segments = readIntroSegments(*Json::parse(R"({"data": {"segments": [
        {"episodePublicId": "ep-1", "type": "intro", "start": 10, "end": 40},
        {"episodePublicId": "ep-1", "type": "other", "start": 50, "end": 60},
        {"episodePublicId": "ep-1", "type": "intro", "start": 60, "end": 60},
        {"episodePublicId": "ep-1", "type": "intro", "end": 60}
    ]}})"));
    REQUIRE(segments.size() == 1);
    CHECK(segments[0] == IntroSegment{.episodePublicId = "ep-1", .start = 10, .end = 40});
}

TEST_CASE("a successor names what follows the episode and what follows the video")
{
    const auto successor = readEpisodeSuccessor(*Json::parse(R"({"data": {
        "sourceEpisodeId": "ep-1", "sourceVideoId": "video-1", "creditsStartSeconds": null, "successorStartSeconds": 1200,
        "successor": {"titleKind": "episode", "titleId": "ep-2", "videoId": "video-1", "title": "Episode 2"},
        "fileEndSuccessor": null
    }})"));
    REQUIRE(successor);
    CHECK(successor->sourceEpisodeId == "ep-1");
    CHECK(successor->sourceVideoId == "video-1");
    CHECK_FALSE(successor->creditsStartSeconds);
    CHECK(successor->successorStartSeconds == 1200);
    REQUIRE(successor->successor);
    CHECK(successor->successor->titleId == "ep-2");
    CHECK_FALSE(successor->fileEndSuccessor);
    CHECK_FALSE(readEpisodeSuccessor(Json::object({{"data", nullptr}})));
}

TEST_CASE("a member's switch is on, off or not set")
{
    const Json settings = *Json::parse(R"({"data": [
        {"key": "video.auto_skip_intro", "value": true}, {"key": "video.autoplay_next_episode", "value": false}, {"key": "video.zoom", "value": "fit"}
    ]})");
    CHECK(readUserSwitch(settings, "video.auto_skip_intro") == true);
    CHECK(readUserSwitch(settings, "video.autoplay_next_episode") == false);
    CHECK_FALSE(readUserSwitch(settings, "video.zoom"));
    CHECK_FALSE(readUserSwitch(settings, "video.unknown"));
}
