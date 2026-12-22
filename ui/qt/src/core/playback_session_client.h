#pragma once

#include "core/api_client.h"
#include "core/playback_adapter.h"
#include "core/playback_authority.h"
#include "core/playback_endpoint_client.h"
#include "core/playback_recovery_store.h"
#include "core/song_lookup.h"

#include <QDateTime>
#include <QElapsedTimer>
#include <QJsonObject>
#include <QList>
#include <QObject>
#include <QPointer>
#include <QString>
#include <QTimer>
#include <QVariantList>

#include <functional>
#include <memory>
#include <optional>

namespace baander::core {

class LiveSocket;

struct PlaybackSessionTimings
{
    /** How soon an unanswered request is repeated. */
    int retryMs = 1000;
    /** How often the outcome of an accepted request is asked for while no snapshot brings it. */
    int pollMs = 5000;
    /** How long a control may stay without an outcome; the server gives a step twenty seconds. */
    int controlMs = 30000;
    /** The same for a transfer, which may wait two minutes for somebody at the destination. */
    int transferMs = 180000;
    /** Collects the changes of one engine action into one publication. */
    int publishMs = 50;
    int checkpointMs = 10000;
};

/**
 * The desktop account's part in its server-held playback session. It makes this installation a
 * destination of the account, tells the session what plays here, sends playback to another
 * destination and takes it back, and releases playback that a crash left behind.
 *
 * The server's clock is what a destination last reported; `position` runs on from there between
 * two reports. An acknowledgement proves one step of one command by one registration. A transfer
 * is `uncertain` when the destination was told to start and never answered: it may be playing, so
 * nothing here plays until it has confirmed silence or the listener overrides its hold.
 *
 * While another device holds the session this client takes PlaybackAuthority as `Remote`: the
 * listener's intents become control requests, and the queue of the session is announced through
 * `mirrorRequested`. Local playback starts at once and is published afterwards, so a slow or
 * missing server never delays it.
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
    PlaybackSessionClient(PlaybackAuthority *authority, PlaybackAdapter *player, SongLookup *songs,
                          const QString &directory, const PlaybackSessionTimings &timings = {},
                          QObject *parent = nullptr);
    ~PlaybackSessionClient() override;

    /**
     * Joins the account's session on its API client and live socket; the same arguments again
     * change nothing. Without an API client, account or socket it leaves the session.
     */
    void attach(ApiClient *api, const QString &account, LiveSocket *socket);
    /** Reports that playback here has ended and leaves the session. */
    void leave(std::function<void()> done = {});
    /** The account's live session ended without the socket reporting it. */
    void handleSessionEnded();

    /** The engines changed what they play, or whether they do. */
    void localPlaybackChanged();
    void localPositionChanged();

    bool isConnected() const { return endpoint_.isRegistered(); }
    QVariantList destinations() const;
    bool isRemote() const { return remote_; }
    QString activeName() const;
    QString remoteKind() const;
    QString videoTitle() const { return videoTitle_; }
    /** The picture of a video on the other device; empty until it is known and without one. */
    QString videoArtworkUrl() const { return videoArtworkUrl_; }
    bool isPlaying() const;
    double position() const;
    double duration() const;
    double volume() const;
    QString transferState() const;
    bool transferTargetGone() const;
    bool isUnconfirmed() const;
    bool isOverridable() const;
    bool isResumable() const;
    bool isBusy() const;
    QString message() const { return message_; }
    QString recoveryMessage() const;
    bool isRecoveryRetryable() const { return recovery_ == Recovery::Retryable; }

    /** Moves playback to a destination. What is loaded here goes on until that one is ready. */
    Q_INVOKABLE void transferTo(const QString &incarnationId);
    /** Moves playback here, from another device or from a session that no device runs. */
    Q_INVOKABLE void playHere();
    /** Asks an uncertain destination to stop. */
    Q_INVOKABLE void checkDestination();
    /** Ends the hold of a device that is gone, and starts what was just refused because of it. */
    Q_INVOKABLE void playHereAnyway();
    Q_INVOKABLE void retryRecovery();

    PlaybackEndpointClient &endpoint() { return endpoint_; }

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
    class Player;
    friend class Player;

    enum class Recovery { None, Waiting, Running, Recovered, Refused, Expired, Retryable };

    struct Operation
    {
        enum class Kind { Control, Transfer, Reconcile, Override };

        Kind kind = Kind::Control;
        /** The request states what already happens here, so its commands ask nothing of the engines. */
        bool publication = false;
        /** Nobody waits for it: a failure is only logged. */
        bool silent = false;
        /** Builds the request from the current session; an empty one means there is nothing to ask. */
        std::function<QJsonObject()> body;
        std::function<void(bool ok)> done;
        QString action;
    };

    struct Running
    {
        Operation operation;
        QJsonObject body;
        QElapsedTimer since;
        int rebuilds = 0;
        bool requesting = false;
    };

    // Session state, read from the last snapshot.
    QJsonObject snapshot() const { return endpoint_.snapshot(); }
    QString activeIncarnation() const;
    QString ownIncarnation() const { return endpoint_.endpoint().incarnationId; }
    QJsonObject transfer() const;
    QJsonObject destination(const QString &incarnationId) const;
    bool activeIsOurs() const;
    bool activeIsOther() const;
    /** Whether the session names the same media, queue and queue position. */
    bool sessionHolds(const PlaybackContent &content) const;

    /** What this device plays of the account's own; the media of a party that leads here is not. */
    PlaybackContent content() const;

    void handleSnapshot();
    void handleRegistered();
    void handleSocketClosed();
    void updateOwner();
    void updateClock();
    void updateVideoTitle();
    void showMirror(bool force);

    // The listener's intents while another device has playback.
    void control(const PlaybackIntent &intent);
    QJsonObject controlBody(const PlaybackIntent &intent) const;
    void refuse(const PlaybackIntent &intent, const QString &message);
    void fail(const QString &message);

    // What plays here, told to the session.
    void publish();
    /** Makes this device the session's runner for what is loaded here. */
    void publishStart(bool silent, std::function<void()> then = {});
    void enqueuePublication(const QJsonObject &body);
    bool wasJustRefused(const QJsonObject &body) const;
    QJsonObject loadBody(const PlaybackContent &content) const;
    bool isPublication(const PlaybackCommand &command) const;

    void enqueue(Operation operation);
    void startNext();
    void post();
    void handleAnswer(const ApiResponse &response);
    /** Builds the request again when the session has moved on, which is what most conflicts mean. */
    void rebuildAfterConflict(const QString &message);
    void finish(bool ok, const QString &message = {});
    void pollRunning();
    /** An empty target is this device. */
    void enqueueTransfer(const QString &incarnationId, bool silent);

    void startRecovery();
    void finishRecovery(Recovery outcome);
    void saveRecord();
    void reset();

    PlaybackAuthority *authority_;
    PlaybackAdapter *engines_;
    SongLookup *songs_;
    PlaybackSessionTimings timings_;
    QString deviceId_;
    PlaybackRecoveryStore store_;
    std::unique_ptr<Player> player_;
    PlaybackEndpointClient endpoint_;

    QPointer<ApiClient> api_;
    QPointer<LiveSocket> socket_;
    QString account_;
    /** Counts the sessions joined, so an answer for an earlier one is dropped. */
    quint64 generation_ = 0;

    QList<Operation> operations_;
    std::optional<Running> running_;
    QTimer retryTimer_;
    QTimer publishTimer_;
    /** The last publication the server refused; the same one waits before it is tried again. */
    QJsonObject refusedPublication_;
    QElapsedTimer refusedAt_;

    bool remote_ = false;
    /** The authority is this client's: another device plays, or a transfer away from here is open. */
    bool holding_ = false;
    /** What the engines play is, or was, the session's own playback. */
    bool sessionPlaysHere_ = false;
    bool releasing_ = false;
    bool mirroring_ = false;
    QStringList mirroredQueue_;
    int mirroredIndex_ = -1;
    bool mirroredPlaying_ = false;
    QString message_;
    std::optional<PlaybackIntent> remembered_;
    QDateTime rememberedAt_;

    QJsonObject clockSource_;
    double clockPosition_ = 0;
    QElapsedTimer clock_;
    QTimer clockTimer_;
    std::optional<double> pendingVolume_;

    QJsonObject videoMedia_;
    QString videoTitle_;
    QString videoArtworkUrl_;
    double videoDuration_ = 0;

    double reportedPosition_ = 0;
    QElapsedTimer reportedAt_;
    double lastPosition_ = 0;

    Recovery recovery_ = Recovery::None;
    QJsonObject recoveryRecord_;
    int recoveryAttempts_ = 0;
    /** The endpoint may register: no earlier playback waits for its recovery. */
    bool endpointAttached_ = false;
    QTimer recoveryTimer_;
    QElapsedTimer savedAt_;
    int savedRevision_ = -1;
};

} // namespace baander::core

Q_DECLARE_METATYPE(baander::core::PlaybackIntent)
