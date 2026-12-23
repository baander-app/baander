#include "baander/client/app/app_client.h"

namespace baander::client {

AppDevice appDeviceOf(const Json &described)
{
    AppDevice device;
    device.name = described["name"].string(device.name);
    device.kind = described["kind"].string(device.kind);
    device.music = destinationCapabilitiesOf(described["music"]);
    device.video = destinationCapabilitiesOf(described["video"]);
    return device;
}

} // namespace baander::client
