#include "platform/library_path.h"

#include <QList>

namespace baander::platform {

namespace {
constexpr auto kSearched = "LD_LIBRARY_PATH";
constexpr auto kOwn = "BAANDER_QT_MEDIA_PATH";
} // namespace

QByteArray withoutFolders(const QByteArray &folders, const QByteArray &own)
{
    QList<QByteArray> kept = folders.split(':');
    const QList<QByteArray> left = own.split(':');
    kept.removeIf([&left](const QByteArray &folder) { return folder.isEmpty() || left.contains(folder); });
    return kept.join(':');
}

void keepLibrariesToThisProcess()
{
    const QByteArray own = qgetenv(kOwn);
    if (own.isEmpty()) return;
    qunsetenv(kOwn);
    const QByteArray others = withoutFolders(qgetenv(kSearched), own);
    if (others.isEmpty()) qunsetenv(kSearched);
    else qputenv(kSearched, others);
}

} // namespace baander::platform
