#include "core/member_picker_model.h"

#include <QVariantMap>

namespace baander::core {

MemberPickerModel::MemberPickerModel(MemberStore &store, PinStore &pins, ActiveMember *active, QObject *parent)
    : QObject(parent)
    , store_(store)
    , pins_(pins)
    , active_(active)
{
    connect(&store_, &MemberStore::membersChanged, this, &MemberPickerModel::entriesChanged);
    connect(&pins_, &PinStore::pinChanged, this, [this](const QString &) { emit entriesChanged(); });
    if (active_ != nullptr) {
        connect(active_, &ActiveMember::activeMemberChanged, this, &MemberPickerModel::entriesChanged);
    }
}

QVariantList MemberPickerModel::entries() const
{
    QVariantList result;
    const QList<Member> members = store_.members();
    for (const Member &member : members) {
        QVariantMap entry;
        entry.insert(QStringLiteral("id"), member.id);
        entry.insert(QStringLiteral("displayName"), member.displayName);
        entry.insert(QStringLiteral("avatar"), member.avatar);
        entry.insert(QStringLiteral("needsApproval"), member.needsApproval);
        entry.insert(QStringLiteral("hasPin"), pins_.hasPin(member.id));
        entry.insert(QStringLiteral("isActive"), active_ != nullptr && active_->memberId() == member.id);
        int lockedSeconds = 0;
        pins_.isLocked(member.id, &lockedSeconds);
        entry.insert(QStringLiteral("lockedForSeconds"), lockedSeconds);
        result.append(entry);
    }
    return result;
}

MemberPickerModel::PickAction MemberPickerModel::actionFor(const QString &memberId) const
{
    const auto member = store_.find(memberId);
    if (!member) return PickAction::Missing;
    if (member->needsApproval) return PickAction::ApproveAgain;
    if (pins_.hasPin(memberId)) return PickAction::AskPin;
    return PickAction::Select;
}

} // namespace baander::core
