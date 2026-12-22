#include "core/playback_adapter.h"

#include <QJsonValue>
#include <QSet>

namespace baander::core {

namespace {

bool isState(const QString &state)
{
    return state == QStringLiteral("playing") || state == QStringLiteral("paused")
           || state == QStringLiteral("stopped");
}

PlaybackAdapterResult busyResult()
{
    PlaybackAdapterResult result;
    result.ok = false;
    result.rejectionReason = QStringLiteral("destination_busy");
    result.error = QStringLiteral("The player is in use.");
    return result;
}

} // namespace

bool PlaybackCommand::isValid() const
{
    const QJsonValue media = payload.value(QStringLiteral("media"));
    return !id.isEmpty() && !attemptId.isEmpty() && revision >= 0 && !incarnationId.isEmpty()
           && epoch >= 1 && !type.isEmpty() && (media.isObject() || media.isNull())
           && payload.value(QStringLiteral("queue")).isArray()
           && payload.value(QStringLiteral("currentTrackIndex")).isDouble()
           && payload.value(QStringLiteral("position")).isDouble()
           && isState(payload.value(QStringLiteral("desiredState")).toString())
           && expiresAt.isValid();
}

std::optional<PlaybackCommand> PlaybackCommand::fromJson(const QJsonObject &json)
{
    PlaybackCommand command;
    command.id = json.value(QStringLiteral("id")).toString();
    command.attemptId = json.value(QStringLiteral("attemptId")).toString();
    command.revision = json.value(QStringLiteral("revision")).toInt(-1);
    command.incarnationId = json.value(QStringLiteral("incarnationId")).toString();
    command.epoch = json.value(QStringLiteral("epoch")).toInt(0);
    command.type = json.value(QStringLiteral("type")).toString();
    command.payload = json.value(QStringLiteral("payload")).toObject();
    command.expiresAt = QDateTime::fromString(json.value(QStringLiteral("expiresAt")).toString(), Qt::ISODateWithMs);
    if (!command.expiresAt.isValid()) {
        command.expiresAt = QDateTime::fromString(json.value(QStringLiteral("expiresAt")).toString(), Qt::ISODate);
    }
    if (!command.isValid()) return std::nullopt;
    return command;
}

QJsonObject PlaybackCommand::toJson() const
{
    return QJsonObject{
        {QStringLiteral("id"), id},
        {QStringLiteral("attemptId"), attemptId},
        {QStringLiteral("revision"), revision},
        {QStringLiteral("incarnationId"), incarnationId},
        {QStringLiteral("epoch"), epoch},
        {QStringLiteral("type"), type},
        {QStringLiteral("payload"), payload},
        {QStringLiteral("expiresAt"), expiresAt.toUTC().toString(Qt::ISODateWithMs)},
    };
}

bool isPlaybackRejectionReason(const QString &reason)
{
    static const QSet<QString> reasons{
        QStringLiteral("source_color_metadata_unavailable"),
        QStringLiteral("video_pixel_format_unsupported"),
        QStringLiteral("video_bit_depth_unsupported"),
        QStringLiteral("video_hdr_unsupported"),
        QStringLiteral("subtitle_burn_in_required"),
        QStringLiteral("video_codec_unsupported"),
        QStringLiteral("video_dimensions_unsupported"),
        QStringLiteral("audio_codec_unsupported"),
        QStringLiteral("audio_channels_unsupported"),
        QStringLiteral("source_stream_metadata_unavailable"),
        QStringLiteral("audio_stream_selection_requires_remux"),
        QStringLiteral("container_unsupported"),
        QStringLiteral("audio_stream_unavailable"),
        QStringLiteral("audio_transcoding_disabled"),
        QStringLiteral("destination_media_unsupported"),
        QStringLiteral("subtitle_delivery_unsupported"),
        QStringLiteral("subtitle_unavailable"),
        QStringLiteral("subtitle_selection_required"),
        QStringLiteral("browser_rejected_source"),
        QStringLiteral("media_unavailable"),
        QStringLiteral("declined_at_destination"),
        QStringLiteral("destination_busy"),
        QStringLiteral("unknown"),
    };
    return reasons.contains(reason);
}

QString normalizedRejectionReason(const QString &reason)
{
    return isPlaybackRejectionReason(reason) ? reason : QStringLiteral("unknown");
}

void PlaybackAdapter::prepare(const PlaybackCommand &, PlaybackAdapterCallback done)
{
    PlaybackAdapterResult result;
    result.ok = false;
    result.rejectionReason = QStringLiteral("unknown");
    result.error = QStringLiteral("This device has no player to prepare media.");
    done(result);
}

void PlaybackAdapter::quiesce(PlaybackAdapterCallback done)
{
    PlaybackAdapterResult result;
    result.observation = observe();
    done(result);
}

void PlaybackAdapter::execute(const PlaybackCommand &, PlaybackAdapterCallback done)
{
    PlaybackAdapterResult result;
    result.ok = false;
    result.error = QStringLiteral("This device has no player to execute commands.");
    done(result);
}

void PlaybackAdapter::stop(PlaybackAdapterCallback done)
{
    quiesce(std::move(done));
}

PlaybackObservation PlaybackAdapter::observe()
{
    return PlaybackObservation{};
}

PlaybackContent PlaybackAdapter::content()
{
    return {};
}

void PlaybackAdapter::dropPreparation()
{
}

void PlaybackAdapter::silenceLostPlayback()
{
}

GatedPlaybackAdapter::GatedPlaybackAdapter(PlaybackAdapter *player, std::function<bool()> open)
    : player_(player)
    , open_(std::move(open))
{
}

void GatedPlaybackAdapter::prepare(const PlaybackCommand &command, PlaybackAdapterCallback done)
{
    if (open_()) player_->prepare(command, std::move(done));
    else done(busyResult());
}

void GatedPlaybackAdapter::quiesce(PlaybackAdapterCallback done)
{
    if (open_()) player_->quiesce(std::move(done));
    else done({});
}

void GatedPlaybackAdapter::execute(const PlaybackCommand &command, PlaybackAdapterCallback done)
{
    if (open_()) player_->execute(command, std::move(done));
    else if (command.type == QStringLiteral("stop") || command.type == QStringLiteral("observe")) done({});
    else done(busyResult());
}

void GatedPlaybackAdapter::stop(PlaybackAdapterCallback done)
{
    if (open_()) player_->stop(std::move(done));
    else done({});
}

PlaybackObservation GatedPlaybackAdapter::observe()
{
    return open_() ? player_->observe() : PlaybackObservation{};
}

void GatedPlaybackAdapter::dropPreparation()
{
    if (open_()) player_->dropPreparation();
}

void GatedPlaybackAdapter::silenceLostPlayback()
{
    if (open_()) player_->silenceLostPlayback();
}

} // namespace baander::core
