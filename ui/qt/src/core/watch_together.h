#pragma once

#include "core/member_store.h"
#include "core/send_arbitrator.h"

#include "baander/client/members/watch_together.h"

#include <QObject>
#include <QString>
#include <QStringList>

namespace baander::core {

/** The client core's WatchTogether in Qt's types, and the SendArbitrator's view of it. */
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

    client::WatchTogether &coreGroup() { return group_; }

    bool isWatchingTogether() const override { return group_.isActive(); }
    QStringList memberIds() const override;
    QString starterId() const override;
    void setStarter(const QString &memberId) override;
    void endWatchingTogether() override { group_.end(); }

    /** The first member is the starter unless starterId names another selected one. */
    Q_INVOKABLE bool start(const QStringList &memberIds, const QString &starterId = {});
    /** Refuses to remove the starter while something plays. */
    Q_INVOKABLE bool leaveMember(const QString &memberId);
    Q_INVOKABLE bool memberCanLeave(const QString &memberId) const;
    Q_INVOKABLE QStringList creditedMemberIds(const QString &mediaKind) const;

    bool playbackActive() const { return group_.isPlaying(); }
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
    /** False, with the reason in lastError(), when the group refused. */
    bool accept(const std::expected<void, std::string> &result);
    void setLastError(const QString &error);

    client::WatchTogether group_;
    /** What watchingTogetherChanged() was last emitted for. */
    bool watching_ = false;
    QString lastError_;
    client::Scope scope_;
};

} // namespace baander::core
