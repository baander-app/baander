#include "baander/client/playback/video_title.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json media(const char *kind)
{
    return Json::object({{"publicId", "video-1"}, {"viewing", Json::object({{"titleKind", kind}, {"titleId", "title-1"}})}});
}

const Json kAnswer = *Json::parse(R"({"data":{
    "title":"Arrival","name":"Pilot","posterUrl":"/poster","stillUrl":"/still",
    "videos":[{"publicId":"video-0","duration":1},{"publicId":"video-1","duration":6960.5}]
}})");

} // namespace

TEST_CASE("a video is named after its film or episode")
{
    CHECK(videoTitlePath(media("movie")) == "/api/movies/title-1");
    CHECK(videoTitleFrom(media("movie"), kAnswer) == VideoTitle{.name = "Arrival", .duration = 6960.5, .artworkUrl = "/poster"});
    CHECK(videoTitlePath(media("episode")) == "/api/tv/episodes/title-1");
    CHECK(videoTitleFrom(media("episode"), kAnswer) == VideoTitle{.name = "Pilot", .duration = 6960.5, .artworkUrl = "/still"});
}

TEST_CASE("a video without a title of its own has none to read")
{
    CHECK(videoTitlePath(media("extra")).empty());
    CHECK(videoTitlePath(Json()).empty());
    CHECK(videoTitleFrom(media("movie"), Json()) == VideoTitle());
}
