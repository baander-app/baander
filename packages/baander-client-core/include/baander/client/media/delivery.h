#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What this device plays. The app knows its decoders, its screen and its audio output. */
struct DestinationCapabilities
{
    std::vector<std::string> containers;
    std::vector<std::string> videoCodecs;
    std::vector<std::string> audioCodecs;
    std::vector<std::string> passthroughAudioCodecs;
    std::vector<std::string> transports;
    std::vector<std::string> pixelFormats;
    std::optional<int> maxWidth;
    std::optional<int> maxHeight;
    std::optional<int> maxAudioChannels;
    int maxBitDepth = 8;
    bool supportsHdr = false;
    bool selectsTracksInFile = false;
    /**
     * The player plays from any place of an MP3 file of variable bit rate or without a length header. For one that does
     * not, the server copies the audio of such a file of a book or an episode into MP4.
     */
    bool findsPlacesInMp3 = false;
};

/** From an object with these members, each of which may be missing. */
DestinationCapabilities destinationCapabilitiesOf(const Json &described);

struct DeliveryRequest
{
    /** `video`, `track`, or `spoken` for a file of a book or an episode */
    std::string kind = "video";
    std::string id;
    /** A UUID the client makes for a video. The answer repeats it, and signing needs it again. */
    std::string requestId;
    /** A disc's title is asked for in source quality, which keeps passthrough audio in the file. */
    bool discTitle = false;
    std::optional<int> audioStreamIndex;
    int audioOffsetMs = 0;
    std::optional<std::string> qualityTier;
    std::string selectedSubtitleKey;
    std::string selectedSubtitleRevision;
    int subtitleOffsetMs = 0;
    bool subtitleRendererSupported = true;
    bool subtitleBurnIn = false;
    bool sourcePlaybackFailed = false;
    /** The party that plays it, empty for playback of one's own. */
    std::string party;
};

enum class DeliveryKind {
    Original,
    Cached,
    Copy,
    Encoded,
    Incompatible,
};

struct StreamSelection
{
    std::string container;
    /** `file`, `hls` or `dash` */
    std::string transport;
    std::optional<int> videoStreamIndex;
    std::optional<int> audioStreamIndex;

    friend bool operator==(const StreamSelection &, const StreamSelection &) = default;
};

/** How the server lets this device play a title. */
struct Delivery
{
    DeliveryKind kind = DeliveryKind::Incompatible;
    /** Why it cannot play here, for incompatibilityText(). */
    std::string reason;
    /**
     * The address to play, empty for one that comes with a signature and for an incompatible one. That of a spoken file
     * which the server still converts plays from the beginning only.
     */
    std::string url;
    /** The work and its session that the server began with this answer, for the copy of a video. */
    std::string jobId{};
    std::string sessionId{};
    std::string selectedSubtitleKey;
    std::string subtitleDelivery;
    bool sourceQualityAvailable = false;
    std::optional<StreamSelection> selection;
};

/** Whether the stream starts with signStream() and not with the delivery's own address. */
constexpr bool needsSigning(DeliveryKind kind)
{
    return kind == DeliveryKind::Encoded || kind == DeliveryKind::Copy;
}

/** Asks how a title plays on this device. */
ApiClient::RequestId negotiateDelivery(Loop &loop, ApiClient &api, const DeliveryRequest &request,
                                       const DestinationCapabilities &capabilities,
                                       std::function<void(const std::expected<Delivery, Failure> &)> done);

/** What to show about a title that cannot play here. */
std::string incompatibilityText(std::string_view reason);

} // namespace baander::client
