#include "desktop/book_view_loader.h"

#include <QCoreApplication>
#include <QDebug>
#include <QFileInfo>
#include <QJsonObject>
#include <QPluginLoader>
#include <QStringList>

using namespace Qt::StringLiterals;

namespace baander::desktop {

namespace {

std::optional<books::ViewModule *> loaded;

/** Beside the app as in a build and on Windows, in its bundle on macOS, or where the package puts it. */
QStringList places()
{
    const QString own = QCoreApplication::applicationDirPath();
#if defined(Q_OS_WIN)
    return {own + u"/baander-book-view.dll"_s};
#elif defined(Q_OS_MACOS)
    return {own + u"/../PlugIns/baander/baander-book-view.dylib"_s, own + u"/../../../baander-book-view.dylib"_s};
#else
    return {own + u"/baander-book-view.so"_s, QStringLiteral(BAANDER_QT_BOOK_VIEW_DIR) + u"/baander-book-view.so"_s};
#endif
}

/** As the package has it: `1.2.0-beta.1` is `1.2.0~beta.1` there, which sorts before `1.2.0`. */
[[maybe_unused]] QString packagedVersion()
{
    return QStringLiteral(BAANDER_QT_VERSION).replace(u'-', u'~');
}

QString otherVersionText()
{
#if defined(Q_OS_WIN) || defined(Q_OS_MACOS)
    return u"The view for books of this installation belongs to another version of Bånder. Start Bånder again, or install it again to read books."_s;
#else
    return u"The view for books belongs to another version of Bånder. Start Bånder again, or install baander-books %1."_s.arg(packagedVersion());
#endif
}

QString missingText()
{
#if defined(Q_OS_WIN) || defined(Q_OS_MACOS)
    return u"This installation of Bånder lacks its view for books. Install Bånder again to read books."_s;
#else
    return u"Bånder reads books with a package of its own, which is not installed. Install baander-books %1 and try again."_s
        .arg(packagedVersion());
#endif
}

} // namespace

std::expected<books::ViewModule *, QString> bookViewModule()
{
    if (loaded == nullptr) return std::unexpected(missingText());
    if (loaded) return *loaded;
    for (const QString &path : places()) {
        if (!QFileInfo::exists(path)) continue;
        // The library stays when the loader goes.
        QPluginLoader loader(path);
        const QString version = loader.metaData()[u"MetaData"_s].toObject()[QLatin1String(books::kVersion)].toString();
        if (version != QLatin1String(BAANDER_QT_VERSION)) {
            qWarning().noquote() << "The view for books at" << path << "has the version" << version << "and is not loaded.";
            return std::unexpected(otherVersionText());
        }
        if (auto *module = qobject_cast<books::ViewModule *>(loader.instance())) {
            loaded = module;
            return module;
        }
        qWarning().noquote() << "The view for books could not be loaded:" << loader.errorString();
        return std::unexpected(u"The view for books could not be started. The log of Bånder says why."_s);
    }
    return std::unexpected(missingText());
}

void setBookViewModule(std::optional<books::ViewModule *> module)
{
    loaded = module;
}

} // namespace baander::desktop
