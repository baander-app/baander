#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"

#include <expected>
#include <functional>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

struct StreamSignRequest
{
    std::string videoId;
    /** The one the delivery was asked for with. */
    std::string requestId;
    /** `hls` or `dash` */
    std::string transport = "hls";
    std::optional<int> audioStreamIndex;
    int audioOffsetMs = 0;
    std::string selectedSubtitleKey;
    std::string selectedSubtitleRevision;
    int subtitleOffsetMs = 0;
    std::optional<std::string> qualityTier;
    std::string party;
    /** Where to start encoding, in seconds. */
    double position = 0;
    bool paused = false;
    /** Asks for the sessions of these jobs again instead of opening one at the position. */
    bool refresh = false;
    std::vector<std::string> jobIds;
    std::string attachedSet;
};

/** An encoded or copied stream, which plays from its address once it is ready. */
struct SignedStream
{
    std::string url;
    std::string sessionId;
    std::vector<std::string> jobIds;
    double duration = 0;
    /** Where the stream's first frame is in the video, in seconds. */
    std::optional<double> startTime;
    bool ready = false;
    std::string status;
    std::string renditionSet;
    /** What the server still does before the stream is ready. */
    std::string preparationStage;
    std::optional<WallTime> expiresAt;
};

/** Status 410 means that the sessions have ended, with `expired`, `failed` or `cancelled` as the reason. */
struct SignRefusal
{
    Failure failure;
    /** Set too when the server is only not ready yet. */
    std::string preparationStage;
};

/** Opens or refreshes the server's session for a stream that needsSigning(), and signs its address. */
ApiClient::RequestId signStream(Loop &loop, ApiClient &api, const StreamSignRequest &request,
                                std::function<void(const std::expected<SignedStream, SignRefusal> &)> done);

} // namespace baander::client
