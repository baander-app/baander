#pragma once

#include "core/device_flow.h"
#include "core/pin_store.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/pin_service.h"

#include <QObject>
#include <QString>

namespace baander::core {

/** The client core's PinService in Qt's types. */
class PinService : public QObject
{
    Q_OBJECT

public:
    PinService(PinStore &pins, DeviceFlow &flow, QObject *parent = nullptr);

    client::PinService &core() { return service_; }

    PinStore::Result checkPin(const QString &memberId, const QString &pin) { return pins_.verifyPin(memberId, pin); }

    void cancelClearPin() { service_.cancel(); }
    bool isApprovingClear() const { return !service_.awaited().empty(); }

signals:
    void clearPinApprovalStarted(const QString &memberId);
    void clearPinApprovalFinished(const QString &memberId, bool ok, const QString &error);

private:
    PinStore &pins_;
    client::PinService service_;
    client::Scope scope_;
};

} // namespace baander::core
