#pragma once

#include "core/active_member.h"
#include "core/member_store.h"
#include "core/pin_store.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/member_picker.h"

#include <QObject>
#include <QString>
#include <QVariantList>

namespace baander::core {

/** The client core's MemberPicker as a list for QML. */
class MemberPickerModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QVariantList entries READ entries NOTIFY entriesChanged)

public:
    using PickAction = client::PickAction;

    MemberPickerModel(MemberStore &store, PinStore &pins, ActiveMember *active, QObject *parent = nullptr);

    QVariantList entries() const;
    PickAction actionFor(const QString &memberId) const;

signals:
    void entriesChanged();

private:
    client::MemberPicker picker_;
    client::Scope scope_;
};

} // namespace baander::core
