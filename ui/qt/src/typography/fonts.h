#pragma once

#include <QString>
#include <QStringList>

namespace baander::typography {

/** Family names the bundled variable fonts provide after registration. */
QStringList bundledFontFamilies();

/** Whether the bundled font resource holds the given file name. */
bool bundledFontResourceExists(const QString &fileName);

/**
 * Registers the bundled Geist and Noto variable fonts with QFontDatabase from the
 * application resources. Call after QGuiApplication exists and before QML loads so
 * text resolves in the bundled faces instead of relying on system fonts.
 */
bool registerBundledFonts(QString *errorMessage = nullptr);

} // namespace baander::typography
