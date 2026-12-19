#include "app/playback_adapter.h"

#include "core/playback_queue.h"
#include "playback/music_engine.h"
#include "playback/video_playback_engine.h"
#include "playback/video_player_session.h"

#include <QHash>
#include <QJsonArray>
#include <QJsonValue>
#include <QPointer>
#include <QTimer>

#include <algorithm>
#include <cmath>
#include <functional>
#include <memory>

namespace baander::app {

using core::PlaybackAdapterCallback;
using core::PlaybackAdapterResult;
using core::PlaybackCommand;
using core::PlaybackObservation;

EnginePlaybackAdapter::EnginePlaybackAdapter(core::PlaybackQueue *queue,
                                             playback::MusicEngine *musicEngine,
                                             playback::VideoPlaybackEngine *videoEngine,
                                             playback::VideoPlayerSession *playerSession,
                                             QObject *parent)
    : QObject(parent)
    , queue_(queue)
    , musicEngine_(musicEngine)
    , videoEngine_(videoEngine)
    , playerSession_(playerSession)
{
}

EnginePlaybackAdapter::~EnginePlaybackAdapter() = default;

bool EnginePlaybackAdapter::isErrorState(const QString &state)
{
    return state == QStringLiteral("error");
}

QString EnginePlaybackAdapter::mediaKind(const QJsonObject &payload) const
{
    return payload.value(QStringLiteral("media")).toObject()
        .value(QStringLiteral("kind")).toString();
}

PlaybackObservation EnginePlaybackAdapter::observe()
{
    PlaybackObservation result;
    if (activeKind_ == QStringLiteral("song") && musicEngine_ != nullptr) {
        const QString state = musicEngine_->state();
        result.position = std::max(0.0, musicEngine_->position());
        if (state == QStringLiteral("playing")) result.observedState = QStringLiteral("playing");
        else if (state == QStringLiteral("paused")) result.observedState = QStringLiteral("paused");
        else if (state == QStringLiteral("loading")) result.observedState = QStringLiteral("unknown");
        else result.observedState = QStringLiteral("stopped");
    } else if (activeKind_ == QStringLiteral("video") && videoEngine_ != nullptr) {
        const QString state = videoEngine_->state();
        result.position = std::max(0.0, videoEngine_->position());
        if (state == QStringLiteral("playing") && !videoEngine_->paused()) {
            result.observedState = QStringLiteral("playing");
        } else if (state == QStringLiteral("paused")) {
            result.observedState = QStringLiteral("paused");
        } else if (state == QStringLiteral("loading") || state == QStringLiteral("negotiating")) {
            result.observedState = QStringLiteral("unknown");
        } else {
            result.observedState = QStringLiteral("stopped");
        }
    } else {
        result.observedState = QStringLiteral("stopped");
    }
    result.volume = currentVolume();
    return result;
}

double EnginePlaybackAdapter::currentVolume() const
{
    if (activeKind_ == QStringLiteral("song") && musicEngine_ != nullptr) return musicEngine_->volume();
    if (activeKind_ == QStringLiteral("video") && videoEngine_ != nullptr) return videoEngine_->volume();
    if (musicEngine_ != nullptr) return musicEngine_->volume();
    if (videoEngine_ != nullptr) return videoEngine_->volume();
    return fallbackVolume_;
}

PlaybackAdapterResult EnginePlaybackAdapter::currentResult() const
{
    PlaybackAdapterResult result;
    result.ok = true;
    result.observation = const_cast<EnginePlaybackAdapter *>(this)->observe();
    return result;
}

PlaybackAdapterResult EnginePlaybackAdapter::failureResult(const QString &message) const
{
    PlaybackAdapterResult result;
    result.ok = false;
    result.error = message;
    const QString reason = message.trimmed();
    result.rejectionReason = core::isPlaybackRejectionReason(reason)
        ? reason
        : QStringLiteral("unknown");
    result.observation = const_cast<EnginePlaybackAdapter *>(this)->observe();
    return result;
}

void EnginePlaybackAdapter::dropPreparation()
{
    if (!hasPrepared_) return;
    hasPrepared_ = false;
    preparedPayload_ = QJsonObject();
}

void EnginePlaybackAdapter::silenceLostPlayback()
{
    if (observe().observedState == QStringLiteral("playing")) {
        if (activeKind_ == QStringLiteral("song") && musicEngine_ != nullptr) musicEngine_->stop();
        if (activeKind_ == QStringLiteral("video") && videoEngine_ != nullptr) videoEngine_->stop();
    }
}

void EnginePlaybackAdapter::prepare(const PlaybackCommand &command, PlaybackAdapterCallback done)
{
    // Validate the media and remember it without starting the engines; the start command begins
    // playback once the transfer has committed.
    const QJsonValue mediaValue = command.payload.value(QStringLiteral("media"));
    if (mediaValue.isNull()) {
        PlaybackAdapterResult result;
        result.ok = true;
        result.observation = observe();
        result.observation.observedState = QStringLiteral("stopped");
        result.observation.position = std::max(0.0, command.payload.value(QStringLiteral("position")).toDouble(0.0));
        done(result);
        return;
    }
    if (!mediaValue.isObject()) {
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    const QJsonObject media = mediaValue.toObject();
    const QString kind = media.value(QStringLiteral("kind")).toString();
    const QString publicId = media.value(QStringLiteral("publicId")).toString();
    if ((kind != QStringLiteral("song") && kind != QStringLiteral("video")) || publicId.isEmpty()) {
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    preparedPayload_ = command.payload;
    hasPrepared_ = true;
    PlaybackAdapterResult result;
    result.ok = true;
    if (activeKind_.isEmpty()) {
        result.observation.observedState = QStringLiteral("stopped");
        result.observation.position = std::max(0.0, command.payload.value(QStringLiteral("position")).toDouble(0.0));
    } else {
        result.observation = observe();
    }
    done(result);
}

void EnginePlaybackAdapter::quiesce(PlaybackAdapterCallback done)
{
    const PlaybackObservation before = observe();
    if (musicEngine_ != nullptr) musicEngine_->stop();
    if (videoEngine_ != nullptr) videoEngine_->stop();
    if (queue_ != nullptr) queue_->clear();
    activeKind_.clear();
    activeMediaId_.clear();
    hasPrepared_ = false;
    preparedPayload_ = QJsonObject();
    ++operationGeneration_;
    PlaybackAdapterResult result;
    result.ok = true;
    result.observation = before;
    result.observation.observedState = QStringLiteral("stopped");
    result.observation.position = before.position;
    done(result);
    emit stopped();
}

void EnginePlaybackAdapter::stop(PlaybackAdapterCallback done)
{
    const PlaybackObservation before = observe();
    if (musicEngine_ != nullptr) musicEngine_->stop();
    if (videoEngine_ != nullptr) videoEngine_->stop();
    if (queue_ != nullptr) queue_->clear();
    activeKind_.clear();
    activeMediaId_.clear();
    hasPrepared_ = false;
    preparedPayload_ = QJsonObject();
    ++operationGeneration_;
    PlaybackAdapterResult result;
    result.ok = true;
    result.observation = before;
    result.observation.observedState = QStringLiteral("stopped");
    result.observation.position = before.position;
    done(result);
    emit stopped();
}

QVariantList EnginePlaybackAdapter::queueTracksForIds(const QStringList &ids) const
{
    QHash<QString, QVariantMap> existing;
    if (queue_ != nullptr) {
        for (const QVariant &value : queue_->queue()) {
            const QVariantMap map = value.toMap();
            const QString id = map.value(QStringLiteral("publicId")).toString();
            if (!id.isEmpty() && !existing.contains(id)) existing.insert(id, map);
        }
    }
    QVariantList tracks;
    for (const QString &id : ids) {
        if (existing.contains(id)) {
            tracks.append(existing.value(id));
            continue;
        }
        tracks.append(QVariantMap{
            {QStringLiteral("kind"), QStringLiteral("song")},
            {QStringLiteral("publicId"), id},
            {QStringLiteral("title"), id},
            {QStringLiteral("artistName"), QString()},
            {QStringLiteral("albumName"), QString()},
            {QStringLiteral("subtitle"), QString()},
            {QStringLiteral("available"), true},
        });
    }
    return tracks;
}

QVariantList EnginePlaybackAdapter::queueTracks(const QJsonObject &payload) const
{
    QStringList ids;
    for (const QJsonValue &value : payload.value(QStringLiteral("queue")).toArray()) {
        const QString id = value.toString();
        if (!id.isEmpty() && !ids.contains(id)) ids.append(id);
    }
    const QString mediaId = payload.value(QStringLiteral("media")).toObject()
                                .value(QStringLiteral("publicId")).toString();
    if (ids.isEmpty() && !mediaId.isEmpty()) ids.append(mediaId);
    return queueTracksForIds(ids);
}

void EnginePlaybackAdapter::applyQueue(const QJsonObject &payload, PlaybackAdapterCallback done)
{
    const QJsonValue queueValue = payload.value(QStringLiteral("queue"));
    if (!queueValue.isArray()) {
        done(failureResult(QStringLiteral("The queue is invalid.")));
        return;
    }
    QStringList ids;
    for (const QJsonValue &value : queueValue.toArray()) {
        if (!value.isString() || value.toString().isEmpty()) {
            done(failureResult(QStringLiteral("The queue contains an invalid track.")));
            return;
        }
        ids.append(value.toString());
    }
    const QJsonValue indexValue = payload.value(QStringLiteral("currentTrackIndex"));
    const double rawIndex = indexValue.toDouble(-1.0);
    if (!indexValue.isDouble() || !std::isfinite(rawIndex) || rawIndex < 0
        || std::floor(rawIndex) != rawIndex) {
        done(failureResult(QStringLiteral("The queue cursor is invalid.")));
        return;
    }
    const int index = static_cast<int>(rawIndex);
    if (ids.isEmpty() ? index != 0 : index >= ids.size()) {
        done(failureResult(QStringLiteral("The queue cursor is outside the queue.")));
        return;
    }
    const QVariantList tracks = queueTracksForIds(ids);
    bool applied = false;
    if (musicEngine_ != nullptr) applied = musicEngine_->applyQueueEdit(tracks, index);
    else if (queue_ != nullptr) applied = queue_->replaceQueue(tracks, index);
    if (!applied) {
        done(failureResult(QStringLiteral("The queue could not be applied.")));
        return;
    }
    done(currentResult());
}

void EnginePlaybackAdapter::startSong(const QJsonObject &payload, const QString &desiredState,
                                      PlaybackAdapterCallback done)
{
    if (queue_ == nullptr || musicEngine_ == nullptr) {
        done(failureResult(QStringLiteral("Playback is unavailable.")));
        return;
    }
    if (videoEngine_ != nullptr && videoEngine_->state() != QStringLiteral("idle")) {
        videoEngine_->stop();
    }
    const QJsonObject media = payload.value(QStringLiteral("media")).toObject();
    const QString songId = media.value(QStringLiteral("publicId")).toString();
    if (songId.isEmpty()) {
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    const QVariantList tracks = queueTracks(payload);
    if (tracks.isEmpty()) {
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    const int requestedIndex = payload.value(QStringLiteral("currentTrackIndex")).toInt(0);
    const int index = std::clamp(requestedIndex, 0, static_cast<int>(tracks.size()) - 1);
    const QVariantMap current = tracks.at(index).toMap();
    const QString title = current.value(QStringLiteral("title")).toString();
    activeKind_ = QStringLiteral("song");
    activeMediaId_ = songId;
    hasPrepared_ = false;
    preparedPayload_ = QJsonObject();
    ++operationGeneration_;
    if (!queue_->startPlaylist(songId, title.isEmpty() ? songId : title, tracks)) {
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    if (index > 0) queue_->playAt(index);
    if (desiredState == QStringLiteral("paused")) {
        // startPlaylist starts the first track synchronously; pause it while it loads so the
        // wait below completes once the engine reports the paused state.
        if (musicEngine_->state() == QStringLiteral("playing") || musicEngine_->state() == QStringLiteral("loading")) {
            musicEngine_->pause();
        }
    }
    const QString target = desiredState == QStringLiteral("paused")
        ? QStringLiteral("paused") : QStringLiteral("playing");
    emit musicStarted(songId);
    waitForDesiredState(target, 15'000, std::move(done));
}

void EnginePlaybackAdapter::startVideo(const QJsonObject &payload, const QString &desiredState,
                                       PlaybackAdapterCallback done)
{
    if (playerSession_ == nullptr || videoEngine_ == nullptr) {
        done(failureResult(QStringLiteral("Playback is unavailable.")));
        return;
    }
    if (musicEngine_ != nullptr && musicEngine_->state() != QStringLiteral("idle")) {
        musicEngine_->stop();
    }
    if (queue_ != nullptr) queue_->clear();
    const QJsonObject media = payload.value(QStringLiteral("media")).toObject();
    const QString videoId = media.value(QStringLiteral("publicId")).toString();
    if (videoId.isEmpty()) {
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    if (desiredState == QStringLiteral("stopped")) {
        videoEngine_->stop();
        activeKind_ = QStringLiteral("video");
        activeMediaId_ = videoId;
        ++operationGeneration_;
        PlaybackAdapterResult result;
        result.ok = true;
        result.observation = observe();
        result.observation.observedState = QStringLiteral("stopped");
        result.observation.position = payload.value(QStringLiteral("position")).toDouble(0.0);
        done(result);
        return;
    }

    activeKind_ = QStringLiteral("video");
    activeMediaId_ = videoId;
    hasPrepared_ = false;
    preparedPayload_ = QJsonObject();
    ++operationGeneration_;

    playback::VideoPlaybackRequest request;
    request.videoId = videoId;
    const QJsonObject viewing = media.value(QStringLiteral("viewing")).toObject();
    request.titleKind = viewing.value(QStringLiteral("titleKind")).toString();
    request.titleId = viewing.value(QStringLiteral("titleId")).toString();
    if (request.titleKind.isEmpty()) request.titleKind = QStringLiteral("movie");
    if (request.titleId.isEmpty()) request.titleId = videoId;
    request.title = payload.value(QStringLiteral("title")).toString();
    request.requestId = payload.value(QStringLiteral("requestId")).toString();
    request.discTitle = payload.value(QStringLiteral("discTitle")).toBool(false);
    request.startPosition = std::max(0.0, payload.value(QStringLiteral("position")).toDouble(0.0));
    request.startPaused = desiredState == QStringLiteral("paused");
    request.selectedSubtitleKey = media.value(QStringLiteral("selectedSubtitleKey")).toString();
    request.selectedSubtitleRevision = media.value(QStringLiteral("selectedSubtitleRevision")).toString();
    request.subtitleOffsetMs = media.value(QStringLiteral("subtitleOffsetMs")).toInt(0);
    if (payload.contains(QStringLiteral("subtitleRendererSupported"))) {
        request.subtitleRendererSupported = payload.value(QStringLiteral("subtitleRendererSupported")).toBool(true);
    }
    request.sourceGeneration = payload.value(QStringLiteral("sourceGeneration")).toString();
    request.party = media.value(QStringLiteral("party")).toString();
    emit videoStarted(videoId);
    playerSession_->open(request);
    const QString target = desiredState == QStringLiteral("paused")
        ? QStringLiteral("paused") : QStringLiteral("playing");
    waitForDesiredState(target, 30'000, std::move(done));
}

void EnginePlaybackAdapter::waitForDesiredState(const QString &desiredState, int timeoutMs,
                                                PlaybackAdapterCallback done)
{
    struct WaitState
    {
        bool done = false;
        QTimer *timer = nullptr;
        QList<QMetaObject::Connection> connections;
    };
    auto state = std::make_shared<WaitState>();
    const quint64 generation = operationGeneration_;
    QPointer<EnginePlaybackAdapter> self(this);

    auto finish = [self, state, done = std::move(done), generation](const PlaybackAdapterResult &result) mutable {
        if (state->done) return;
        state->done = true;
        if (state->timer != nullptr) {
            state->timer->stop();
            state->timer->deleteLater();
            state->timer = nullptr;
        }
        const QList<QMetaObject::Connection> connections = state->connections;
        state->connections.clear();
        for (const QMetaObject::Connection &connection : connections) QObject::disconnect(connection);
        if (!self) {
            done(result);
            return;
        }
        if (generation != self->operationGeneration_) {
            PlaybackAdapterResult stale;
            stale.ok = false;
            stale.error = QStringLiteral("The playback operation was superseded.");
            done(stale);
            return;
        }
        done(result);
    };

    std::function<void()> check;
    check = [self, state, desiredState, finish]() mutable {
        if (!self || state->done) return;
        const PlaybackObservation observation = self->observe();
        if (observation.observedState == desiredState) {
            PlaybackAdapterResult result;
            result.ok = true;
            result.observation = observation;
            finish(result);
            return;
        }
        if (self->activeKind_ == QStringLiteral("song") && self->musicEngine_ != nullptr
            && isErrorState(self->musicEngine_->state())) {
            const QString message = self->musicEngine_->errorMessage();
            finish(self->failureResult(message.isEmpty() ? QStringLiteral("The track could not be played.") : message));
            return;
        }
        if (self->activeKind_ == QStringLiteral("video")) {
            if (self->videoEngine_ != nullptr && isErrorState(self->videoEngine_->state())) {
                const QString message = self->videoEngine_->errorMessage();
                finish(self->failureResult(message.isEmpty() ? QStringLiteral("The video could not be played.") : message));
                return;
            }
            if (self->playerSession_ != nullptr && isErrorState(self->playerSession_->state())) {
                const QString message = self->playerSession_->errorMessage();
                finish(self->failureResult(message.isEmpty() ? QStringLiteral("The video could not be played.") : message));
                return;
            }
        }
    };

    auto *timer = new QTimer(this);
    timer->setSingleShot(true);
    state->timer = timer;
    QObject::connect(timer, &QTimer::timeout, this, [finish]() mutable {
        PlaybackAdapterResult result;
        result.ok = false;
        result.rejectionReason = QStringLiteral("unknown");
        result.error = QStringLiteral("Playback did not reach its requested state.");
        finish(result);
    });
    if (musicEngine_ != nullptr) {
        state->connections.append(QObject::connect(musicEngine_, &playback::MusicEngine::stateChanged,
                                                   this, [check]() mutable { check(); }));
    }
    if (videoEngine_ != nullptr) {
        state->connections.append(QObject::connect(videoEngine_, &playback::VideoPlaybackEngine::stateChanged,
                                                   this, [check]() mutable { check(); }));
        state->connections.append(QObject::connect(videoEngine_, &playback::VideoPlaybackEngine::pausedChanged,
                                                   this, [check]() mutable { check(); }));
    }
    if (playerSession_ != nullptr) {
        state->connections.append(QObject::connect(playerSession_, &playback::VideoPlayerSession::stateChanged,
                                                   this, [check]() mutable { check(); }));
    }
    timer->start(std::max(1, timeoutMs));
    check();
}

void EnginePlaybackAdapter::execute(const PlaybackCommand &command, PlaybackAdapterCallback done)
{
    const QString type = command.type;
    if (type == QStringLiteral("observe")) {
        done(currentResult());
        return;
    }
    if (type == QStringLiteral("stop")) {
        stop(std::move(done));
        return;
    }
    if (type == QStringLiteral("pause")) {
        if (activeKind_ == QStringLiteral("song") && musicEngine_ != nullptr) {
            musicEngine_->pause();
        } else if (activeKind_ == QStringLiteral("video") && videoEngine_ != nullptr) {
            videoEngine_->pause();
        } else {
            done(failureResult(QStringLiteral("There is no playback to pause.")));
            return;
        }
        PlaybackAdapterResult result = currentResult();
        if (result.observation.observedState != QStringLiteral("paused")) {
            result.ok = false;
            result.error = QStringLiteral("Playback did not pause.");
        }
        done(result);
        return;
    }
    if (type == QStringLiteral("play")) {
        if (activeKind_ == QStringLiteral("song") && musicEngine_ != nullptr) {
            if (musicEngine_->state() == QStringLiteral("paused")) musicEngine_->resume();
            else if (musicEngine_->state() == QStringLiteral("idle")) musicEngine_->play();
        } else if (activeKind_ == QStringLiteral("video") && videoEngine_ != nullptr) {
            if (videoEngine_->state() == QStringLiteral("paused")) videoEngine_->resume();
        } else {
            done(failureResult(QStringLiteral("There is no playback to resume.")));
            return;
        }
        ++operationGeneration_;
        waitForDesiredState(QStringLiteral("playing"), 15'000, std::move(done));
        return;
    }
    if (type == QStringLiteral("seek")) {
        const double position = std::max(0.0, command.payload.value(QStringLiteral("position")).toDouble(0.0));
        if (activeKind_ == QStringLiteral("song") && musicEngine_ != nullptr) musicEngine_->seek(position);
        else if (activeKind_ == QStringLiteral("video") && videoEngine_ != nullptr) videoEngine_->seek(position);
        PlaybackAdapterResult result = currentResult();
        result.observation.position = position;
        done(result);
        return;
    }
    if (type == QStringLiteral("volume")) {
        const QJsonValue value = command.payload.value(QStringLiteral("volume"));
        if (!value.isDouble() || !std::isfinite(value.toDouble())
            || value.toDouble() < 0.0 || value.toDouble() > 1.0) {
            done(failureResult(QStringLiteral("The destination did not report its volume.")));
            return;
        }
        const double volume = value.toDouble();
        fallbackVolume_ = volume;
        if (musicEngine_ != nullptr) musicEngine_->setVolume(volume);
        if (videoEngine_ != nullptr) videoEngine_->setVolume(volume);
        done(currentResult());
        return;
    }
    if (type == QStringLiteral("subtitle")) {
        if (playerSession_ != nullptr && command.payload.contains(QStringLiteral("selectedSubtitleKey"))) {
            playerSession_->selectSubtitleTrack(command.payload.value(QStringLiteral("selectedSubtitleKey")).toString());
        }
        done(currentResult());
        return;
    }
    if (type == QStringLiteral("queue")) {
        applyQueue(command.payload, std::move(done));
        return;
    }
    if (type == QStringLiteral("start") || type == QStringLiteral("load") || type == QStringLiteral("advance")) {
        const QJsonValue mediaValue = command.payload.value(QStringLiteral("media"));
        if (!mediaValue.isObject()) {
            const QString desired = command.payload.value(QStringLiteral("desiredState")).toString();
            if (desired == QStringLiteral("stopped") || desired == QStringLiteral("paused")) {
                PlaybackAdapterResult result;
                result.ok = true;
                result.observation = observe();
                result.observation.observedState = desired;
                result.observation.position = command.payload.value(QStringLiteral("position")).toDouble(0.0);
                done(result);
                return;
            }
            done(failureResult(QStringLiteral("There is no media to play.")));
            return;
        }
        const QJsonObject payload = command.payload;
        const QString kind = mediaKind(payload);
        const QString desired = payload.value(QStringLiteral("desiredState")).toString(QStringLiteral("playing"));
        if (kind == QStringLiteral("song")) {
            startSong(payload, desired, std::move(done));
            return;
        }
        if (kind == QStringLiteral("video")) {
            startVideo(payload, desired, std::move(done));
            return;
        }
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    done(failureResult(QStringLiteral("This playback command is not supported.")));
}

} // namespace baander::app
