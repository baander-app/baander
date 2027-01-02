#include "typography/fonts.h"

#include <QDebug>
#include <QFile>
#include <QFontDatabase>
#include <QLibrary>

#include <algorithm>
#include <atomic>
#include <iterator>
#include <memory>
#include <span>
#include <string_view>
#include <type_traits>
#include <utility>

namespace baander::typography {

namespace {

struct BundledFont
{
    const char *fileName;
    const char *family;
};

constexpr BundledFont kLatin[] = {
    { "Geist.woff2", "Geist" },
    { "GeistMono.woff2", "Geist Mono" },
};

constexpr BundledFont kSmallScripts[] = {
    { "NotoSans.woff2", "Noto Sans" },
    { "NotoSansMono.woff2", "Noto Sans Mono" },
    { "NotoSansThai.woff2", "Noto Sans Thai" },
    { "NotoSansMyanmar.woff2", "Noto Sans Myanmar" },
};

/** In the default fallback order from the UI stack. */
constexpr BundledFont kEastAsian[] = {
    { "NotoSansSC.woff2", "Noto Sans SC" },
    { "NotoSansTC.woff2", "Noto Sans TC" },
    { "NotoSansJP.woff2", "Noto Sans JP" },
    { "NotoSansKR.woff2", "Noto Sans KR" },
};

/** Those of running text. */
std::vector<BundledFont> textFonts()
{
    std::vector<BundledFont> fonts;
    for (const std::span<const BundledFont> some : { std::span<const BundledFont>(kLatin), std::span<const BundledFont>(kSmallScripts),
                                                     std::span<const BundledFont>(kEastAsian) }) {
        std::ranges::copy_if(some, std::back_inserter(fonts), [](const BundledFont &font) { return !std::string_view(font.family).ends_with("Mono"); });
    }
    return fonts;
}

QString resourcePath(const QString &fileName)
{
    return QStringLiteral(":/baander/fonts/") + fileName;
}

/**
 * The part of FreeType that unpacks a font. Qt loads the library anyway on Linux and, as MSYS2 builds it, on Windows, and
 * its headers are not needed for this. macOS unpacks the fonts itself.
 */
struct FreeType
{
    int (*init)(void **library) = nullptr;
    int (*done)(void *library) = nullptr;
    int (*openFace)(void *library, const uchar *data, long size, long index, void **face) = nullptr;
    int (*closeFace)(void *face) = nullptr;
    int (*loadTable)(void *face, unsigned long tag, long offset, uchar *buffer, unsigned long *length) = nullptr;

    FreeType()
    {
#ifndef Q_OS_MACOS
#ifdef Q_OS_WIN
        QLibrary library(QStringLiteral("libfreetype-6"));
#else
        QLibrary library(QStringLiteral("freetype"), 6);
#endif
        const auto resolve = [&library](auto &function, const char *name) {
            function = reinterpret_cast<std::remove_reference_t<decltype(function)>>(library.resolve(name));
        };
        resolve(init, "FT_Init_FreeType");
        resolve(done, "FT_Done_FreeType");
        resolve(openFace, "FT_New_Memory_Face");
        resolve(closeFace, "FT_Done_Face");
        resolve(loadTable, "FT_Load_Sfnt_Table");
#endif
    }

    bool isThere() const { return init && done && openFace && closeFace && loadTable; }
};

/** The table 0 is the whole file, as FreeType has it after unpacking. */
QByteArray wholeFile(const FreeType &freeType, void *face)
{
    unsigned long size = 0;
    if (freeType.loadTable(face, 0, 0, nullptr, &size) != 0) return {};
    QByteArray file(static_cast<qsizetype>(size), Qt::Uninitialized);
    if (freeType.loadTable(face, 0, 0, reinterpret_cast<uchar *>(file.data()), &size) != 0) return {};
    return file;
}

QByteArray unpackResource(const BundledFont &font)
{
    QFile file(resourcePath(QString::fromLatin1(font.fileName)));
    return file.open(QIODevice::ReadOnly) ? unpackedFont(file.readAll()) : QByteArray();
}

std::vector<std::future<QByteArray>> unpackAll(std::span<const BundledFont> fonts)
{
    std::vector<std::future<QByteArray>> files;
    for (const BundledFont &font : fonts) {
        files.push_back(std::async(std::launch::async, [&font] { return unpackResource(font); }));
    }
    return files;
}

/** The sentence for a font that Qt does not take, or an empty text. */
QString add(const BundledFont &font, const QByteArray &file)
{
    const QString name = QString::fromLatin1(font.fileName);
    const int id = file.isEmpty() ? -1 : QFontDatabase::addApplicationFontFromData(file);
    if (id < 0) return QStringLiteral("Could not load bundled font %1").arg(name);
    const QString family = QString::fromLatin1(font.family);
    if (QFontDatabase::applicationFontFamilies(id).contains(family)) return {};
    return QStringLiteral("Bundled font %1 did not provide %2").arg(name, family);
}

QStringList addAll(std::span<const BundledFont> fonts, std::vector<std::future<QByteArray>> files)
{
    QStringList errors;
    for (std::size_t i = 0; i < files.size(); ++i) errors.append(add(fonts[i], files[i].get()));
    errors.removeAll(QString());
    return errors;
}

void warn(const QStringList &errors)
{
    for (const QString &error : errors) qWarning().noquote() << error;
}

} // namespace

QStringList bundledFontFamilies()
{
    QStringList families;
    for (const std::span<const BundledFont> fonts : { std::span<const BundledFont>(kLatin), std::span<const BundledFont>(kSmallScripts),
                                                      std::span<const BundledFont>(kEastAsian) }) {
        for (const BundledFont &font : fonts) families.append(QString::fromLatin1(font.family));
    }
    return families;
}

QByteArray bundledFontRules(const QByteArray &folder)
{
    QByteArray rules;
    for (const BundledFont &font : textFonts()) {
        rules += QByteArray("@font-face { font-family: \"") + font.family + "\"; src: url(\"" + folder + font.fileName
            + "\") format(\"woff2\"); font-weight: 100 900 }\n";
    }
    return rules;
}

QString bundledTextFamilies()
{
    QStringList families;
    for (const BundledFont &font : textFonts()) families.append(u'"' + QString::fromLatin1(font.family) + u'"');
    families.append(QStringLiteral("sans-serif"));
    return families.join(QStringLiteral(", "));
}

QByteArray readingFontRules(const QByteArray &folder)
{
    QFile rules(resourcePath(QStringLiteral("reading/typefaces.css")));
    if (!rules.open(QIODevice::ReadOnly)) return {};
    return rules.readAll().replace("url(", "url(" + folder + "reading/");
}

QVariantMap readingTypefaces()
{
    return {
        { QStringLiteral("serif"), QStringLiteral("\"Literata Variable\"") },
        { QStringLiteral("readable"), QStringLiteral("\"Atkinson Hyperlegible Next Variable\"") },
    };
}

bool bundledFontResourceExists(const QString &fileName)
{
    return QFile::exists(resourcePath(fileName));
}

QByteArray unpackedFont(const QByteArray &packed)
{
    static const FreeType freeType;
    void *library = nullptr;
    if (!freeType.isThere() || freeType.init(&library) != 0) return packed;
    QByteArray file;
    void *face = nullptr;
    if (freeType.openFace(library, reinterpret_cast<const uchar *>(packed.constData()), packed.size(), 0, &face) == 0) {
        file = wholeFile(freeType, face);
        freeType.closeFace(face);
    }
    freeType.done(library);
    return file.isEmpty() ? packed : file;
}

bool registerBundledFonts(QString *errorMessage)
{
    static const QStringList errors = addAll(kLatin, unpackAll(kLatin)) + addAll(kSmallScripts, unpackAll(kSmallScripts))
        + addAll(kEastAsian, unpackAll(kEastAsian));
    if (errorMessage != nullptr) *errorMessage = errors.join(QLatin1Char('\n'));
    return errors.isEmpty();
}

BundledFonts::BundledFonts(QObject *parent)
    : QObject(parent)
    , smallScripts_(unpackAll(kSmallScripts))
{
    warn(addAll(kLatin, unpackAll(kLatin)));
}

void BundledFonts::finish()
{
    warn(addAll(kSmallScripts, std::exchange(smallScripts_, {})));
}

void BundledFonts::addEastAsian()
{
    if (std::exchange(addsEastAsian_, true)) return;
    emit eastAsianNeeded();
    // The last one that is unpacked has all of them registered, in their order.
    const auto left = std::make_shared<std::atomic<std::size_t>>(std::size(kEastAsian));
    for (const BundledFont &font : kEastAsian) {
        eastAsian_.push_back(std::async(std::launch::async, [this, &font, left] {
            QByteArray file = unpackResource(font);
            if (left->fetch_sub(1) == 1) {
                QMetaObject::invokeMethod(this, [this] {
                    warn(addAll(kEastAsian, std::exchange(eastAsian_, {})));
                    emit eastAsianAdded();
                }, Qt::QueuedConnection);
            }
            return file;
        }));
    }
}

} // namespace baander::typography
