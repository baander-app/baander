#pragma once

#include "core/bridge/convert.h"
#include "core/bridge/qt_installation_lock.h"
#include "core/bridge/qt_storage.h"
#include "core/playback_adapter.h"
#include "core/playback_authority.h"
#include "core/song_lookup.h"

#include "baander/client/base/scope.h"
#include "baander/client/playback/recovery_store.h"
#include "baander/client/playback/session_client.h"

#include <QObject>
#include <QString>
#include <QVariantList>

#include <functional>
#include <memory>

namespace baander::core {

class ApiClient;
class LiveSocket;

using PlaybackSessionTimings = client::PlaybackSessionTimings;

/**
 * The client core's PlaybackSessionClient in Qt's types and on the app's loop: the desktop account's
 * part in its server-held playback session.
 */
class PlaybackSessionClient : public QObject
{
    Q_OBJECT
    /** This device is registered as a destination of the signed-in account. */
    Q_PROPERTY(bool connected READ isConnected NOTIFY changed)
    /** Available destinations: `incarnationId`, `name`, `kind`, `local`, `active`, `compatible`. */
    Q_PROPERTY(QVariantList destinations READ destinations NOTIFY changed)
    /** Another device holds the session's playback, so the player shows and controls that one. */
    Q_PROPERTY(bool remote READ isRemote NOTIFY changed)
    Q_PROPERTY(QString activeName READ activeName NOTIFY changed)
    /** `song`, `video` or empty: what the other device plays. */
    Q_PROPERTY(QString remoteKind READ remoteKind NOTIFY changed)
    /** The title of a video on the other device; a song is the current track of the queue. */
    Q_PROPERTY(QString videoTitle READ videoTitle NOTIFY changed)
    Q_PROPERTY(bool playing READ isPlaying NOTIFY changed)
    Q_PROPERTY(double position READ position NOTIFY positionChanged)
    Q_PROPERTY(double duration READ duration NOTIFY changed)
    /** The other device's volume, or -1 while it reports none. */
    Q_PROPERTY(double volume READ volume NOTIFY changed)
    /** `preparing`, `quiescing`, `starting`, `uncertain`, or empty without an open transfer. */
    Q_PROPERTY(QString transferState READ transferState NOTIFY changed)
    /** The destination of an uncertain transfer has gone. */
    Q_PROPERTY(bool transferTargetGone READ transferTargetGone NOTIFY changed)
    /** The device that held playback is gone and has not confirmed that it stopped. */
    Q_PROPERTY(bool unconfirmed READ isUnconfirmed NOTIFY changed)
    /** The listener may end the hold of a device that is gone. */
    Q_PROPERTY(bool overridable READ isOverridable NOTIFY changed)
    /** The session holds paused playback that no device runs and this one could take. */
    Q_PROPERTY(bool resumable READ isResumable NOTIFY changed)
    /** A request of the listener is on its way, or a transfer is open. */
    Q_PROPERTY(bool busy READ isBusy NOTIFY changed)
    /** Why the last request failed; the next one clears it. */
    Q_PROPERTY(QString message READ message NOTIFY changed)
    Q_PROPERTY(QString recoveryMessage READ recoveryMessage NOTIFY changed)
    /** The recovery of earlier local playback got no answer and can be tried again. */
    Q_PROPERTY(bool recoveryRetryable READ isRecoveryRetryable NOTIFY changed)

public:
    /** Everything but the timings has to outlive the client. The directory holds the desktop's private entries. */
    PlaybackSessionClient(PlaybackAuthority *authority, client::PlaybackAdapter &player, SongLookup *songs,
                          const QString &directory, const PlaybackSessionTimings &timings = {},
                          QObject *parent = nullptr);
    PlaybackSessionClient(PlaybackAuthority *authority, PlaybackAdapter *player, SongLookup *songs,
                          const QString &directory, const PlaybackSessionTimings &timings = {},
                          QObject *parent = nullptr);

    client::PlaybackSessionClient &coreSession() { return session_; }

    /**
     * Joins the account's session on its API client and live socket, until one of the two is destroyed.
     * Without an API client, account or socket it leaves the session.
     */
    void attach(ApiClient *api, const QString &account, LiveSocket *socket);
    /** Reports that playback here has ended and leaves the session. */
    void leave(std::function<void()> done = {}) { session_.leave(std::move(done)); }
    void handleSessionEnded() { session_.handleSessionEnded(); }

    void localPlaybackChanged() { session_.localPlaybackChanged(); }
    void localPositionChanged() { session_.localPositionChanged(); }

    QString endpointId() const { return toQt(session_.endpointId()); }
    bool isConnected() const { return session_.isConnected(); }
    QVariantList destinations() const;
    bool isRemote() const { return session_.isRemote(); }
    QString activeName() const { return toQt(session_.activeName()); }
    QString remoteKind() const { return toQt(session_.remoteKind()); }
    QString videoTitle() const { return toQt(session_.videoTitle()); }
    /** The picture of a video on the other device; empty until it is known and without one. */
    QString videoArtworkUrl() const { return toQt(session_.videoArtworkUrl()); }
    bool isPlaying() const { return session_.isPlaying(); }
    double position() const { return session_.position(); }
    double duration() const { return session_.duration(); }
    double volume() const { return session_.volume().value_or(-1); }
    QString transferState() const { return toQt(session_.transferState()); }
    bool transferTargetGone() const { return session_.transferTargetGone(); }
    bool isUnconfirmed() const { return session_.isUnconfirmed(); }
    bool isOverridable() const { return session_.isOverridable(); }
    bool isResumable() const { return session_.isResumable(); }
    bool isBusy() const { return session_.isBusy(); }
    QString message() const { return toQt(session_.message()); }
    QString recoveryMessage() const { return toQt(session_.recoveryMessage()); }
    bool isRecoveryRetryable() const { return session_.isRecoveryRetryable(); }

    /** Moves playback to a destination. What is loaded here goes on until that one is ready. */
    Q_INVOKABLE void transferTo(const QString &incarnationId) { session_.transferTo(toCore(incarnationId)); }
    /** Moves playback here, from another device or from a session that no device runs. */
    Q_INVOKABLE void playHere() { session_.playHere(); }
    /** Asks an uncertain destination to stop. */
    Q_INVOKABLE void checkDestination() { session_.checkDestination(); }
    /** Ends the hold of a device that is gone, and starts what was just refused because of it. */
    Q_INVOKABLE void playHereAnyway() { session_.playHereAnyway(); }
    Q_INVOKABLE void retryRecovery() { session_.retryRecovery(); }

signals:
    void changed();
    void positionChanged();
    /** A request of the listener failed. */
    void failed(const QString &message);
    /** Show this queue: it is the one another device plays. */
    void mirrorRequested(const QVariantList &tracks, int index, bool playing);
    /** The shown queue is this device's own again: the shown one, or the one it had before. */
    void mirrorEnded(bool keepQueue);
    /** Another device plays now, so what is loaded here has to go. */
    void releaseRequested();
    /** Play this here; it was refused while another device held playback. */
    void playRequested(const baander::core::PlaybackIntent &intent);

private:
    PlaybackSessionClient(std::unique_ptr<CorePlaybackAdapter> own, client::PlaybackAdapter *player,
                          PlaybackAuthority *authority, SongLookup *songs, const QString &directory,
                          const PlaybackSessionTimings &timings, QObject *parent);

    /** A player with Qt's types. */
    const std::unique_ptr<CorePlaybackAdapter> player_;
    QtPrivateStorage storage_;
    QtLog log_;
    QtInstallationLock lock_;
    const QString deviceId_;
    client::RecoveryStore store_;
    client::PlaybackSessionClient session_;
    /** Receives the end of the attached objects. */
    std::unique_ptr<QObject> attached_;
    client::Scope scope_;
};

} // namespace baander::core

Q_DECLARE_METATYPE(baander::core::PlaybackIntent)
