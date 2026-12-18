#pragma once

#include "core/device_flow.h"
#include "core/pin_store.h"

#include <QObject>
#include <QString>

#include <functional>

namespace baander::core {

/**
 * Member PIN actions around PinStore. Verifying and changing use the local hash; clearing a
 * member's PIN first requires the member to approve the box again from their phone through
 * the existing device re-approval flow.
 */
class PinService : public QObject
{
    Q_OBJECT

public:
    using DoneCallback = std::function<void(bool ok, const QString &error)>;

    PinService(PinStore &pins, DeviceFlow &flow, QObject *parent = nullptr);

    PinStore &pins() const { return pins_; }
    DeviceFlow &deviceFlow() const { return flow_; }

    PinStore::Result checkPin(const QString &memberId, const QString &pin);
    PinStore::Result setPin(const QString &memberId, const QString &newPin);
    PinStore::Result changePin(const QString &memberId, const QString &currentPin, const QString &newPin);

    void requestClearPin(const QString &memberId, const QString &deviceName = {}, DoneCallback callback = {});
    void cancelClearPin();
    bool isApprovingClear() const { return !pendingMemberId_.isEmpty(); }
    QString approvingMemberId() const { return pendingMemberId_; }

signals:
    void clearPinApprovalStarted(const QString &memberId);
    void clearPinApprovalFinished(const QString &memberId, bool ok, const QString &error);

private:
    void onMemberSignedIn(const QString &memberId);
    void finishClear(bool ok, const QString &error);

    PinStore &pins_;
    DeviceFlow &flow_;
    QString pendingMemberId_;
    DoneCallback pendingCallback_;
};

} // namespace baander::core
