#include "core/pin_service.h"

namespace baander::core {

PinService::PinService(PinStore &pins, DeviceFlow &flow, QObject *parent)
    : QObject(parent)
    , pins_(pins)
    , flow_(flow)
{
    connect(&flow_, &DeviceFlow::memberSignedIn, this, &PinService::onMemberSignedIn);
    connect(&flow_, &DeviceFlow::failed, this, [this](const QString &message) {
        if (!pendingMemberId_.isEmpty()) finishClear(false, message);
    });
    connect(&flow_, &DeviceFlow::subjectMismatch, this,
            [this](const QString &, const QString &, const QString &) {
                if (!pendingMemberId_.isEmpty()) {
                    finishClear(false, QStringLiteral("A different account approved the sign-in."));
                }
            });
}

PinStore::Result PinService::checkPin(const QString &memberId, const QString &pin)
{
    return pins_.verifyPin(memberId, pin);
}

PinStore::Result PinService::setPin(const QString &memberId, const QString &newPin)
{
    return pins_.setPin(memberId, newPin);
}

PinStore::Result PinService::changePin(const QString &memberId, const QString &currentPin, const QString &newPin)
{
    return pins_.changePin(memberId, currentPin, newPin);
}

void PinService::requestClearPin(const QString &memberId, const QString &deviceName, DoneCallback callback)
{
    if (!pendingMemberId_.isEmpty()) {
        if (callback) callback(false, QStringLiteral("Another PIN approval is already in progress."));
        return;
    }
    if (!pins_.hasPin(memberId)) {
        if (callback) callback(false, QStringLiteral("This member has no PIN to clear."));
        return;
    }
    pendingMemberId_ = memberId;
    pendingCallback_ = std::move(callback);
    emit clearPinApprovalStarted(memberId);
    flow_.startReapproval(memberId, deviceName);
}

void PinService::cancelClearPin()
{
    if (pendingMemberId_.isEmpty()) return;
    flow_.cancel();
    finishClear(false, QStringLiteral("The PIN clear approval was cancelled."));
}

void PinService::onMemberSignedIn(const QString &memberId)
{
    if (pendingMemberId_.isEmpty()) return;
    if (memberId != pendingMemberId_) {
        finishClear(false, QStringLiteral("A different member signed in."));
        return;
    }
    finishClear(true, QString());
}

void PinService::finishClear(bool ok, const QString &error)
{
    if (pendingMemberId_.isEmpty()) return;
    const QString memberId = pendingMemberId_;
    const DoneCallback callback = std::move(pendingCallback_);
    pendingMemberId_.clear();
    pendingCallback_ = {};
    QString resultError = error;
    if (ok) {
        QString eraseError;
        if (!pins_.erasePin(memberId, &eraseError)) {
            ok = false;
            resultError = eraseError;
        }
    }
    emit clearPinApprovalFinished(memberId, ok, resultError);
    if (callback) callback(ok, resultError);
}

} // namespace baander::core
