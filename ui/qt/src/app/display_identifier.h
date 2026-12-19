#pragma once

#include <QString>

class QScreen;

namespace baander::app {

/**
 * Returns the backend display identifier for a Qt screen: the kscreen-doctor output
 * name on Linux, the Win32 device name on Windows, or a `cg:<CGDirectDisplayID>` key on
 * macOS where CoreGraphics identifies displays by numeric ID rather than a name.
 */
QString displayIdForScreen(const QScreen *screen);

} // namespace baander::app
