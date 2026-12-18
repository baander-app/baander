#pragma once

#include "core/member_live_sessions.h"
#include "core/member_store.h"

#include <QObject>
#include <QString>

#include <functional>
#include <optional>

namespace baander::core {

/**
 * The member currently listening on the box. Switching to another member releases the previous
 * member's live session through MemberLiveSessions (stop acknowledgement, close report and a
 * fresh endpoint incarnation), so nothing the previous member started stays playing on the box.
 */
class ActiveMember : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString memberId READ memberId NOTIFY activeMemberChanged)
    Q_PROPERTY(QString displayName READ displayName NOTIFY activeMemberChanged)
    Q_PROPERTY(bool hasActiveMember READ hasActiveMember NOTIFY activeMemberChanged)

public:
    using DoneCallback = std::function<void(bool ok, const QString &error)>;

    ActiveMember(MemberStore &store, MemberLiveSessions *sessions = nullptr, QObject *parent = nullptr);

    QString memberId() const { return memberId_; }
    QString displayName() const;
    bool hasActiveMember() const { return !memberId_.isEmpty(); }
    std::optional<Member> member() const;

    void setSessions(MemberLiveSessions *sessions) { sessions_ = sessions; }

    void switchTo(const QString &memberId, DoneCallback callback = {});
    void clear();

signals:
    void activeMemberChanged();

private:
    void activate(const QString &memberId);

    MemberStore &store_;
    MemberLiveSessions *sessions_ = nullptr;
    QString memberId_;
};

} // namespace baander::core
