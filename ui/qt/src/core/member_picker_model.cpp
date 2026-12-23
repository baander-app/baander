#include "core/member_picker_model.h"

#include "core/bridge/convert.h"

#include <QVariantMap>

namespace baander::core {

MemberPickerModel::MemberPickerModel(MemberStore &store, PinStore &pins, ActiveMember *active, QObject *parent)
    : QObject(parent)
    , picker_(store.core(), pins.core(), active->core())
{
    scope_.connect(picker_.changed, [this] { emit entriesChanged(); });
}

QVariantList MemberPickerModel::entries() const
{
    QVariantList entries;
    for (const client::PickerEntry &entry : picker_.entries()) {
        entries.append(QVariantMap{
            {QStringLiteral("id"), toQt(entry.member.id)},
            {QStringLiteral("displayName"), toQt(entry.member.displayName)},
            {QStringLiteral("avatar"), toQt(entry.member.avatar)},
            {QStringLiteral("needsApproval"), entry.member.needsApproval},
            {QStringLiteral("hasPin"), entry.hasPin},
            {QStringLiteral("isActive"), entry.isActive},
            {QStringLiteral("lockedForSeconds"), static_cast<int>(entry.lockedFor.count())},
        });
    }
    return entries;
}

MemberPickerModel::PickAction MemberPickerModel::actionFor(const QString &memberId) const
{
    return picker_.actionFor(toCore(memberId));
}

} // namespace baander::core
