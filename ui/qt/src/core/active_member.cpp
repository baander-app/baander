#include "core/active_member.h"

#include <QPointer>

namespace baander::core {

ActiveMember::ActiveMember(MemberStore &store, MemberLiveSessions *sessions, QObject *parent)
    : QObject(parent)
    , store_(store)
    , sessions_(sessions)
{
    connect(&store_, &MemberStore::membersChanged, this, [this] {
        if (memberId_.isEmpty()) return;
        if (!store_.find(memberId_)) clear();
    });
}

QString ActiveMember::displayName() const
{
    const auto current = member();
    if (!current) return {};
    return current->displayName.isEmpty() ? current->id : current->displayName;
}

std::optional<Member> ActiveMember::member() const
{
    if (memberId_.isEmpty()) return std::nullopt;
    return store_.find(memberId_);
}

void ActiveMember::switchTo(const QString &memberId, DoneCallback callback)
{
    const auto target = store_.find(memberId);
    if (!target) {
        if (callback) callback(false, QStringLiteral("The member entry does not exist."));
        return;
    }
    if (target->needsApproval) {
        if (callback) callback(false, QStringLiteral("This member needs to approve the box again."));
        return;
    }
    if (memberId_ == memberId) {
        if (callback) callback(true, QString());
        return;
    }
    if (memberId_.isEmpty() || sessions_ == nullptr || sessions_->session(memberId_) == nullptr) {
        activate(memberId);
        if (callback) callback(true, QString());
        return;
    }

    const QString previous = memberId_;
    QPointer<ActiveMember> self(this);
    sessions_->leaveMember(previous, [self, memberId, callback](bool ok, const QString &error) {
        if (!self) {
            if (callback) callback(false, error);
            return;
        }
        if (!ok) {
            if (callback) callback(false, error);
            return;
        }
        const auto target = self->store_.find(memberId);
        if (!target) {
            if (callback) callback(false, QStringLiteral("The member entry no longer exists."));
            return;
        }
        if (target->needsApproval) {
            if (callback) callback(false, QStringLiteral("This member needs to approve the box again."));
            return;
        }
        self->activate(memberId);
        if (callback) callback(true, QString());
    });
}

void ActiveMember::clear()
{
    if (memberId_.isEmpty()) return;
    memberId_.clear();
    emit activeMemberChanged();
}

void ActiveMember::activate(const QString &memberId)
{
    if (memberId_ == memberId) return;
    memberId_ = memberId;
    emit activeMemberChanged();
}

} // namespace baander::core
