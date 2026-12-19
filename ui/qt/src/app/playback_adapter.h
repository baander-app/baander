#pragma once

#include "core/playback_adapter.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QVariantList>
#include <QVariantMap>

#include <memory>
#include <optional>

namespace baander::core {
class PlaybackQueue;
}

namespace baander::playback {
class MusicEngine;
class VideoPlaybackEngine;
class VideoPlayerSession;
}

namespace baander::app {

/**
 * The TV's real player behind a member's playback endpoint. It maps the server's song commands
 * onto the member's PlaybackQueue and MusicEngine, and video commands onto the VideoPlayerSession
 * and VideoPlaybackEngine, so remote sends drive the same engines the local screens use.
 */
class EnginePlaybackAdapter : public QObject, public core::PlaybackAdapter
{
    Q_OBJECT

public:
    EnginePlaybackAdapter(core::PlaybackQueue *queue, playback::MusicEngine *musicEngine,
                          playback::VideoPlaybackEngine *videoEngine,
                          playback::VideoPlayerSession *playerSession, QObject *parent = nullptr);
    ~EnginePlaybackAdapter() override;

    void prepare(const core::PlaybackCommand &command, core::PlaybackAdapterCallback done) override;
    void quiesce(core::PlaybackAdapterCallback done) override;
    void execute(const core::PlaybackCommand &command, core::PlaybackAdapterCallback done) override;
    void stop(core::PlaybackAdapterCallback done) override;
    core::PlaybackObservation observe() override;
    void dropPreparation() override;
    void silenceLostPlayback() override;

    QString activeKind() const { return activeKind_; }
    QString activeMediaId() const { return activeMediaId_; }

signals:
    void musicStarted(const QString &songId);
    void videoStarted(const QString &videoId);
    void stopped();

private:
    void startSong(const QJsonObject &payload, const QString &desiredState, core::PlaybackAdapterCallback done);
    void startVideo(const QJsonObject &payload, const QString &desiredState, core::PlaybackAdapterCallback done);
    void applyQueue(const QJsonObject &payload, core::PlaybackAdapterCallback done);
    void waitForDesiredState(const QString &desiredState, int timeoutMs, core::PlaybackAdapterCallback done);
    core::PlaybackAdapterResult currentResult() const;
    core::PlaybackAdapterResult failureResult(const QString &message) const;
    double currentVolume() const;
    QString mediaKind(const QJsonObject &payload) const;
    QVariantList queueTracks(const QJsonObject &payload) const;
    QVariantList queueTracksForIds(const QStringList &ids) const;
    static bool isErrorState(const QString &state);

    core::PlaybackQueue *queue_ = nullptr;
    playback::MusicEngine *musicEngine_ = nullptr;
    playback::VideoPlaybackEngine *videoEngine_ = nullptr;
    playback::VideoPlayerSession *playerSession_ = nullptr;

    QString activeKind_;
    QString activeMediaId_;
    QJsonObject preparedPayload_;
    bool hasPrepared_ = false;
    double fallbackVolume_ = 1.0;
    quint64 operationGeneration_ = 0;
};

} // namespace baander::app
