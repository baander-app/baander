#pragma once

#include "core/bridge/convert.h"
#include "core/party_client.h"
#include "core/playback_authority.h"

#include "baander/client/base/scope.h"
#include "baander/client/party/party_playback.h"

#include <QObject>
#include <QString>
#include <QVariantMap>

namespace baander::playback {

/** The client core's PartyPlayback, and the party it follows, for QML and the app. */
class PartyPlayback : public QObject
{
    Q_OBJECT
    /** The party connection is open; the last known state stays while it reconnects. */
    Q_PROPERTY(bool connected READ isConnected NOTIFY changed)
    /** The party the account takes part in; empty for none. */
    Q_PROPERTY(QString sessionId READ sessionId NOTIFY changed)
    /** That party as the server describes it, kept current; empty until it is read. */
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
    using Mode = client::PartyMode;

    /** `deviceId` names this device to the party, as it does to the playback session. The others have to outlive this. */
    PartyPlayback(core::PartyClient *client, client::PartyPlayer &player, core::PlaybackAuthority *authority,
                  const QString &deviceId, QObject *parent = nullptr);

    client::PartyPlayback &corePlayback() { return playback_; }

    bool isConnected() const { return client_.isConnected(); }
    QString sessionId() const { return core::toQt(client_.sessionId()); }
    QVariantMap party() const { return party_; }
    Mode mode() const { return playback_.mode(); }
    QString modeName() const { return core::toQt(client::partyModeName(mode())); }
    bool playsHere() const { return playback_.playsHere(); }
    bool hasControl() const { return client_.hasControl(); }
    /** The picture of what the party plays here, which its members may read without access to the title itself. */
    QString artworkPath() const { return core::toQt(playback_.artworkPath()); }
    QVariantMap pendingStart() const;

    /** Follows a party the account has just joined or started. */
    Q_INVOKABLE void follow(const QString &sessionId) { client_.follow(core::toCore(sessionId)); }
    /** Follows that party and plays it on this device. */
    Q_INVOKABLE void enter(const QString &sessionId) { playback_.enter(core::toCore(sessionId)); }
    /** Makes this device the one that plays for the member. False without a connection. */
    Q_INVOKABLE bool playHere() { return playback_.playHere(); }
    /** Steps out of the party on this device, which pauses here and lets the party go on. */
    Q_INVOKABLE void stepOut() { playback_.stepOut(); }
    /** Goes to the party's position and follows it again. */
    Q_INVOKABLE void backToParty() { playback_.backToParty(); }
    Q_INVOKABLE void leave() { playback_.leave(); }
    /** `leave` leaves the party and starts what was held, `add` gives it to the party, `cancel` drops it. */
    Q_INVOKABLE void resolvePendingStart(const QString &choice);
    /** Loads an item that failed again now. */
    Q_INVOKABLE void retry() { playback_.retry(); }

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
    client::PartyClient &client_;
    client::PartyPlayback playback_;
    QVariantMap party_;
    client::Scope scope_;
};

} // namespace baander::playback
