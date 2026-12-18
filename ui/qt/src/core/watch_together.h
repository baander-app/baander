#pragma once

#include "core/member_store.h"
#include "core/send_arbitrator.h"

#include <QObject>
#include <QString>
#include <QStringList>

namespace baander::core {

/**
 * The household's watching-together group. It implements the SendArbitrator seam so group
 * members' sends play at once, a group sender becomes the starter, and an accepted send from
 * outside ends the group. It also owns the credited-member rule: movies and episodes credit
 * every member, while music credits only the member whose item started playing.
 *
 * The starter cannot leave the group while playback is active; ending the whole group stays
 * possible so an accepted send from another member can stop the starter's item and switch.
 */
class WatchTogether : public QObject, public WatchTogetherState
{
    Q_OBJECT
    Q_PROPERTY(bool watchingTogether READ isWatchingTogether NOTIFY watchingTogetherChanged)
    Q_PROPERTY(QStringList memberIds READ memberIds NOTIFY membersChanged)
    Q_PROPERTY(QString starterId READ starterId NOTIFY starterChanged)
    Q_PROPERTY(bool playbackActive READ playbackActive WRITE setPlaybackActive NOTIFY playbackActiveChanged)
    Q_PROPERTY(QString lastError READ lastError NOTIFY lastErrorChanged)

public:
    explicit WatchTogether(MemberStore &store, QObject *parent = nullptr);

    bool isWatchingTogether() const override { return watchingTogether_; }
    QStringList memberIds() const override { return memberIds_; }
    QString starterId() const override { return starterId_; }
    void setStarter(const QString &memberId) override;
    void endWatchingTogether() override;

    /**
     * Starts a group with the members in toggle order. The first toggled member is the starter
     * unless starterId names another selected member.
     */
    Q_INVOKABLE bool start(const QStringList &memberIds, const QString &starterId = {});
    /** Removes one member; refuses to remove the starter while playback is active. */
    Q_INVOKABLE bool leaveMember(const QString &memberId);
    Q_INVOKABLE bool memberCanLeave(const QString &memberId) const;

    /** Members credited for a media kind: all for movies and episodes, only the starter for music. */
    Q_INVOKABLE QStringList creditedMemberIds(const QString &mediaKind) const;
    static bool isGroupMediaKind(const QString &mediaKind);

    bool playbackActive() const { return playbackActive_; }
    void setPlaybackActive(bool active);
    Q_INVOKABLE void setPlaying(bool playing) { setPlaybackActive(playing); }

    QString lastError() const { return lastError_; }

signals:
    void watchingTogetherChanged();
    void membersChanged();
    void starterChanged();
    void playbackActiveChanged();
    void lastErrorChanged();
    void leaveRejected(const QString &memberId);

private:
    void pruneMembers();
    void setLastError(const QString &error);

    MemberStore &store_;
    bool watchingTogether_ = false;
    QStringList memberIds_;
    QString starterId_;
    bool playbackActive_ = false;
    QString lastError_;
};

} // namespace baander::core
