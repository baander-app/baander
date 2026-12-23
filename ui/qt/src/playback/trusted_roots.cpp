#include "playback/trusted_roots.h"

#include <QDebug>
#include <QDir>
#include <QFileInfo>
#include <QMutex>
#include <QSaveFile>
#include <QSet>
#include <QSslCertificate>
#include <QSslConfiguration>
#include <QStandardPaths>
#include <QUrl>

namespace baander::playback {

namespace {

/** Replaces the file in one step, or gives the reason why it stays as it was. */
QString writeRoots(const QString &path, const QList<QSslCertificate> &roots)
{
    QDir().mkpath(QFileInfo(path).absolutePath());
    QSaveFile file(path);
    if (file.open(QIODevice::WriteOnly)) {
        for (const QSslCertificate &root : roots) file.write(root.toPem());
        if (file.commit()) return {};
    }
    return file.errorString();
}

} // namespace

QString trustedRootsFile()
{
    return QStandardPaths::writableLocation(QStandardPaths::AppDataLocation) + QStringLiteral("/trusted-roots.pem");
}

void refreshTrustedRoots(const QString &url)
{
    const QUrl address(url);
    // An address without encryption may lead on to one with it.
    if (!address.scheme().startsWith(QLatin1String("http"))) return;
#ifdef Q_OS_WIN
    const QString reader = address.host();
#else
    const QString reader = QStringLiteral("this process");
#endif
    // The loudness meter opens addresses on its own thread.
    static QMutex mutex;
    static QSet<QString> readers;
    const QMutexLocker lock(&mutex);
    if (readers.contains(reader)) return;
    QList<QSslCertificate> roots = QSslConfiguration::systemCaCertificates();
    if (const QString more = qEnvironmentVariable("SSL_CERT_FILE"); !more.isEmpty()) roots += QSslCertificate::fromPath(more);
    const QString error = writeRoots(trustedRootsFile(), roots);
    if (error.isEmpty()) {
        readers.insert(reader);
    } else {
        qWarning().noquote() << "The player refuses encrypted addresses without the trusted roots:" << error;
    }
}

} // namespace baander::playback
