#pragma once

#include <QLatin1StringView>

namespace baander::core {

/** The fixed public ID and scopes of Bånder's built-in TV device client. */
inline constexpr QLatin1StringView kTvDeviceClientId("baander_tv_device_001");
inline constexpr QLatin1StringView kTvDeviceScopes("profile library playlist preferences live");

} // namespace baander::core
