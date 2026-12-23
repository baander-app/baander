#pragma once

#include "core/bridge/member_done.h"
#include "core/member_live_sessions.h"
#include "core/member_store.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/active_member.h"

#include <QObject>
#include <QString>

namespace baander::core {

/** The client core's ActiveMember in Qt's types. */
class ActiveMember : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString memberId READ memberId NOTIFY activeMemberChanged)
    Q_PROPERTY(QString displayName READ displayName NOTIFY activeMemberChanged)
    Q_PROPERTY(bool hasActiveMember READ hasActiveMember NOTIFY activeMemberChanged)

public:
    using DoneCallback = MemberDone;

    ActiveMember(MemberStore &store, MemberLiveSessions *sessions = nullptr, QObject *parent = nullptr);

    client::ActiveMember &core() { return active_; }

    QString memberId() const;
    QString displayName() const;
    bool hasActiveMember() const { return !active_.id().empty(); }

    /** The callback comes during this call when nobody has to be released. */
    void switchTo(const QString &memberId, DoneCallback callback = {});

signals:
    void activeMemberChanged();

private:
    client::ActiveMember active_;
    client::Scope scope_;
};

} // namespace baander::core
