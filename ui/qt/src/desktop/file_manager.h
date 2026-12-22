#pragma once

#include <QString>

namespace baander::desktop {

/**
 * Shows a file in the system's file manager: selected in its folder where the platform can
 * (org.freedesktop.FileManager1 on Linux, Finder, Explorer), else by opening the folder.
 */
void showInFileManager(const QString &path);

} // namespace baander::desktop
