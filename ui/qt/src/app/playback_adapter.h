#pragma once

#include "core/playback_adapter.h"

#include <QJsonObject>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QStringList>
#include <QVariantList>
#include <QVariantMap>

#include <memory>
#include <optional>

namespace baander::core {
class ApiClient;
class PlaybackAuthority;
class PlaybackQueue;
class SongLookup;
}

namespace baander::playback {
class MusicEngine;
class VideoPlaybackEngine;
class VideoPlayerSession;
}

namespace baander::app {

/** A video as playback media; it names the title only when the session knows such titles. */
QJsonObject videoMedia(const QString &videoId, const QString &titleKind, const QString &titleId);

/**
 * The real player behind a playback endpoint. It maps the server's song commands onto the
 * PlaybackQueue and MusicEngine, and video commands onto the VideoPlayerSession and
 * VideoPlaybackEngine, so remote sends drive the same engines the local screens use.
 *
 * With local playback, which the desktop uses, the listener starts most of what plays, so the
 * adapter reports what the engines have loaded rather than what it started. It then continues a
 * song where the other device left it, pauses what moves away so a failed transfer loses nothing,
 * and leaves the queue in place when playback stops.
 */
class EnginePlaybackAdapter : public QObject, public core::PlaybackAdapter
{
    Q_OBJECT

public:
    EnginePlaybackAdapter(core::PlaybackQueue *queue, playback::MusicEngine *musicEngine,
                          playback::VideoPlaybackEngine *videoEngine,
                          playback::VideoPlayerSession *playerSession, QObject *parent = nullptr);
    ~EnginePlaybackAdapter() override;

    void setLocalPlayback(bool local) { localPlayback_ = local; }
    /** Marks what a command does to the engines as the owner's, not the listener's. */
    void setAuthority(core::PlaybackAuthority *authority) { authority_ = authority; }
    /** Names the songs and videos that arrive with local playback. */
    void setCatalog(core::SongLookup *songs, core::ApiClient *api);

    void prepare(const core::PlaybackCommand &command, core::PlaybackAdapterCallback done) override;
    void quiesce(core::PlaybackAdapterCallback done) override;
    void execute(const core::PlaybackCommand &command, core::PlaybackAdapterCallback done) override;
    void stop(core::PlaybackAdapterCallback done) override;
    core::PlaybackObservation observe() override;
    core::PlaybackContent content() override;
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
    void startQueuedSong(const QJsonObject &payload, bool paused, core::PlaybackAdapterCallback done);
    void openVideo(const QJsonObject &payload, const QString &title, const QString &desiredState,
                   core::PlaybackAdapterCallback done);
    /** Reads the queue's unknown songs; the result fails when the current one cannot play. */
    void resolveSongs(const QJsonObject &payload, core::PlaybackAdapterCallback done);
    /** `song`, `video`, or empty when the engines are idle or play what no other device could. */
    QString loadedKind() const;
    void applyQueue(const QJsonObject &payload, core::PlaybackAdapterCallback done);
    void waitForDesiredState(const QString &desiredState, int timeoutMs, core::PlaybackAdapterCallback done);
    core::PlaybackAdapterResult currentResult() const;
    /** `reason` is the rejection code; without one the message may be it. */
    core::PlaybackAdapterResult failureResult(const QString &message, const QString &reason = {}) const;
    double currentVolume() const;
    QString mediaKind(const QJsonObject &payload) const;
    QStringList queueIds(const QJsonObject &payload) const;
    int queueIndex(const QJsonObject &payload, const QStringList &ids) const;
    QVariantList queueTracksForIds(const QStringList &ids) const;
    static bool isErrorState(const QString &state);

    core::PlaybackQueue *queue_ = nullptr;
    playback::MusicEngine *musicEngine_ = nullptr;
    playback::VideoPlaybackEngine *videoEngine_ = nullptr;
    playback::VideoPlayerSession *playerSession_ = nullptr;
    QPointer<core::PlaybackAuthority> authority_;
    QPointer<core::SongLookup> songs_;
    QPointer<core::ApiClient> api_;
    bool localPlayback_ = false;

    QString activeKind_;
    QString activeMediaId_;
    QJsonObject preparedPayload_;
    bool hasPrepared_ = false;
    double fallbackVolume_ = 1.0;
    quint64 operationGeneration_ = 0;
};

} // namespace baander::app
