#include "desktop/desktop_files.h"

#include <QFile>
#include <QSaveFile>

namespace baander::desktop {

namespace {

QVariantMap failed(const QString &error)
{
    return {{QStringLiteral("ok"), false}, {QStringLiteral("error"), error}};
}

} // namespace

QVariantMap DesktopFiles::readText(const QUrl &file, int maximumBytes) const
{
    QFile source(file.toLocalFile());
    if (!source.open(QIODevice::ReadOnly)) return failed(source.errorString());
    const QByteArray content = source.read(maximumBytes);
    if (source.error() != QFileDevice::NoError) return failed(source.errorString());
    return {{QStringLiteral("ok"), true}, {QStringLiteral("text"), QString::fromUtf8(content)}};
}

QVariantMap DesktopFiles::writeText(const QUrl &file, const QString &text) const
{
    QSaveFile target(file.toLocalFile());
    // A file that a desktop portal granted allows no temporary file beside it.
    target.setDirectWriteFallback(true);
    const QByteArray content = text.toUtf8();
    if (!target.open(QIODevice::WriteOnly) || target.write(content) != content.size() || !target.commit()) {
        return failed(target.errorString());
    }
    return {{QStringLiteral("ok"), true}};
}

} // namespace baander::desktop
