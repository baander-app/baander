#include "core/playback_adapter.h"

#include "core/bridge/convert.h"

#include <QTimeZone>

#include <utility>

namespace baander::core {

namespace {

PlaybackAdapterResult busyResult()
{
    PlaybackAdapterResult result;
    result.ok = false;
    result.rejectionReason = QStringLiteral("destination_busy");
    result.error = QStringLiteral("The player is in use.");
    return result;
}

client::PlaybackObservation observationToCore(const PlaybackObservation &observation)
{
    return {.state = toCore(observation.observedState), .position = observation.position, .volume = observation.volume};
}

PlaybackAdapterCallback callbackToQt(client::PlaybackAdapter::Done done)
{
    return [done = std::move(done)](const PlaybackAdapterResult &result) {
        if (result.ok) done(observationToCore(result.observation));
        else done(std::unexpected(toCore(result.rejectionReason)));
    };
}

} // namespace

PlaybackCommand commandToQt(const client::PlaybackCommand &command)
{
    return {
        .id = toQt(command.id),
        .attemptId = toQt(command.attemptId),
        .revision = static_cast<int>(command.revision),
        .incarnationId = toQt(command.incarnationId),
        .epoch = static_cast<int>(command.epoch),
        .type = toQt(command.type),
        .payload = objectToQt(command.payload),
        .expiresAt = QDateTime::fromMSecsSinceEpoch(command.expiresAt.time_since_epoch().count(), QTimeZone::UTC),
    };
}

QString normalizedRejectionReason(const QString &reason)
{
    return toQt(client::normalizedRejectionReason(toCore(reason)));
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

void CorePlaybackAdapter::prepare(const client::PlaybackCommand &command, Done done)
{
    player_->prepare(commandToQt(command), callbackToQt(std::move(done)));
}

void CorePlaybackAdapter::quiesce(Done done)
{
    player_->quiesce(callbackToQt(std::move(done)));
}

void CorePlaybackAdapter::execute(const client::PlaybackCommand &command, Done done)
{
    player_->execute(commandToQt(command), callbackToQt(std::move(done)));
}

void CorePlaybackAdapter::stop(Done done)
{
    player_->stop(callbackToQt(std::move(done)));
}

client::PlaybackObservation CorePlaybackAdapter::observe()
{
    return observationToCore(player_->observe());
}

client::PlaybackContent CorePlaybackAdapter::content()
{
    const PlaybackContent content = player_->content();
    return {
        .media = content.media.isEmpty() ? client::Json() : jsonToCore(content.media),
        .queue = listToCore(content.queue),
        .index = content.index,
        .loaded = content.loaded,
        .busy = content.busy,
    };
}

} // namespace baander::core
