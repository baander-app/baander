#include "baander/client/media/delivery.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <array>

namespace baander::client {

namespace {

constexpr auto kKinds = std::to_array<std::pair<std::string_view, DeliveryKind>>({
    {"original", DeliveryKind::Original},
    {"cached", DeliveryKind::Cached},
    {"copy", DeliveryKind::Copy},
    {"encoded", DeliveryKind::Encoded},
    {"incompatible", DeliveryKind::Incompatible},
});

constexpr auto kIncompatibilities = std::to_array<std::pair<std::string_view, const char *>>({
    {"requested_quality_unavailable", "The chosen quality is not available for this video."},
    {"destination_media_unsupported", "This device does not report support for a playable media format."},
    {"source_stream_metadata_unavailable", "Playback needs stream information that is missing. Scan this item again to update it."},
    {"source_color_metadata_unavailable", "Playback needs video color information that is missing. Scan this item again to update it."},
    {"video_pixel_format_unsupported", "This device cannot play the video's pixel format without re-encoding."},
    {"video_bit_depth_unsupported", "This device cannot play the video's color depth without re-encoding."},
    {"video_hdr_unsupported", "This device cannot play this HDR video without re-encoding."},
    {"subtitle_burn_in_required", "These subtitles need to be burned into the video, which requires re-encoding."},
    {"subtitle_delivery_unsupported", "This device cannot play the stream format needed to preserve this video's subtitles."},
    {"video_codec_unsupported", "This device cannot play the video codec without re-encoding."},
    {"video_dimensions_unsupported", "This device cannot play the video's resolution without re-encoding."},
    {"audio_codec_unsupported", "This device cannot play the audio codec without re-encoding."},
    {"audio_channels_unsupported", "This device cannot play this audio channel layout without re-encoding."},
    {"container_unsupported", "This item's container cannot be played or remuxed for this device."},
    {"audio_stream_selection_requires_remux", "The selected audio track needs remuxing into a format this device can play."},
    {"audio_stream_unavailable", "The selected audio track is no longer available. Choose another audio track."},
    {"audio_transcoding_disabled", "This audio needs re-encoding, which is disabled in the server's settings."},
    {"audio_too_long_to_convert", "This device cannot play the file's format, and the file is too long for the server to convert."},
    {"media_unavailable", "This item's file is no longer inside its library on the server, so it cannot play."},
});

Json listOf(const std::vector<std::string> &values)
{
    return Json::Array(values.begin(), values.end());
}

std::optional<int> limitOf(const Json &number)
{
    if (!number.isNumber()) return std::nullopt;
    return static_cast<int>(number.integer());
}

Json requestBody(const DeliveryRequest &request, const DestinationCapabilities &capabilities)
{
    Json body = Json::object({
        {"kind", request.kind},
        {"id", request.id},
        {"containers", listOf(capabilities.containers)},
        {"videoCodecs", listOf(capabilities.videoCodecs)},
        {"audioCodecs", listOf(capabilities.audioCodecs)},
        {"passthroughAudioCodecs", listOf(capabilities.passthroughAudioCodecs)},
        {"transports", listOf(capabilities.transports)},
        {"pixelFormats", listOf(capabilities.pixelFormats)},
        {"maxBitDepth", capabilities.maxBitDepth},
        {"supportsHdr", capabilities.supportsHdr},
        {"selectsTracksInFile", capabilities.selectsTracksInFile},
    });
    if (capabilities.findsPlacesInMp3) body.set("findsPlacesInMp3", true);
    body.setPresent("maxWidth", capabilities.maxWidth);
    body.setPresent("maxHeight", capabilities.maxHeight);
    body.setPresent("maxAudioChannels", capabilities.maxAudioChannels);
    body.setPresent("audioStreamIndex", request.audioStreamIndex);
    body.setPresent("qualityTier", request.discTitle ? std::optional<std::string>("source") : request.qualityTier);
    if (!request.requestId.empty()) body.set("requestId", request.requestId);
    if (request.audioOffsetMs != 0) body.set("audioOffsetMs", request.audioOffsetMs);
    if (!request.selectedSubtitleKey.empty()) body.set("selectedSubtitleKey", request.selectedSubtitleKey);
    if (!request.selectedSubtitleRevision.empty()) body.set("selectedSubtitleRevision", request.selectedSubtitleRevision);
    if (request.subtitleOffsetMs != 0) body.set("subtitleOffsetMs", request.subtitleOffsetMs);
    if (!request.subtitleRendererSupported) body.set("subtitleRendererSupported", false);
    if (request.subtitleBurnIn) body.set("subtitleBurnIn", true);
    if (request.sourcePlaybackFailed) body.set("sourcePlaybackFailed", true);
    if (!request.party.empty()) body.set("party", request.party);
    return body;
}

/** Nothing for an answer to another request or one the player cannot start from. */
std::optional<Delivery> readDelivery(const Json &answer, const std::string &requestId)
{
    const auto kind = std::ranges::find(kKinds, answer["kind"].string(), &std::pair<std::string_view, DeliveryKind>::first);
    if (kind == kKinds.end() || (!requestId.empty() && answer["requestId"].string() != requestId)) return std::nullopt;
    Delivery delivery{
        .kind = kind->second,
        .reason = answer["reason"].string(),
        .url = {},
        .selectedSubtitleKey = answer["selectedSubtitleKey"].string(),
        .subtitleDelivery = answer["subtitleDelivery"].string(),
        .sourceQualityAvailable = answer["sourceQualityAvailable"].boolean(),
        .selection = {},
    };
    if (const Json &selection = answer["selection"]; selection.isObject()) {
        delivery.selection = StreamSelection{
            .container = selection["container"].string(),
            .transport = selection["transport"].string(),
            .videoStreamIndex = maybeInt(selection["videoStreamIndex"]),
            .audioStreamIndex = maybeInt(selection["audioStreamIndex"]),
        };
        const std::string &transport = delivery.selection->transport;
        const bool known = transport == "file" || transport == "hls" || transport == "dash";
        if (delivery.selection->container.empty() || !known) return std::nullopt;
    }
    if (delivery.kind == DeliveryKind::Copy) {
        if (!delivery.selection) return std::nullopt;
        delivery.jobId = answer["jobId"].string();
        delivery.sessionId = answer["sessionId"].string();
        // The address of a copied video comes with its signature, and that of a song is here.
        if (!delivery.jobId.empty() && !delivery.sessionId.empty()) return delivery;
    }
    if (delivery.kind != DeliveryKind::Incompatible) {
        delivery.url = answer["url"].string();
        // Only the conversion of a spoken file has an address in this answer.
        const bool mayLack = delivery.kind == DeliveryKind::Encoded && delivery.url.empty();
        if (!mayLack && !isWebAddress(delivery.url)) return std::nullopt;
    }
    return delivery;
}

} // namespace

DestinationCapabilities destinationCapabilitiesOf(const Json &described)
{
    return {
        .containers = textsOf(described["containers"]),
        .videoCodecs = textsOf(described["videoCodecs"]),
        .audioCodecs = textsOf(described["audioCodecs"]),
        .passthroughAudioCodecs = textsOf(described["passthroughAudioCodecs"]),
        .transports = textsOf(described["transports"]),
        .pixelFormats = textsOf(described["pixelFormats"]),
        .maxWidth = limitOf(described["maxWidth"]),
        .maxHeight = limitOf(described["maxHeight"]),
        .maxAudioChannels = limitOf(described["maxAudioChannels"]),
        .maxBitDepth = static_cast<int>(described["maxBitDepth"].integer(8)),
        .supportsHdr = described["supportsHdr"].boolean(),
        .selectsTracksInFile = described["selectsTracksInFile"].boolean(),
        .findsPlacesInMp3 = described["findsPlacesInMp3"].boolean(),
    };
}

ApiClient::RequestId negotiateDelivery(Loop &loop, ApiClient &api, const DeliveryRequest &request,
                                       const DestinationCapabilities &capabilities,
                                       std::function<void(const std::expected<Delivery, Failure> &)> done)
{
    return fetch(loop, api, jsonRequest("POST", "/api/stream/delivery", requestBody(request, capabilities)),
                 [requestId = request.requestId](const Json &answer) { return readDelivery(answer, requestId); }, std::move(done));
}

std::string incompatibilityText(std::string_view reason)
{
    const auto known = std::ranges::find(kIncompatibilities, reason, &std::pair<std::string_view, const char *>::first);
    return known != kIncompatibilities.end() ? known->second
                                             : "This item cannot play on this device with the server's current playback settings.";
}

} // namespace baander::client
