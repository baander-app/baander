#include "baander/client/media/download_capabilities.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

const DestinationCapabilities kPlayer{
    .containers = {"matroska", "mp4"},
    .videoCodecs = {"h264", "hevc", "av1", "vvc"},
    .audioCodecs = {"aac", "eac3", "dts"},
    .passthroughAudioCodecs = {},
    .transports = {"file"},
    .pixelFormats = {"yuv420p", "yuv420p10le"},
    .maxWidth = {},
    .maxHeight = {},
    .maxAudioChannels = {},
    .maxBitDepth = 10,
};

} // namespace

TEST_CASE("downloads are limited to what the player decodes and the display shows")
{
    CHECK(downloadCapabilities(kPlayer, {"h264", "hevc", "vvc", "aac", "eac3", "subrip"}, {.longestPixels = 3840, .longestPoints = 1920, .hdr = true})
          == *Json::parse(R"({
              "containers": ["matroska", "mp4"], "videoCodecs": ["h264", "hevc", "vvc"], "audioCodecs": ["aac", "eac3"],
              "pixelFormats": ["yuv420p", "yuv420p10le"], "maxWidth": 3840, "maxHeight": 3840, "maxBitDepth": 10,
              "tenBitVideoCodecs": ["hevc", "vvc"], "pqVideoCodecs": ["hevc", "vvc"], "hlgVideoCodecs": ["hevc", "vvc"],
              "dolbyVisionProfiles": [5, 7, 8], "hdrDisplay": true, "screenClass": "desktop"
          })"));
}

TEST_CASE("a player without native output has no HDR and no Dolby Vision")
{
    const Json embedded = downloadCapabilities(kPlayer, {"hevc"}, {.longestPixels = 1366, .longestPoints = 1366, .nativeOutput = false, .hdr = true});
    CHECK_FALSE(embedded["hdrDisplay"].boolean());
    CHECK(embedded["dolbyVisionProfiles"] == Json::array());
    CHECK(embedded["maxWidth"].integer() == 1920);
}

TEST_CASE("Dolby Vision needs an HEVC decoder, and a large screen counts as a television")
{
    const Json large = downloadCapabilities(kPlayer, {"h264"}, {.longestPixels = 3840, .longestPoints = 3840});
    CHECK_FALSE(large["hdrDisplay"].boolean());
    CHECK(large["dolbyVisionProfiles"] == Json::array());
    CHECK(large["tenBitVideoCodecs"] == Json::array());
    CHECK(large["screenClass"].string() == "tv_2160p");
}
