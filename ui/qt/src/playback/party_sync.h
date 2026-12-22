#pragma once

#include "core/party_client.h"
#include "core/playback_authority.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QTimer>
#include <QVariantMap>

#include <functional>
#include <optional>

namespace baander::playback {

enum class PartyMediaKind { Song, Video };

/** What a player does next to keep to the party's position. */
struct PartySyncDecision
{
    enum class Action { None, Nudge, Seek };

    Action action = Action::None;
    /** The player's position minus the party's: positive when ahead. */
    double drift = 0;
    double speed = 1;
};

/**
 * Where the party's media is at `serverNow`, both in milliseconds since the epoch. mpv's position is
 * the one being heard, so the target needs no allowance for the audio output's delay.
 */
double partyTargetPosition(double anchorPosition, double anchorInstant, bool playing, double serverNow);

/**
 * Leaves a small drift alone, closes a larger one with a small change of speed and one beyond that with
 * a seek. `seekNow` seeks whatever the drift, as after joining or the start of an item.
 */
PartySyncDecision decidePartySync(PartyMediaKind kind, double position, double target, bool seekNow = false);

/** A party item as the player needs it. */
struct PartyMedia
{
    QString party;
    PartyMediaKind kind = PartyMediaKind::Song;
    QString mediaId;
    QString title;
    QString subtitle;
    double duration = 0;
};

struct PartyPlayerState
{
    enum class Load { None, Loading, Loaded, Failed };

    Load load = Load::None;
    /** Why the load failed: the server's message and its refusal code. */
    QString error;
    QString refusal;
    bool paused = true;
    /** The media has played to its end, which is where `position` stands. */
    bool ended = false;
    /** A seek has not reached its position yet. */
    bool settling = false;
    /** The media should play but waits for data. */
    bool buffering = false;
    double position = 0;
};

/** The players of this device while they play for a party. */
class PartyPlayer : public QObject
{
    Q_OBJECT

public:
    using QObject::QObject;

    /** Pauses what the listener plays, on whichever device. Runs before the party takes playback. */
    virtual void silence() = 0;
    /** Loads the item paused at `position`; state() leaves `Loading` when it is ready or has failed. */
    virtual void load(const PartyMedia &media, double position) = 0;
    virtual void play() = 0;
    virtual void pause() = 0;
    /** Keeps playing or paused. Media that has ended is loaded again. */
    virtual void seek(double position) = 0;
    virtual void setSpeed(double speed) = 0;
    virtual void setVolume(double volume) = 0;
    /** Ends the party's playback and puts the listener's own back as silence() found it, paused. */
    virtual void release() = 0;
    virtual PartyPlayerState state() const = 0;

signals:
    /** Something in state() other than the running position changed. */
    void changed();
};

/**
 * Plays the followed party on this device while it is the one that plays for the member. It keeps the
 * media at the party's position, reports this device to the party, and takes PlaybackAuthority as
 * `Party`: the listener's play, pause, seek and skip become commands to the party, or a step out for a
 * member without control. While the party plays on another device, or on none, only the start of
 * something else is held here, until the listener says whether it may end their part in the party.
 */
class PartyPlayback : public QObject
{
    Q_OBJECT
    /** The party connection is open; the last known state stays while it reconnects. */
    Q_PROPERTY(bool connected READ isConnected NOTIFY changed)
    /** The party the account takes part in; empty for none. */
    Q_PROPERTY(QString sessionId READ sessionId NOTIFY changed)
    /** That party as `GET /api/party/sessions/{id}` describes it, kept current; empty until it is read. */
    Q_PROPERTY(QVariantMap party READ party NOTIFY changed)
    /**
     * `idle` without a party, `standby` while no device plays it for the member, `elsewhere` while
     * another one does, `following` while this one does, and `stepped-out` from it on this device.
     */
    Q_PROPERTY(QString mode READ modeName NOTIFY changed)
    /** The party has this device's players: `following` or `stepped-out`. */
    Q_PROPERTY(bool playsHere READ playsHere NOTIFY changed)
    /** The member may play, pause, seek and skip for everybody. */
    Q_PROPERTY(bool hasControl READ hasControl NOTIFY changed)
    /**
     * What the listener wanted to start instead, held until resolvePendingStart(): `title`, `kind`
     * (`song`, `video` or empty) and `addable`, whether the party could play it. Empty for nothing.
     */
    Q_PROPERTY(QVariantMap pendingStart READ pendingStart NOTIFY pendingStartChanged)

public:
    enum class Mode { Idle, Standby, Elsewhere, Following, SteppedOut };

    struct Timing
    {
        int syncMs = 250;
        int reportMs = 2000;
        /** How long a failed load waits before it is tried again. */
        int retryMs = 5000;
    };

    /** `deviceId` names this device to the party, as it does to the playback session. */
    PartyPlayback(core::PartyClient *client, PartyPlayer *player, core::PlaybackAuthority *authority,
                  const QString &deviceId, QObject *parent = nullptr);
    ~PartyPlayback() override;

    void setTiming(const Timing &timing);
    /** Milliseconds on a steady clock; the party clock's by default. */
    void setNow(std::function<qint64()> now) { now_ = std::move(now); }

    bool isConnected() const { return client_->isConnected(); }
    QString sessionId() const { return client_->sessionId(); }
    QVariantMap party() const { return client_->state().toVariantMap(); }
    Mode mode() const { return mode_; }
    QString modeName() const;
    bool playsHere() const { return mode_ == Mode::Following || mode_ == Mode::SteppedOut; }
    bool hasControl() const;
    /** The picture of what the party plays here, which its members may read without access to the title itself. */
    QString artworkPath() const;
    QVariantMap pendingStart() const;

    /** Follows a party the account has just joined or started. */
    Q_INVOKABLE void follow(const QString &sessionId) { client_->follow(sessionId); }
    /** Follows that party and plays it on this device. */
    Q_INVOKABLE void enter(const QString &sessionId);
    /** Makes this device the one that plays for the member. False without a connection. */
    Q_INVOKABLE bool playHere();
    /** Steps out of the party on this device, which pauses here and lets the party go on. */
    Q_INVOKABLE void stepOut();
    /** Goes to the party's position and follows it again. */
    Q_INVOKABLE void backToParty();
    Q_INVOKABLE void leave();
    /** `leave` leaves the party and starts what was held, `add` gives it to the party, `cancel` drops it. */
    Q_INVOKABLE void resolvePendingStart(const QString &choice);
    /** Loads an item that failed again now. */
    Q_INVOKABLE void retry();

    /** One step of the sync loop, and the report when one is due. */
    void tick();

signals:
    void changed();
    void pendingStartChanged();
    /** Something to tell the listener; `kind` is `info` or `error`. */
    void message(const QString &text, const QString &kind);
    /** The party was left for this, so it can start now. */
    void playRequested(const baander::core::PlaybackIntent &intent);
    /** What the server tells this account about a party, such as `removed`, `party_ended` or `join_request`. */
    void noticeReceived(const QString &sessionId, const QString &notice);
    /** Somebody joined or left the followed party; `action` is `join` or `leave`. */
    void memberEvent(const QString &userId, const QString &action, const QString &reason);
    /** The party turned a request of this account down. */
    void refused(const QString &reason, const QString &message);

private:
    struct Taken
    {
        QString party;
        PartyMediaKind kind = PartyMediaKind::Song;
    };

    void evaluate();
    void setMode(Mode mode);
    void take(const QJsonObject &party);
    void release();
    void step();
    void load(const QJsonObject &item, double position);
    void loadFailed(const QString &itemId, const PartyPlayerState &player);
    void seek(double position, bool play);
    void reportDue();
    std::optional<double> targetPosition() const;
    /** Whether the party dealt with what the listener asked of playback. */
    bool route(const core::PlaybackIntent &intent);
    void play();
    void pause();
    void seekFor(double position);
    void skip();
    void holdStart(const core::PlaybackIntent &intent);
    void dropPendingStart();
    void addToParty(const core::PlaybackIntent &intent);

    core::PartyClient *client_;
    PartyPlayer *player_;
    core::PlaybackAuthority *authority_;
    const QString deviceId_;
    std::function<qint64()> now_ = core::continuousMilliseconds;
    Timing timing_;
    QTimer timer_;
    Mode mode_ = Mode::Idle;
    std::optional<Taken> taken_;
    /** A step out or back asked for here, which the party's state does not show yet. */
    std::optional<Mode> localStep_;
    /** The next step seeks, whatever the drift. */
    bool seekNow_ = true;

    QString requestedItem_;
    QString loadedItem_;
    /** When the failed item may be loaded again. */
    std::optional<qint64> retryAt_;
    /** The item whose failure the listener was told about. */
    QString failedItem_;
    /** Other members hold all of the party's streams. */
    bool noStream_ = false;

    std::optional<qint64> seekStartedAt_;
    /** How far ahead a seek of playing media aims: the time the last one took, in seconds. */
    double seekLead_;

    std::optional<qint64> reportedAt_;
    QString reportedItem_;
    std::optional<core::PlaybackIntent> pendingStart_;
};

} // namespace baander::playback
