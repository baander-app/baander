#pragma once

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * Whether the theme follows the light or dark setting of the system. `choice` is what a person chose on this device.
 * Without one it follows while the account has the dark mood, because the server also answers "dark" for an account
 * that has never chosen. `accountMood` is empty until an account has been read.
 */
bool followsSystemTheme(std::optional<bool> choice, std::string_view accountMood);

/** The mood to show. A system set to light gets the mood of the account if that is a light one, and "balanced" if not. */
std::string shownMood(bool followsSystem, std::string_view accountMood, bool systemIsLight);

} // namespace baander::client
