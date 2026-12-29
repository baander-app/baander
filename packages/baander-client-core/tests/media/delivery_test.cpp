#include "baander/client/media/delivery.h"

#include "baander/client/media/signed_url.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture : test::ApiFixture
{
    Json posted(const DeliveryRequest &request, const DestinationCapabilities &capabilities = {})
    {
        negotiate(request, capabilities);
        return http.last().json();
    }

    std::expected<Delivery, Failure> answered(const char *json, std::string requestId = "request-1")
    {
        negotiate({.kind = "video", .id = "video-arrival", .requestId = std::move(requestId)});
        http.last().answer(200, *Json::parse(json));
        REQUIRE(answer);
        return *answer;
    }

    void negotiate(const DeliveryRequest &request, const DestinationCapabilities &capabilities = {})
    {
        answer.reset();
        negotiateDelivery(clock.loop, api, request, capabilities, [this](const auto &delivery) { answer = delivery; });
    }

    std::optional<std::expected<Delivery, Failure>> answer;
};

} // namespace

TEST_CASE("a delivery is asked for with what the device plays")
{
    Fixture f;
    const DestinationCapabilities television{
        .containers = {"matroska", "mp4"},
        .videoCodecs = {"hevc"},
        .audioCodecs = {"truehd"},
        .passthroughAudioCodecs = {"ac3"},
        .transports = {"file"},
        .pixelFormats = {"yuv420p10le"},
        .maxWidth = {},
        .maxHeight = {},
        .maxAudioChannels = 8,
        .maxBitDepth = 10,
        .supportsHdr = true,
        .selectsTracksInFile = true,
    };
    CHECK(f.posted({.kind = "video", .id = "video-arrival", .requestId = "request-1"}, television) == *Json::parse(R"({
        "kind": "video", "id": "video-arrival", "requestId": "request-1",
        "containers": ["matroska", "mp4"], "videoCodecs": ["hevc"], "audioCodecs": ["truehd"], "passthroughAudioCodecs": ["ac3"],
        "transports": ["file"], "pixelFormats": ["yuv420p10le"], "maxAudioChannels": 8, "maxBitDepth": 10, "supportsHdr": true,
        "selectsTracksInFile": true
    })"));
    CHECK(f.target(0) == "/api/stream/delivery");
    CHECK(f.http.last().request.method == "POST");
}

TEST_CASE("a delivery names only the choices that were made")
{
    Fixture f;
    DeliveryRequest request{.kind = "track", .id = "song"};
    const Json plain = f.posted(request);
    for (const char *name : {"requestId", "audioStreamIndex", "audioOffsetMs", "qualityTier", "selectedSubtitleKey", "selectedSubtitleRevision",
                             "subtitleOffsetMs", "subtitleRendererSupported", "subtitleBurnIn", "sourcePlaybackFailed", "party", "maxWidth"}) {
        CHECK_FALSE(plain.contains(name));
    }
    request.audioStreamIndex = 0;
    request.audioOffsetMs = -200;
    request.qualityTier = "1080p";
    request.selectedSubtitleKey = "s-1";
    request.selectedSubtitleRevision = "rev-1";
    request.subtitleOffsetMs = 500;
    request.subtitleRendererSupported = false;
    request.subtitleBurnIn = true;
    request.sourcePlaybackFailed = true;
    request.party = "party-1";
    const Json full = f.posted(request);
    CHECK(full["audioStreamIndex"] == Json(0));
    CHECK(full["audioOffsetMs"].integer() == -200);
    CHECK(full["qualityTier"].string() == "1080p");
    CHECK(full["selectedSubtitleKey"].string() == "s-1");
    CHECK(full["selectedSubtitleRevision"].string() == "rev-1");
    CHECK(full["subtitleOffsetMs"].integer() == 500);
    CHECK(full["subtitleRendererSupported"] == Json(false));
    CHECK(full["subtitleBurnIn"].boolean());
    CHECK(full["sourcePlaybackFailed"].boolean());
    CHECK(full["party"].string() == "party-1");
}

TEST_CASE("a file of a book is asked for by a player that finds its places in it")
{
    Fixture f;
    const DeliveryRequest request{.kind = "spoken", .id = "part-1"};
    CHECK_FALSE(f.posted(request).contains("findsPlacesInMp3"));
    const Json body = f.posted(request, {.containers = {"mp3"}, .findsPlacesInMp3 = true});
    CHECK(body["kind"].string() == "spoken");
    CHECK(body["findsPlacesInMp3"].boolean());
    CHECK(destinationCapabilitiesOf(body).findsPlacesInMp3);
}

TEST_CASE("a file of a book that is still converted has an address of its own")
{
    Fixture f;
    const char *address = "https://tv.baander.app/api/stream/original/spoken?id=part-1&format=opus&sig=sig&exp=100";
    const std::string answer = R"({"kind": "encoded", "reason": "audio_codec_unsupported", "url": ")" + std::string(address) + R"("})";
    const auto delivery = f.answered(answer.c_str(), {});
    REQUIRE(delivery);
    CHECK(delivery->kind == DeliveryKind::Encoded);
    CHECK(delivery->url == address);
    CHECK(incompatibilityText("audio_too_long_to_convert")
          == "This device cannot play the file's format, and the file is too long for the server to convert.");
}

TEST_CASE("a disc's title is asked for in source quality")
{
    Fixture f;
    DeliveryRequest request{.kind = "video", .id = "video-title", .requestId = "request-1", .discTitle = true};
    CHECK(f.posted(request)["qualityTier"].string() == "source");
    request.qualityTier = "1080p";
    CHECK(f.posted(request)["qualityTier"].string() == "source");
}

TEST_CASE("an original plays from its address")
{
    Fixture f;
    const auto delivery = f.answered(R"({"kind": "original", "url": "https://tv.baander.app/api/stream/video?id=abc&sig=sig&exp=100",
        "requestId": "request-1", "reason": null, "sourceQualityAvailable": true, "selection": null, "subtitleDelivery": "independent",
        "selectedSubtitleKey": "s-1"})");
    REQUIRE(delivery);
    CHECK(delivery->kind == DeliveryKind::Original);
    CHECK_FALSE(needsSigning(delivery->kind));
    CHECK(delivery->url == "https://tv.baander.app/api/stream/video?id=abc&sig=sig&exp=100");
    CHECK(delivery->sourceQualityAvailable);
    CHECK(delivery->subtitleDelivery == "independent");
    CHECK(delivery->selectedSubtitleKey == "s-1");
    CHECK_FALSE(delivery->selection);
}

TEST_CASE("a copied and an encoded stream need a signature")
{
    Fixture f;
    const auto copy = f.answered(R"({"kind": "copy", "url": "/api/transcode/video-1/master.m3u8", "requestId": "request-1",
        "jobId": "job-1", "sessionId": "session-1",
        "selection": {"container": "mp4", "transport": "hls", "videoStreamIndex": 0, "audioStreamIndex": 2}})");
    REQUIRE(copy);
    CHECK(needsSigning(copy->kind));
    CHECK(copy->jobId == "job-1");
    CHECK(copy->sessionId == "session-1");
    CHECK(copy->url.empty());
    CHECK(copy->selection == StreamSelection{.container = "mp4", .transport = "hls", .videoStreamIndex = 0, .audioStreamIndex = 2});

    const auto encoded = f.answered(R"({"kind": "encoded", "url": null, "requestId": "request-1", "selection": {"container": "mp4", "transport": "dash"}})");
    REQUIRE(encoded);
    CHECK(needsSigning(encoded->kind));
    CHECK(encoded->url.empty());
    CHECK_FALSE(encoded->selection->audioStreamIndex);
}

TEST_CASE("an incompatible title says why")
{
    Fixture f;
    const auto delivery = f.answered(R"({"kind": "incompatible", "reason": "video_hdr_unsupported", "requestId": "request-1"})");
    REQUIRE(delivery);
    CHECK(delivery->kind == DeliveryKind::Incompatible);
    CHECK(incompatibilityText(delivery->reason) == "This device cannot play this HDR video without re-encoding.");
    CHECK(incompatibilityText("") == "This item cannot play on this device with the server's current playback settings.");
}

TEST_CASE("a delivery that cannot be played from is refused")
{
    Fixture f;
    for (const char *json : {
             R"({"kind": "original", "url": "https://tv.baander.app/stream", "requestId": "request-2"})",
             R"({"kind": "original", "requestId": "request-1"})",
             R"({"kind": "cached", "url": " ", "requestId": "request-1"})",
             R"({"kind": "cached", "url": "file:///etc/hostname", "requestId": "request-1"})",
             R"({"kind": "original", "url": "/etc/hostname", "requestId": "request-1"})",
             R"({"kind": "copy", "url": "https://tv.baander.app/stream", "requestId": "request-1"})",
             R"({"kind": "copy", "url": "/api/transcode/video-1/master.m3u8", "requestId": "request-1",
                 "selection": {"container": "mp4", "transport": "hls"}})",
             R"({"kind": "encoded", "requestId": "request-1", "selection": {"container": "mp4", "transport": "tape"}})",
             R"({"kind": "encoded", "requestId": "request-1", "selection": {"transport": "hls"}})",
             R"({"kind": "projected", "requestId": "request-1"})",
             R"([])",
         }) {
        const auto delivery = f.answered(json);
        REQUIRE_FALSE(delivery);
        CHECK(delivery.error().code == "answer_invalid");
        CHECK(delivery.error().status == 200);
    }
    // A copied song has its own address.
    CHECK(f.answered(R"({"kind": "copy", "url": "https://tv.baander.app/stream", "selection": {"container": "mp4", "transport": "file"}})", ""));
    // A song has no request id to compare.
    CHECK(f.answered(R"({"kind": "original", "url": "https://tv.baander.app/stream"})", ""));
}

TEST_CASE("a refused delivery keeps the server's words and reason")
{
    Fixture f;
    f.negotiate({.kind = "track", .id = "song"});
    f.http.last().answer(409, test::refusal("Every stream of the party is taken.", Json::object({{"reason", "party_no_stream_free"}})));
    REQUIRE(f.answer);
    CHECK(f.answer->error().message == "Every stream of the party is taken.");
    CHECK(f.answer->error().reason == "party_no_stream_free");
    CHECK(f.answer->error().status == 409);
}

TEST_CASE("a signed address is refused in the second after its exp")
{
    CHECK(signedUrlExpiry("https://tv.baander.app/api/stream/video?id=abc&exp=100&sig=x") == WallTime(seconds(101)));
    CHECK(signedUrlExpiry("/api/stream/video?exp=5") == WallTime(seconds(6)));
    for (const char *url : {"", "https://tv.baander.app/stream", "https://tv.baander.app/stream?exp=", "https://tv.baander.app/stream?exp=0",
                            "https://tv.baander.app/stream?exp=soon", "https://tv.baander.app/stream?exp=5s", "https://tv.baander.app/stream?expires=5"}) {
        CHECK_FALSE(signedUrlExpiry(url));
    }
}
