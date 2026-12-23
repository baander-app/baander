#include "core/pin_service.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

namespace baander::core {

PinService::PinService(PinStore &pins, DeviceFlow &flow, QObject *parent)
    : QObject(parent)
    , pins_(pins)
    , service_(appLoop(), pins.core(), flow.core())
{
    scope_.connect(service_.approvalStarted, [this](const std::string &memberId) { emit clearPinApprovalStarted(toQt(memberId)); });
    scope_.connect(service_.approvalFinished, [this](const std::string &memberId, const std::optional<client::Failure> &failure) {
        emit clearPinApprovalFinished(toQt(memberId), !failure, failure ? toQt(failure->message) : QString());
    });
}

} // namespace baander::core
