#pragma once

#include <QFileInfo>
#include <QSslCertificate>
#include <QSslConfiguration>
#include <QSslSocket>
#include <QTest>
#include <QUrl>

namespace preview_test {

/**
 * Reads the preview origin from BAANDER_QT_PREVIEW_URL and trusts the certificate authority in
 * SSL_CERT_FILE. `origin` stays empty when the test is skipped, or fails because the address is
 * not an isolated preview.
 */
inline void openPreview(QUrl &origin)
{
    const QString rawUrl = qEnvironmentVariable("BAANDER_QT_PREVIEW_URL").trimmed();
    if (rawUrl.isEmpty()) {
        QSKIP("Set BAANDER_QT_PREVIEW_URL to the isolated preview URL from make preview-url.");
    }

    const QUrl url(rawUrl);
    if (!url.isValid() || url.host().isEmpty()
        || (url.scheme() != QLatin1String("https") && url.scheme() != QLatin1String("http"))) {
        QFAIL("BAANDER_QT_PREVIEW_URL must be an absolute HTTP(S) preview origin.");
    }
    const QString host = url.host().toLower();
    if (host == QLatin1String("baander.test") || host == QLatin1String("www.baander.test")
        || host == QLatin1String("baander.app") || host.endsWith(QLatin1String(".baander.app"))) {
        QFAIL("Refusing the persistent or production host; pass the isolated preview subdomain from make preview-url.");
    }
    const bool loopback = host == QLatin1String("localhost") || host == QLatin1String("127.0.0.1") || host == QLatin1String("::1");
    if (!loopback && !host.endsWith(QLatin1String(".baander.test"))) {
        QFAIL("BAANDER_QT_PREVIEW_URL must name an isolated *.baander.test preview or a loopback preview server.");
    }
    if (!loopback && url.scheme() != QLatin1String("https")) {
        QFAIL("A non-loopback preview origin must use https.");
    }

    const QString caFile = qEnvironmentVariable("SSL_CERT_FILE").trimmed();
    if (!caFile.isEmpty()) {
        if (!QFileInfo(caFile).isReadable()) {
            QFAIL("SSL_CERT_FILE names a certificate file that cannot be read.");
        }
        const QList<QSslCertificate> certificates = QSslCertificate::fromPath(caFile);
        if (certificates.isEmpty()) {
            QFAIL("SSL_CERT_FILE does not contain a readable PEM certificate.");
        }
        QSslConfiguration configuration = QSslConfiguration::defaultConfiguration();
        configuration.setCaCertificates(configuration.caCertificates() + certificates);
        configuration.setPeerVerifyMode(QSslSocket::VerifyPeer);
        QSslConfiguration::setDefaultConfiguration(configuration);
    } else if (!loopback) {
        qWarning("SSL_CERT_FILE is not set; the preview certificate must be trusted by the system CA store.");
    }

    origin.setScheme(url.scheme());
    origin.setHost(url.host());
    origin.setPort(url.port());
}

} // namespace preview_test
