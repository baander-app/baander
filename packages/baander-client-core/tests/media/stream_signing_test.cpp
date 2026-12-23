#include "baander/client/media/stream_signing.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

#include <cmath>

using namespace baander::client;

namespace {

struct Fixture : test::ApiFixture
{
    void sign(const StreamSignRequest &request = {.videoId = "video-1", .requestId = "request-1"})
    {
        answer.reset();
        signStream(clock.loop, api, request, [this](const auto &stream) { answer = stream; });
    }

    Json posted(const StreamSignRequest &request)
    {
        sign(request);
        return http.last().json();
    }

    std::optional<std::expected<SignedStream, SignRefusal>> answer;
};

} // namespace

TEST_CASE("a stream is opened at a position")
{
    Fixture f;
    StreamSignRequest request{.videoId = "video-1", .requestId = "request-1"};
    request.position = 61.5;
    CHECK(f.posted(request) == *Json::parse(R"({"path": "/api/transcode/video-1/master.m3u8", "requestId": "request-1",
        "position": 61.5, "status": "running"})"));
    CHECK(f.target(0) == "/api/stream/sign");

    request.transport = "dash";
    request.position = std::nan("");
    request.paused = true;
    request.audioStreamIndex = 2;
    request.audioOffsetMs = 100;
    request.selectedSubtitleKey = "s-1";
    request.selectedSubtitleRevision = "rev-1";
    request.subtitleOffsetMs = -300;
    request.qualityTier = "720p";
    request.party = "party-1";
    CHECK(f.posted(request) == *Json::parse(R"({"path": "/api/transcode/video-1/manifest.mpd", "requestId": "request-1",
        "position": 0, "status": "paused", "audioStreamIndex": 2, "audioOffsetMs": 100, "selectedSubtitleKey": "s-1",
        "selectedSubtitleRevision": "rev-1", "subtitleOffsetMs": -300, "qualityTier": "720p", "party": "party-1"})"));
}

TEST_CASE("a refresh names the jobs and no position")
{
    Fixture f;
    StreamSignRequest request{.videoId = "video-1", .requestId = "request-1"};
    request.position = 61.5;
    request.refresh = true;
    request.jobIds = {"job-1", "job-2"};
    request.attachedSet = "set-1";
    CHECK(f.posted(request) == *Json::parse(R"({"path": "/api/transcode/video-1/master.m3u8", "requestId": "request-1",
        "refresh": true, "jobIds": ["job-1", "job-2"], "attachedSet": "set-1"})"));
}

TEST_CASE("a signed stream tells where it starts and until when it plays")
{
    Fixture f;
    f.sign();
    f.http.last().answer(200, *Json::parse(R"({"url": "https://tv.baander.app/api/transcode/video-1/master.m3u8?exp=100", "exp": 200, "sessionId": "session-1",
        "jobIds": ["job-1", null], "duration": 6960.5, "startTime": 0, "ready": true, "status": "running", "renditionSet": "set-1"})"));
    REQUIRE(f.answer);
    REQUIRE(*f.answer);
    const SignedStream &stream = **f.answer;
    CHECK(stream.url == "https://tv.baander.app/api/transcode/video-1/master.m3u8?exp=100");
    CHECK(stream.sessionId == "session-1");
    CHECK(stream.jobIds == std::vector<std::string>{"job-1"});
    CHECK(stream.duration == 6960.5);
    CHECK(stream.startTime == 0);
    CHECK(stream.ready);
    CHECK(stream.status == "running");
    CHECK(stream.renditionSet == "set-1");
    CHECK(stream.expiresAt == WallTime(seconds(201)));

    f.sign();
    f.http.last().answer(200, *Json::parse(R"({"url": "https://tv.baander.app/api/transcode/video-1/master.m3u8?exp=100", "ready": false, "preparationStage": "probing"})"));
    CHECK((*f.answer)->expiresAt == WallTime(seconds(101)));
    CHECK_FALSE((*f.answer)->startTime);
    CHECK((*f.answer)->preparationStage == "probing");
}

TEST_CASE("a refusal can name what the server still does")
{
    Fixture f;
    f.sign();
    f.http.last().answer(503, test::refusal("The disc is still being read.", Json::object({{"preparationStage", "reading_disc"}, {"reason", "not_ready"}})));
    REQUIRE(f.answer);
    REQUIRE_FALSE(*f.answer);
    CHECK(f.answer->error().failure.status == 503);
    CHECK(f.answer->error().failure.message == "The disc is still being read.");
    CHECK(f.answer->error().failure.reason == "not_ready");
    CHECK(f.answer->error().preparationStage == "reading_disc");
}

TEST_CASE("ended sessions give the reason next to the error")
{
    Fixture f;
    f.sign();
    f.http.last().answer(410, *Json::parse(R"({"error": "The playback sessions have ended.", "reason": "expired"})"));
    REQUIRE(f.answer);
    CHECK(f.answer->error().failure.status == 410);
    CHECK(f.answer->error().failure.message == "The playback sessions have ended.");
    CHECK(f.answer->error().failure.reason == "expired");
}

TEST_CASE("a signing answer that is no object or leads off the web cannot be used")
{
    Fixture f;
    for (const Json &answer : {Json(), Json::object({{"url", "file:///etc/hostname"}, {"ready", true}}), Json::object({{"url", "/etc/hostname"}, {"ready", true}})}) {
        f.sign();
        f.http.last().answer(200, answer);
        REQUIRE(f.answer);
        REQUIRE_FALSE(*f.answer);
        CHECK(f.answer->error().failure.code == "answer_invalid");
    }
}
