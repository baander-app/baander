#include "core/device_identity.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"
#include "core/bridge/qt_storage.h"

#include "baander/client/auth/device_identity.h"

namespace baander::core {

DeviceIdentity::DeviceIdentity(const QString &directory)
{
    QtPrivateStorage storage(directory);
    QtLog log;
    id_ = toQt(client::deviceId(storage, appLoop(), log));
}

} // namespace baander::core
