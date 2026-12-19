#include "typography/fonts.h"

#include <QFile>
#include <QFontDatabase>

namespace baander::typography {

namespace {

struct BundledFont
{
    const char *fileName;
    const char *family;
};

constexpr BundledFont kBundledFonts[] = {
    { "Geist.woff2", "Geist" },
    { "GeistMono.woff2", "Geist Mono" },
    { "NotoSans.woff2", "Noto Sans" },
    { "NotoSansMono.woff2", "Noto Sans Mono" },
    { "NotoSansThai.woff2", "Noto Sans Thai" },
    { "NotoSansMyanmar.woff2", "Noto Sans Myanmar" },
    // CJK families are registered in the default fallback order from the UI stack.
    { "NotoSansSC.woff2", "Noto Sans SC" },
    { "NotoSansTC.woff2", "Noto Sans TC" },
    { "NotoSansJP.woff2", "Noto Sans JP" },
    { "NotoSansKR.woff2", "Noto Sans KR" },
};

QString resourcePath(const char *fileName)
{
    return QStringLiteral(":/baander/fonts/") + QLatin1String(fileName);
}

bool fontsRegistered = false;
QStringList registrationErrors;

} // namespace

QStringList bundledFontFamilies()
{
    QStringList families;
    for (const BundledFont &font : kBundledFonts) {
        families.append(QString::fromLatin1(font.family));
    }
    return families;
}

bool bundledFontResourceExists(const QString &fileName)
{
    return QFile::exists(QStringLiteral(":/baander/fonts/") + fileName);
}

bool registerBundledFonts(QString *errorMessage)
{
    if (!fontsRegistered) {
        fontsRegistered = true;
        for (const BundledFont &font : kBundledFonts) {
            const QString path = resourcePath(font.fileName);
            const int id = QFontDatabase::addApplicationFont(path);
            if (id < 0) {
                registrationErrors.append(QStringLiteral("Could not load bundled font %1").arg(path));
                continue;
            }
            const QStringList families = QFontDatabase::applicationFontFamilies(id);
            if (!families.contains(QLatin1String(font.family))) {
                registrationErrors.append(QStringLiteral("Bundled font %1 did not provide %2")
                                              .arg(path, QString::fromLatin1(font.family)));
            }
        }
    }
    if (!registrationErrors.isEmpty()) {
        if (errorMessage != nullptr) {
            *errorMessage = registrationErrors.join(QLatin1Char('\n'));
        }
        return false;
    }
    return true;
}

} // namespace baander::typography
