#pragma once

#include "core/active_member.h"
#include "core/member_store.h"
#include "core/pin_store.h"

#include <QObject>
#include <QString>
#include <QVariantList>

namespace baander::core {

/**
 * The who's-listening picker entries: members with their avatar, approval-again mark, PIN
 * presence, lock state and active mark. It follows the member store, the PIN store and the
 * active member.
 */
class MemberPickerModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QVariantList entries READ entries NOTIFY entriesChanged)

public:
    enum class PickAction {
        Select,
        AskPin,
        ApproveAgain,
        Missing,
    };
    Q_ENUM(PickAction)

    MemberPickerModel(MemberStore &store, PinStore &pins, ActiveMember *active = nullptr,
                      QObject *parent = nullptr);

    QVariantList entries() const;
    PickAction actionFor(const QString &memberId) const;

signals:
    void entriesChanged();

private:
    MemberStore &store_;
    PinStore &pins_;
    ActiveMember *active_ = nullptr;
};

} // namespace baander::core
