#include "app/playback_adapter.h"

#include "core/api_client.h"
#include "core/playback_authority.h"
#include "core/playback_queue.h"
#include "core/song_lookup.h"
#include "core/video_title.h"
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

QJsonObject videoMedia(const QString &videoId, const QString &titleKind, const QString &titleId)
{
    static const QStringList kinds{QStringLiteral("movie"), QStringLiteral("episode"), QStringLiteral("extra")};
    QJsonObject media{{QStringLiteral("kind"), QStringLiteral("video")}, {QStringLiteral("publicId"), videoId}};
    if (kinds.contains(titleKind) && !titleId.isEmpty()) {
        media.insert(QStringLiteral("viewing"), QJsonObject{{QStringLiteral("titleKind"), titleKind},
                                                            {QStringLiteral("titleId"), titleId}});
    }
    return media;
}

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

void EnginePlaybackAdapter::setCatalog(core::SongLookup *songs, core::ApiClient *api)
{
    songs_ = songs;
    api_ = api;
}

QString EnginePlaybackAdapter::loadedKind() const
{
    if (!localPlayback_) return activeKind_;
    // The session loads preferences and tracks before the engine starts.
    const bool opensVideo = playerSession_ != nullptr && playerSession_->state() == QStringLiteral("loading");
    if (opensVideo || (videoEngine_ != nullptr && videoEngine_->state() != QStringLiteral("idle"))) {
        const bool onlyHere = (playerSession_ != nullptr && playerSession_->playsLocalFile())
                              || (!opensVideo && (videoEngine_->presentationActive() || videoEngine_->isDiscTitle()));
        return onlyHere ? QString() : QStringLiteral("video");
    }
    if (musicEngine_ != nullptr && musicEngine_->state() != QStringLiteral("idle") && !musicEngine_->isRadioActive()) {
        return QStringLiteral("song");
    }
    return {};
}

core::PlaybackContent EnginePlaybackAdapter::content()
{
    core::PlaybackContent result;
    if (!localPlayback_) return result;
    const auto isBusy = [](const QString &state) {
        return state != QStringLiteral("idle") && !isErrorState(state);
    };
    const QString kind = loadedKind();
    result.busy = (kind == QStringLiteral("video") && !isErrorState(videoEngine_->state()))
                  || isBusy(videoEngine_->state()) || isBusy(musicEngine_->state());
    if (kind == QStringLiteral("video")) {
        const bool opens = playerSession_->state() == QStringLiteral("loading");
        result.media = videoMedia(opens ? playerSession_->videoId() : videoEngine_->videoId(),
                                  playerSession_->titleKind(), playerSession_->titleId());
        result.media.insert(QStringLiteral("selectedSubtitleKey"), playerSession_->selectedSubtitleKey());
        result.media.insert(QStringLiteral("subtitleOffsetMs"), videoEngine_->subtitleOffsetMs());
        result.loaded = result.busy;
        return result;
    }
    if (result.busy && kind.isEmpty()) return result;
    const bool loaded = kind == QStringLiteral("song") && musicEngine_->currentIndex() >= 0;
    const QVariantList tracks = queue_->queue();
    const int index = loaded ? musicEngine_->currentIndex() : queue_->currentIndex();
    if (index < 0 || index >= tracks.size()) return result;
    for (const QVariant &track : tracks) result.queue.append(track.toMap().value(QStringLiteral("publicId")).toString());
    result.media = {{QStringLiteral("kind"), QStringLiteral("song")}, {QStringLiteral("publicId"), result.queue.at(index)}};
    result.index = index;
    result.loaded = loaded && result.busy;
    return result;
}

PlaybackObservation EnginePlaybackAdapter::observe()
{
    PlaybackObservation result;
    const QString kind = loadedKind();
    if (kind == QStringLiteral("song") && musicEngine_ != nullptr) {
        const QString state = musicEngine_->state();
        result.position = std::max(0.0, musicEngine_->position());
        if (state == QStringLiteral("playing")) result.observedState = QStringLiteral("playing");
        else if (state == QStringLiteral("paused")) result.observedState = QStringLiteral("paused");
        else if (state == QStringLiteral("loading")) result.observedState = QStringLiteral("unknown");
        else result.observedState = QStringLiteral("stopped");
    } else if (kind == QStringLiteral("video") && videoEngine_ != nullptr) {
        const QString state = videoEngine_->state();
        result.position = std::max(0.0, videoEngine_->position());
        if (localPlayback_ && playerSession_->state() == QStringLiteral("loading")) {
            result.observedState = QStringLiteral("unknown");
        } else if (state == QStringLiteral("playing") && !videoEngine_->paused()) {
            result.observedState = QStringLiteral("playing");
        } else if (state == QStringLiteral("paused") || state == QStringLiteral("ended")) {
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
    const QString kind = loadedKind();
    if (kind == QStringLiteral("song") && musicEngine_ != nullptr) return musicEngine_->volume();
    if (kind == QStringLiteral("video") && videoEngine_ != nullptr) return videoEngine_->volume();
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

PlaybackAdapterResult EnginePlaybackAdapter::failureResult(const QString &message, const QString &reason) const
{
    PlaybackAdapterResult result;
    result.ok = false;
    result.error = message;
    result.rejectionReason = core::normalizedRejectionReason(reason.isEmpty() ? message : reason);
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
    if (localPlayback_) {
        stop([](const PlaybackAdapterResult &) {});
        return;
    }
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
    if (localPlayback_) {
        // What plays here goes on until the start, so nothing is stopped for a transfer that fails.
        if (kind == QStringLiteral("song")) resolveSongs(command.payload, std::move(done));
        else done(currentResult());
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
    if (localPlayback_) {
        const core::PlaybackAuthority::Driver driver(authority_);
        ++operationGeneration_;
        const QString kind = loadedKind();
        if (kind == QStringLiteral("song")) musicEngine_->pause();
        else if (kind == QStringLiteral("video")) videoEngine_->pause();
        done(currentResult());
        return;
    }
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
    if (queue_ != nullptr && !localPlayback_) queue_->clear();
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

QStringList EnginePlaybackAdapter::queueIds(const QJsonObject &payload) const
{
    QStringList ids;
    for (const QJsonValue &value : payload.value(QStringLiteral("queue")).toArray()) ids.append(value.toString());
    // The session keeps an earlier queue when a song is loaded without one.
    const QString songId = payload.value(QStringLiteral("media")).toObject().value(QStringLiteral("publicId")).toString();
    if (!ids.contains(songId)) return {songId};
    return ids;
}

int EnginePlaybackAdapter::queueIndex(const QJsonObject &payload, const QStringList &ids) const
{
    const QString songId = payload.value(QStringLiteral("media")).toObject().value(QStringLiteral("publicId")).toString();
    const int index = payload.value(QStringLiteral("currentTrackIndex")).toInt();
    return ids.value(index) == songId ? index : static_cast<int>(ids.indexOf(songId));
}

void EnginePlaybackAdapter::resolveSongs(const QJsonObject &payload, PlaybackAdapterCallback done)
{
    if (!songs_ || queue_ == nullptr) {
        done(failureResult(QStringLiteral("Playback is unavailable.")));
        return;
    }
    const QStringList ids = queueIds(payload);
    songs_->remember(queue_->queue());
    QPointer<EnginePlaybackAdapter> self(this);
    songs_->resolve(ids, [self, songId = ids.at(queueIndex(payload, ids)), done = std::move(done)](bool ok) {
        if (!self) return;
        if (!ok) {
            done(self->failureResult(QStringLiteral("The queue could not be read.")));
            return;
        }
        const bool available = self->songs_->tracks({songId}).first().toMap().value(QStringLiteral("available"), true).toBool();
        done(available ? self->currentResult() : self->failureResult(QStringLiteral("media_unavailable")));
    });
}

void EnginePlaybackAdapter::startQueuedSong(const QJsonObject &payload, bool paused, PlaybackAdapterCallback done)
{
    const quint64 generation = ++operationGeneration_;
    resolveSongs(payload, [this, generation, payload, paused, done = std::move(done)](const PlaybackAdapterResult &resolved) {
        if (!resolved.ok || generation != operationGeneration_) {
            PlaybackAdapterResult result = resolved;
            if (result.ok) {
                result.ok = false;
                result.error = QStringLiteral("The playback operation was superseded.");
            }
            done(result);
            return;
        }
        const core::PlaybackAuthority::Driver driver(authority_);
        if (videoEngine_->state() != QStringLiteral("idle")) videoEngine_->stop();
        const QStringList ids = queueIds(payload);
        const int index = queueIndex(payload, ids);
        activeKind_ = QStringLiteral("song");
        activeMediaId_ = ids.at(index);
        emit musicStarted(activeMediaId_);
        musicEngine_->startQueue(songs_->tracks(ids), index,
                                 std::max(0.0, payload.value(QStringLiteral("position")).toDouble()), paused);
        waitForDesiredState(paused ? QStringLiteral("paused") : QStringLiteral("playing"), 15'000, done);
    });
}

QVariantList EnginePlaybackAdapter::queueTracksForIds(const QStringList &ids) const
{
    if (localPlayback_) {
        songs_->remember(queue_->queue());
        return songs_->tracks(ids);
    }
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
    if (localPlayback_ && songs_ && !std::ranges::all_of(ids, [this](const QString &id) { return songs_->isKnown(id); })) {
        QPointer<EnginePlaybackAdapter> self(this);
        songs_->resolve(ids, [self, payload, done = std::move(done)](bool ok) {
            if (!self) return;
            if (ok) self->applyQueue(payload, done);
            else done(self->failureResult(QStringLiteral("The queue could not be read.")));
        });
        return;
    }
    const core::PlaybackAuthority::Driver driver(authority_);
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
    const QString songId = payload.value(QStringLiteral("media")).toObject().value(QStringLiteral("publicId")).toString();
    if (songId.isEmpty()) {
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    const bool paused = desiredState == QStringLiteral("paused");
    if (localPlayback_) {
        startQueuedSong(payload, paused, std::move(done));
        return;
    }
    if (videoEngine_ != nullptr && videoEngine_->state() != QStringLiteral("idle")) {
        videoEngine_->stop();
    }
    const QStringList ids = queueIds(payload);
    activeKind_ = QStringLiteral("song");
    activeMediaId_ = songId;
    hasPrepared_ = false;
    preparedPayload_ = QJsonObject();
    ++operationGeneration_;
    musicEngine_->startQueue(queueTracksForIds(ids), queueIndex(payload, ids),
                             std::max(0.0, payload.value(QStringLiteral("position")).toDouble()), paused);
    const QString target = paused ? QStringLiteral("paused") : QStringLiteral("playing");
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
    if (queue_ != nullptr && !localPlayback_) queue_->clear();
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
    const quint64 generation = ++operationGeneration_;
    if (!localPlayback_) {
        openVideo(payload, payload.value(QStringLiteral("title")).toString(), desiredState, std::move(done));
        return;
    }
    QPointer<EnginePlaybackAdapter> self(this);
    core::readVideoTitle(api_, media, [self, generation, payload, desiredState,
                                       done = std::move(done)](const core::VideoTitle &title) {
        if (!self) return;
        if (generation != self->operationGeneration_) {
            done(self->failureResult(QStringLiteral("The playback operation was superseded.")));
            return;
        }
        self->openVideo(payload, title.name.isEmpty() ? QStringLiteral("Video") : title.name, desiredState, done);
    });
}

void EnginePlaybackAdapter::openVideo(const QJsonObject &payload, const QString &title, const QString &desiredState,
                                      PlaybackAdapterCallback done)
{
    const QJsonObject media = payload.value(QStringLiteral("media")).toObject();
    const QString videoId = media.value(QStringLiteral("publicId")).toString();
    playback::VideoPlaybackRequest request;
    request.videoId = videoId;
    const QJsonObject viewing = media.value(QStringLiteral("viewing")).toObject();
    request.titleKind = viewing.value(QStringLiteral("titleKind")).toString();
    request.titleId = viewing.value(QStringLiteral("titleId")).toString();
    if (request.titleKind.isEmpty()) request.titleKind = QStringLiteral("movie");
    if (request.titleId.isEmpty()) request.titleId = videoId;
    request.title = title;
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
            finish(self->failureResult(message.isEmpty() ? QStringLiteral("The track could not be played.") : message,
                                       self->musicEngine_->errorReason()));
            return;
        }
        if (self->activeKind_ == QStringLiteral("video")) {
            if (self->videoEngine_ != nullptr && isErrorState(self->videoEngine_->state())) {
                const QString message = self->videoEngine_->errorMessage();
                finish(self->failureResult(message.isEmpty() ? QStringLiteral("The video could not be played.") : message,
                                           self->videoEngine_->errorReason()));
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
    const core::PlaybackAuthority::Driver driver(authority_);
    const QString type = command.type;
    const QString kind = loadedKind();
    if (type == QStringLiteral("observe")) {
        done(currentResult());
        return;
    }
    if (type == QStringLiteral("stop")) {
        stop(std::move(done));
        return;
    }
    if (type == QStringLiteral("pause")) {
        if (kind == QStringLiteral("song") && musicEngine_ != nullptr) {
            musicEngine_->pause();
        } else if (kind == QStringLiteral("video") && videoEngine_ != nullptr) {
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
        if (kind.isEmpty() && localPlayback_ && !mediaKind(command.payload).isEmpty()) {
            // Stopped here since, so there is nothing to resume.
            if (mediaKind(command.payload) == QStringLiteral("song")) startSong(command.payload, QStringLiteral("playing"), std::move(done));
            else startVideo(command.payload, QStringLiteral("playing"), std::move(done));
            return;
        }
        if (kind == QStringLiteral("song") && musicEngine_ != nullptr) {
            if (musicEngine_->state() == QStringLiteral("paused")) musicEngine_->resume();
            else if (musicEngine_->state() == QStringLiteral("idle")) musicEngine_->play();
        } else if (kind == QStringLiteral("video") && videoEngine_ != nullptr) {
            if (videoEngine_->state() == QStringLiteral("paused")) videoEngine_->resume();
        } else {
            done(failureResult(QStringLiteral("There is no playback to resume.")));
            return;
        }
        activeKind_ = kind;
        ++operationGeneration_;
        waitForDesiredState(QStringLiteral("playing"), 15'000, std::move(done));
        return;
    }
    if (type == QStringLiteral("seek")) {
        const double position = std::max(0.0, command.payload.value(QStringLiteral("position")).toDouble(0.0));
        if (kind == QStringLiteral("song") && musicEngine_ != nullptr) musicEngine_->seek(position);
        else if (kind == QStringLiteral("video") && videoEngine_ != nullptr) videoEngine_->seek(position);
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
        const QJsonObject media = command.payload.value(QStringLiteral("media")).toObject();
        const QString key = media.value(QStringLiteral("selectedSubtitleKey")).toString();
        const bool remember = command.payload.value(QStringLiteral("persistSubtitlePreference")).toBool(true);
        if (playerSession_ == nullptr || key.isEmpty()
            || (key != playerSession_->selectedSubtitleKey() && !playerSession_->selectSubtitleTrack(key, remember))) {
            done(failureResult(QStringLiteral("The selected subtitle is unavailable.")));
            return;
        }
        // The server leaves the offset out at zero.
        playerSession_->setSubtitleOffset(media.value(QStringLiteral("subtitleOffsetMs")).toInt());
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
        const QString requested = mediaKind(payload);
        const QString desired = payload.value(QStringLiteral("desiredState")).toString(QStringLiteral("playing"));
        if (requested == QStringLiteral("song")) {
            startSong(payload, desired, std::move(done));
            return;
        }
        if (requested == QStringLiteral("video")) {
            startVideo(payload, desired, std::move(done));
            return;
        }
        done(failureResult(QStringLiteral("media_unavailable")));
        return;
    }
    done(failureResult(QStringLiteral("This playback command is not supported.")));
}

} // namespace baander::app
