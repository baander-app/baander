#include "baander/client/downloads/download_text.h"

#include "baander/client/base/text.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

constexpr std::pair<std::string_view, std::string_view> kReasons[] = {
    // Why the server does not offer a choice, or refuses a request.
    {"above_source", "This option is larger than the source"},
    {"server_cannot_encode", "This server cannot encode this choice"},
    {"device_cannot_decode", "This device cannot play this choice"},
    {"quality_policy", "The quality policy does not allow this choice"},
    {"user_cap", "Your download quality limit does not allow this choice"},
    {"disc_title", "Disc titles are always converted"},
    {"dolby_vision_profile", "This device or this server does not support the title’s Dolby Vision format"},
    {"downloads_disabled", "Downloads are turned off for your account"},
    {"no_download_slots", "This server does not prepare downloads"},
    {"image_subtitle", "Image subtitles can only be burned in"},
    {"rate_too_low", "The target size or bitrate leaves no room for the video beside its audio"},
    {"duration_unknown", "This choice needs the length of the video, which is unknown"},
    {"active_limit", "You already have as many active downloads as your limit allows"},
    {"name_taken", "A preset with that name already exists"},
    {"guest_account", "Guest accounts cannot download"},
    {"account_disabled", "Your account is turned off"},
    {"media_unavailable", "This video is no longer in your libraries"},
    {"not_retryable", "This download cannot be retried"},
    {"unknown_device", "This device is no longer registered"},
    {"unknown_preset", "This preset no longer exists"},
    // Why a download waits or has ended on the server.
    {"slot", "Waiting for a slot"},
    {"storage", "Waiting for storage"},
    {"live_playback", "Paused for live playback"},
    {"estimate", "Paused for an estimate"},
    {"source_unavailable", "Source unavailable"},
    {"source_changed", "Source changed"},
    {"encoder_unavailable", "Encoder unavailable"},
    {"server_storage_full", "The server’s download storage is full"},
    {"encode_failed", "Encoding failed"},
    {"run_time_exceeded", "Encoding took too long"},
    {"target_exceeded", "The file exceeded its target size"},
    {"member", "Cancelled by you"},
    {"permission_revoked", "Download permission was revoked"},
    {"access_revoked", "Library access was revoked"},
    {"account_departed", "The account was removed"},
    {"admin", "Cancelled by an administrator"},
};

std::string rateText(std::string_view mode, const Json &value)
{
    if (mode == "quality") return "quality " + std::to_string(value.integer());
    if (mode == "bitrate") return ratingText(value.number() / 1e6) + " Mbps";
    return bytesText(value.maybeInteger()) + " target";
}

} // namespace

std::string bytesText(std::optional<std::int64_t> bytes)
{
    if (!bytes || *bytes < 0) return "Unknown";
    if (*bytes < 1024) return std::to_string(*bytes) + " B";
    constexpr std::array kUnits{"KB", "MB", "GB", "TB"};
    double size = static_cast<double>(*bytes) / 1024;
    std::size_t unit = 0;
    for (; size >= 1024 && unit + 1 < kUnits.size(); ++unit) size /= 1024;
    return ratingText(size) + ' ' + kUnits[unit];
}

std::string downloadReason(std::string_view code)
{
    const auto known = std::ranges::find(kReasons, code, [](const auto &reason) { return reason.first; });
    if (known != std::end(kReasons)) return std::string(known->second);
    std::string words(code);
    std::ranges::replace(words, '_', ' ');
    return words;
}

Failure downloadFailure(Failure failure, std::string_view otherwise)
{
    if (failure.reason.empty()) return withFallback(std::move(failure), otherwise);
    failure.message = downloadReason(failure.reason) + '.';
    return failure;
}

std::string codecText(std::string_view codec)
{
    if (codec == "h264") return "H.264";
    return uppered(codec);
}

std::string selectionText(const Json &selection)
{
    if (selection["original"].boolean()) return "Original";
    const std::string resolution = selection["resolution"].string();
    const std::string rateMode = selection["rateMode"].string();
    return dotted({
        resolution == "source" ? "Source size" : resolution,
        codecText(selection["videoCodec"].string()),
        rateMode.empty() ? std::string() : rateText(rateMode, selection["rateValue"]),
        selection["keepHdr"].boolean() ? "HDR" : "",
    });
}

} // namespace baander::client
