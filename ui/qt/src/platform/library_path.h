#pragma once

#include <QByteArray>

namespace baander::platform {

/** `folders` without those of `own`, both as in `LD_LIBRARY_PATH`. */
QByteArray withoutFolders(const QByteArray &folders, const QByteArray &own);

/**
 * Takes the folders of the media libraries, which the launcher names in `BAANDER_QT_MEDIA_PATH`, out of `LD_LIBRARY_PATH`. The
 * dynamic linker has read it by then, so this process keeps them. The programs that it starts would load Bånder's FFmpeg in the
 * place of the system's, and the process of the browser view for books ends over that.
 */
void keepLibrariesToThisProcess();

} // namespace baander::platform
