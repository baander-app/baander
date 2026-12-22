#include "baander/client/media/download_capabilities.h"

#include <algorithm>

namespace baander::client {

Json downloadCapabilities(const DestinationCapabilities &player, const std::vector<std::string> &decoders,
                          const DownloadDisplay &display)
{
    // A smaller screen still gets 1080p files, which the player scales down.
    constexpr int kSmallestFrame = 1920;
    constexpr int kLargeScreenPoints = 3000;
    const auto decodes = [&decoders](const std::string &codec) { return std::ranges::find(decoders, codec) != decoders.end(); };
    const auto decoded = [&decodes](const std::vector<std::string> &codecs) {
        Json list = Json::array();
        for (const std::string &codec : codecs) {
            if (decodes(codec)) list.append(codec);
        }
        return list;
    };
    const auto all = [](const std::vector<std::string> &values) { return Json(Json::Array(values.begin(), values.end())); };
    // FFmpeg's decoders of these codecs take 10 bits and every transfer function.
    const Json tenBit = decoded({"hevc", "av1", "vvc"});
    const bool dolbyVision = display.nativeOutput && decodes("hevc");
    const int frame = std::max(display.longestPixels, kSmallestFrame);
    return Json::object({
        {"containers", all(player.containers)},
        {"videoCodecs", decoded(player.videoCodecs)},
        {"audioCodecs", decoded(player.audioCodecs)},
        {"pixelFormats", all(player.pixelFormats)},
        {"maxWidth", frame},
        {"maxHeight", frame},
        {"maxBitDepth", player.maxBitDepth},
        {"tenBitVideoCodecs", tenBit},
        {"pqVideoCodecs", tenBit},
        {"hlgVideoCodecs", tenBit},
        {"dolbyVisionProfiles", dolbyVision ? Json::array({5, 7, 8}) : Json::array()},
        {"hdrDisplay", display.nativeOutput && display.hdr},
        {"screenClass", display.longestPoints >= kLargeScreenPoints ? "tv_2160p" : "desktop"},
    });
}

} // namespace baander::client
