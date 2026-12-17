#pragma once

#include <QStringView>

namespace baander::core::identity {

/** Names the desktop file and every window's Wayland app id, mpv's video window included. */
inline constexpr QStringView appId = u"app.baander";
inline constexpr QStringView displayName = u"Bånder";
/** Names the application's data and configuration directories. */
inline constexpr QStringView applicationName = u"baander";

void apply();

} // namespace baander::core::identity
