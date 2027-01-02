#include "playback/loudness_measure.h"
#include "playback/mpv_player.h"
#include "playback/trusted_roots.h"

#include <QFile>
#include <QHash>
#include <QScopeGuard>
#include <QSignalSpy>
#include <QSslCertificate>
#include <QSslKey>
#include <QSslServer>
#include <QSslSocket>
#include <QStandardPaths>
#include <QTemporaryDir>
#include <QTest>
#include <QtEndian>

#include <openssl/evp.h>
#include <openssl/pem.h>
#include <openssl/x509.h>
#include <openssl/x509v3.h>

#include <atomic>
#include <cmath>
#include <functional>
#include <memory>
#include <thread>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

struct Identity
{
    QSslCertificate certificate;
    QSslKey key;
};

QByteArray pemFrom(const std::function<void(BIO *)> &write)
{
    const std::unique_ptr<BIO, decltype(&BIO_free)> memory(BIO_new(BIO_s_mem()), &BIO_free);
    write(memory.get());
    char *data = nullptr;
    const auto size = BIO_get_mem_data(memory.get(), &data);
    return {data, static_cast<qsizetype>(size)};
}

/** A certificate for this host name that vouches for itself. */
Identity identityOf(const char *host)
{
    const std::unique_ptr<EVP_PKEY, decltype(&EVP_PKEY_free)> key(EVP_RSA_gen(2048), &EVP_PKEY_free);
    const std::unique_ptr<X509, decltype(&X509_free)> certificate(X509_new(), &X509_free);
    X509_set_version(certificate.get(), X509_VERSION_3);
    ASN1_INTEGER_set(X509_get_serialNumber(certificate.get()), 1);
    X509_gmtime_adj(X509_getm_notBefore(certificate.get()), -3600);
    X509_gmtime_adj(X509_getm_notAfter(certificate.get()), 3600);
    X509_set_pubkey(certificate.get(), key.get());
    // Since OpenSSL 4 the name inside a certificate cannot be changed in place.
    const std::unique_ptr<X509_NAME, decltype(&X509_NAME_free)> name(X509_NAME_new(), &X509_NAME_free);
    X509_NAME_add_entry_by_txt(name.get(), "CN", MBSTRING_ASC, reinterpret_cast<const unsigned char *>(host), -1, -1, 0);
    X509_set_subject_name(certificate.get(), name.get());
    X509_set_issuer_name(certificate.get(), name.get());
    const QByteArray names = QByteArray("DNS:") + host;
    X509_EXTENSION *extension = X509V3_EXT_conf_nid(nullptr, nullptr, NID_subject_alt_name, names.constData());
    X509_add_ext(certificate.get(), extension, -1);
    X509_EXTENSION_free(extension);
    X509_sign(certificate.get(), key.get(), EVP_sha256());
    return {
        QSslCertificate(pemFrom([&](BIO *bio) { PEM_write_bio_X509(bio, certificate.get()); })),
        QSslKey(pemFrom([&](BIO *bio) { PEM_write_bio_PrivateKey(bio, key.get(), nullptr, nullptr, 0, nullptr, nullptr); }),
                QSsl::Rsa),
    };
}

/** One second of a sine at 8 kHz. */
QByteArray sound()
{
    QByteArray samples(16000, '\0');
    for (qsizetype i = 0; i < 8000; ++i) {
        qToLittleEndian(static_cast<qint16>(12000 * std::sin(i * 0.35)), samples.data() + 2 * i);
    }
    QByteArray header("RIFF\0\0\0\0WAVEfmt \x10\0\0\0\x01\0\x01\0\x40\x1f\0\0\x80\x3e\0\0\x02\0\x10\0data\0\0\0\0", 44);
    qToLittleEndian(static_cast<quint32>(36 + samples.size()), header.data() + 4);
    qToLittleEndian(static_cast<quint32>(samples.size()), header.data() + 40);
    return header + samples;
}

/** Serves files over TLS on a port of its own. */
class SecureServer : public QObject
{
public:
    explicit SecureServer(const Identity &identity)
    {
        QSslConfiguration configuration;
        configuration.setLocalCertificate(identity.certificate);
        configuration.setPrivateKey(identity.key);
        server_.setSslConfiguration(configuration);
        connect(&server_, &QTcpServer::pendingConnectionAvailable, this, [this] {
            while (QTcpSocket *socket = server_.nextPendingConnection()) {
                connect(socket, &QTcpSocket::readyRead, socket, [this, socket] { answer(socket); });
                connect(socket, &QTcpSocket::disconnected, socket, &QObject::deleteLater);
            }
        });
        if (!server_.listen(QHostAddress::LocalHost)) qFatal("The test server cannot listen.");
    }

    QString address(const QString &file) const { return u"https://localhost:%1/%2"_s.arg(server_.serverPort()).arg(file); }

    QHash<QByteArray, QByteArray> files{{"sound.wav", sound()}};
    int answered = 0;

private:
    void answer(QTcpSocket *socket)
    {
        QByteArray request = socket->property("request").toByteArray() + socket->readAll();
        socket->setProperty("request", request);
        if (!request.contains("\r\n\r\n")) return;
        ++answered;
        const QByteArray body = files.value(request.split(' ').value(1).mid(1));
        socket->write((body.isEmpty() ? QByteArray("HTTP/1.1 404 Not Found") : QByteArray("HTTP/1.1 200 OK"))
                      + "\r\nContent-Length: " + QByteArray::number(body.size()) + "\r\nConnection: close\r\n\r\n" + body);
        socket->disconnectFromHost();
    }

    QSslServer server_;
};

} // namespace

class MediaCertificatesTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
#ifndef BAANDER_QT_HAVE_MPV
        QSKIP("This build has no libmpv.");
#endif
        if (QSslSocket::activeBackend() != u"openssl"_s) QSKIP("The test server needs Qt's OpenSSL backend.");
        QVERIFY(directory_.isValid());
        trusted_ = identityOf("localhost");
        stranger_ = identityOf("localhost");
        otherHost_ = identityOf("other.baander.app");
        QVERIFY(!trusted_.certificate.isNull() && !trusted_.key.isNull());
        QFile roots(directory_.filePath(u"system.pem"_s));
        QVERIFY(roots.open(QIODevice::WriteOnly));
        roots.write(trusted_.certificate.toPem() + otherHost_.certificate.toPem());
        roots.close();
        qputenv("SSL_CERT_FILE", roots.fileName().toUtf8());
        QStandardPaths::setTestModeEnabled(true);
        QFile::remove(trustedRootsFile());
    }

    void cleanupTestCase() { QFile::remove(trustedRootsFile()); }

    void playsFromAServerWithATrustedCertificate()
    {
        const SecureServer server(trusted_);
        QCOMPARE(play(server.address(u"sound.wav"_s)), u"eof"_s);
    }

    void refusesACertificateThatNobodyVouchesFor()
    {
        const SecureServer server(stranger_);
        QCOMPARE(play(server.address(u"sound.wav"_s)), u"error"_s);
        QCOMPARE(server.answered, 0);
    }

    void refusesTheCertificateOfAnotherHost()
    {
        const SecureServer server(otherHost_);
        QCOMPARE(play(server.address(u"sound.wav"_s)), u"error"_s);
        QCOMPARE(server.answered, 0);
    }

    void asksForNoSegmentWhereTheCertificateIsNotTrusted()
    {
        const SecureServer segments(stranger_);
        SecureServer server(trusted_);
        server.files.insert("list.m3u8", "#EXTM3U\n#EXT-X-VERSION:3\n#EXT-X-TARGETDURATION:1\n#EXTINF:1,\n"
                                + segments.address(u"part.aac"_s).toUtf8() + "\n#EXT-X-ENDLIST\n");
        play(server.address(u"list.m3u8"_s));
        QVERIFY(server.answered > 0);
        QCOMPARE(segments.answered, 0);
    }

    void measuresLoudnessOnlyWhereTheCertificateIsTrusted()
    {
        if (!FfmpegLoudnessMeasurer::available()) QSKIP("This build measures no loudness.");
        for (const auto &[identity, trusted] : {std::pair{&trusted_, true}, std::pair{&stranger_, false}}) {
            const SecureServer server(*identity);
            // The meter blocks its thread, and the server answers on this one.
            std::atomic_bool ended = false;
            LoudnessMeasurement measured;
            // Apple's library has no std::jthread.
            std::thread meter([&] {
                measured = FfmpegLoudnessMeasurer().measure(server.address(u"sound.wav"_s));
                ended = true;
            });
            const auto join = qScopeGuard([&meter] { meter.join(); });
            QTRY_VERIFY_WITH_TIMEOUT(ended, 20'000);
            QCOMPARE(measured.toCore().has_value(), trusted);
            QCOMPARE(server.answered > 0, trusted);
        }
    }

private:
    /** The reason for which the player ended the address. */
    QString play(const QString &address) const
    {
        MpvPlayer player;
        QString error;
        if (!player.initialize({{u"ao"_s, u"null"_s}, {u"vo"_s, u"null"_s}, {u"config"_s, u"no"_s}}, &error)) {
            return error;
        }
        QSignalSpy ended(&player, &MpvPlayer::endFile);
        if (!player.load(address, 0, false)) return u"not loaded"_s;
        return QTest::qWaitFor([&] { return !ended.isEmpty(); }, 20'000) ? ended.first().first().toString() : u"still playing"_s;
    }

    QTemporaryDir directory_;
    Identity trusted_;
    Identity stranger_;
    Identity otherHost_;
};

QTEST_GUILESS_MAIN(MediaCertificatesTest)
#include "tst_media_certificates.moc"
