#include "baander/client/auth/device_identity.h"

#include "baander/client/base/text.h"
#include "baander/client/base/uuid.h"

namespace baander::client {

std::string deviceId(Storage &storage, Loop &loop, Log &log)
{
    constexpr std::string_view kEntry = "device-id";
    if (const auto stored = storage.read(kEntry); stored && *stored) {
        const std::string id = lowered(trimmed(**stored));
        if (isUuid(id)) return id;
    }
    std::string id = loop.uuid();
    if (const auto written = storage.write(kEntry, id); !written) log.warning("Could not save the device ID: " + written.error());
    return id;
}

} // namespace baander::client
