#include "baander/client/playback/playback_adapter.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

std::optional<PlaybackCommand> playbackCommandFrom(const Json &json)
{
    const auto expiresAt = parseIsoTime(json["expiresAt"].string());
    PlaybackCommand command{
        .id = json["id"].string(),
        .attemptId = json["attemptId"].string(),
        .revision = json["revision"].integer(-1),
        .incarnationId = json["incarnationId"].string(),
        .epoch = json["epoch"].integer(),
        .type = json["type"].string(),
        .payload = json["payload"],
        .expiresAt = expiresAt.value_or(WallTime()),
    };
    static constexpr std::array<std::string_view, 3> kStates{"playing", "paused", "stopped"};
    if (!expiresAt || command.id.empty() || command.attemptId.empty() || command.type.empty()
        || !std::ranges::contains(kStates, command.payload["desiredState"].string())) {
        return std::nullopt;
    }
    return command;
}

std::string normalizedRejectionReason(std::string_view reason)
{
    static constexpr std::array<std::string_view, 23> kReasons{
        "source_color_metadata_unavailable",
        "video_pixel_format_unsupported",
        "video_bit_depth_unsupported",
        "video_hdr_unsupported",
        "subtitle_burn_in_required",
        "video_codec_unsupported",
        "video_dimensions_unsupported",
        "audio_codec_unsupported",
        "audio_channels_unsupported",
        "source_stream_metadata_unavailable",
        "audio_stream_selection_requires_remux",
        "container_unsupported",
        "audio_stream_unavailable",
        "audio_transcoding_disabled",
        "audio_too_long_to_convert",
        "destination_media_unsupported",
        "subtitle_delivery_unsupported",
        "subtitle_unavailable",
        "subtitle_selection_required",
        "browser_rejected_source",
        "media_unavailable",
        "declined_at_destination",
        "destination_busy",
    };
    return std::string(std::ranges::contains(kReasons, reason) ? reason : "unknown");
}

namespace {

std::unexpected<std::string> busy()
{
    return std::unexpected(std::string("destination_busy"));
}

} // namespace

void GatedPlaybackAdapter::prepare(const PlaybackCommand &command, Done done)
{
    if (isOpen_()) player_.prepare(command, std::move(done));
    else done(busy());
}

void GatedPlaybackAdapter::quiesce(Done done)
{
    if (isOpen_()) player_.quiesce(std::move(done));
    else done(PlaybackObservation());
}

void GatedPlaybackAdapter::execute(const PlaybackCommand &command, Done done)
{
    if (isOpen_()) player_.execute(command, std::move(done));
    else if (command.type == "stop" || command.type == "observe") done(PlaybackObservation());
    else done(busy());
}

void GatedPlaybackAdapter::stop(Done done)
{
    if (isOpen_()) player_.stop(std::move(done));
    else done(PlaybackObservation());
}

PlaybackObservation GatedPlaybackAdapter::observe()
{
    return isOpen_() ? player_.observe() : PlaybackObservation();
}

PlaybackContent GatedPlaybackAdapter::content()
{
    return isOpen_() ? player_.content() : PlaybackContent();
}

void GatedPlaybackAdapter::dropPreparation()
{
    if (isOpen_()) player_.dropPreparation();
}

void GatedPlaybackAdapter::silenceLostPlayback()
{
    if (isOpen_()) player_.silenceLostPlayback();
}

} // namespace baander::client
