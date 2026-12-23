#include "core/bridge/convert.h"
#include "core/bridge/qt_files.h"
#include "core/bridge/qt_http.h"
#include "core/bridge/qt_loop_host.h"
#include "core/bridge/qt_storage.h"

#include "baander/client/downloads/transfers.h"

#include "transfer_server.h"

#include <QCryptographicHash>
#include <QDir>
#include <QElapsedTimer>
#include <QFile>
#include <QFileInfo>
#include <QNetworkAccessManager>
#include <QNetworkCookie>
#include <QNetworkCookieJar>
#include <QScopeGuard>
#include <QTemporaryDir>
#include <QTest>
#include <QThread>

#include <atomic>
#include <utility>

#ifdef Q_OS_LINUX
#include <cerrno>
#include <sys/stat.h>
#include <sys/syscall.h>
#include <unistd.h>

namespace {
std::atomic_bool diskStalls = false;
/** Bytes the disk takes before it is full, or -1 for a disk that has room. */
std::atomic<qint64> diskRoom = -1;
}

/**
 * Takes the place of the C library's write() in this process, for what a worker thread writes into a
 * file: it waits while the disk stalls, and gets only the room the disk has.
 */
extern "C" __attribute__((visibility("default"))) ssize_t write(int descriptor, const void *bytes, size_t size)
{
    struct stat file {};
    if (!QThread::isMainThread() && ::fstat(descriptor, &file) == 0 && S_ISREG(file.st_mode)) {
        while (diskStalls) ::usleep(1000);
        if (diskRoom == 0) {
            errno = ENOSPC;
            return -1;
        }
        if (diskRoom > 0) {
            size = std::min(size, static_cast<size_t>(diskRoom));
            diskRoom -= static_cast<qint64>(size);
        }
    }
    return ::syscall(SYS_write, descriptor, bytes, size);
}
#endif

using namespace Qt::StringLiterals;
using namespace baander;
using namespace baander::core;
using baander::client::DownloadEntry;
using baander::client::DownloadPause;
using baander::client::DownloadStatus;

namespace {

const std::string kDownload = "download_000000000001";

/** The bytes that the stored files of the client core's tests have too. */
QByteArray fileContent(qsizetype size, char seed = 0)
{
    QByteArray content(size, Qt::Uninitialized);
    for (qsizetype index = 0; index < size; ++index) content[index] = static_cast<char>((index * 31 + seed) % 251);
    return content;
}

QByteArray readFile(const std::string &path)
{
    QFile file(toQt(path));
    return file.open(QIODevice::ReadOnly) ? file.readAll() : QByteArray();
}

/** Keeps the requests as they are sent. */
class Network final : public QNetworkAccessManager
{
public:
    QList<QNetworkRequest> sent;

protected:
    QNetworkReply *createRequest(Operation operation, const QNetworkRequest &request, QIODevice *body) override
    {
        sent.append(request);
        return QNetworkAccessManager::createRequest(operation, request, body);
    }
};

/** The transfers of one client process, over a directory that outlives them. */
struct Client {
    QtPrivateStorage storage;
    std::optional<qint64> freeBytes;
    QtFiles files{[this](const QString &) { return freeBytes; }};
    QtLog log;
    Network network;
    QtHttp http{&network};
    client::DownloadManifest manifest;
    client::DownloadTransfers transfers{appLoop(), http, files, manifest, log};
    client::DownloadAccount account;

    Client(const QTemporaryDir &root, const TransferServer &server, std::string user = "member_00000000000001")
        : storage(root.filePath(u"state"_s))
        , manifest(appLoop(), storage, files, log, toCore(root.filePath(u"Videos/Baander"_s)))
        , account(client::downloadAccount(*urlToCore(server.origin()), user).value())
    {
    }

    bool start(const QByteArray &expected)
    {
        return transfers.start(account, {
            .downloadId = kDownload,
            .videoId = "video_000000000000001",
            .title = {.kind = "movie", .id = "movie_000000000000001", .name = "A Film"},
            .url = "/api/downloads/" + kDownload + "/file?chain=chain&token=token",
            .sha256 = QCryptographicHash::hash(expected, QCryptographicHash::Sha256).toHex().toStdString(),
            .original = false,
            .sizeBytes = expected.size(),
        }).has_value();
    }

    DownloadEntry entry(const std::string &id = kDownload) const
    {
        return manifest.entry(account, id).value_or(DownloadEntry());
    }

    bool waitWhileTransferring(const std::string &id = kDownload)
    {
        return QTest::qWaitFor([&] { return entry(id).status != DownloadStatus::Transferring; }, 10000);
    }

    bool waitForPart(qint64 bytes)
    {
        return QTest::qWaitFor([&] { return QFileInfo(toQt(entry().partPath())).size() == bytes; }, 10000);
    }
};

} // namespace

/** The client core's transfers with real sockets and files. Their rules are tested in the core. */
class DownloadTransfersTest : public QObject
{
    Q_OBJECT

private slots:
    void storesAVerifiedFileWithoutCredentials()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(3 * 1024 * 1024 + 17);
        TransferServer server(content);
        Client client(root, server);
        client.network.cookieJar()->setCookiesFromUrl({QNetworkCookie("session", "secret")}, server.origin());

        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        const DownloadEntry entry = client.entry();
        QVERIFY(entry.status == DownloadStatus::Ready);
        QCOMPARE(toQt(entry.path()), root.filePath(u"Videos/Baander/A Film.mp4"_s));
        QCOMPARE(readFile(entry.path()), content);
        QVERIFY(!QFileInfo::exists(toQt(entry.partPath())));
        QCOMPARE(entry.receivedBytes, content.size());
        QCOMPARE(server.requests.size(), 1);
        QCOMPARE(server.requests.first().target, "/api/downloads/download_000000000001/file?chain=chain&token=token");
        for (const char *header : {"authorization", "dpop", "cookie", "range", "if-range"}) {
            QVERIFY2(!server.requests.first().headers.contains(header), header);
        }
        QCOMPARE(server.requests.first().headers.value("accept-encoding"), "identity");
        // Over HTTP/2 the server would send on while the file is slow.
        QCOMPARE(client.network.sent.first().attribute(QNetworkRequest::Http2AllowedAttribute), QVariant(false));
    }

    void quittingDuringATransferLeavesAnInterruptedEntryThatResumes()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        {
            Client client(root, server);
            QVERIFY(client.start(content));
            QVERIFY(client.waitForPart(200'000));
        }

        server.holdAfter.reset();
        Client client(root, server);
        QVERIFY(client.entry().status == DownloadStatus::Paused);
        QVERIFY(client.entry().pause == DownloadPause::Interrupted);
        QCOMPARE(client.entry().receivedBytes, 200'000);
        QVERIFY(client.transfers.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.statuses, (QList<int>{200, 206}));
        QCOMPARE(server.requests.last().headers.value("range"), "bytes=200000-");
        QCOMPARE(server.requests.last().headers.value("if-range"), "\"one\"");
    }

    void aDownloadOfAnEarlierClientIsFinished()
    {
        const QDir stored(QStringLiteral(BAANDER_STORED_ENTRIES));
        const QByteArray content = fileContent(6000, 2);
        TransferServer server(content);
        QTemporaryDir root;
        const QString folder = root.filePath(u"Videos/Baander"_s);
        QVERIFY(QDir().mkpath(folder));
        QVERIFY(QFile::copy(stored.filePath(u"videos/Nattog Night Train.mp4.part"_s), folder + u"/Nattog Night Train.mp4.part"_s));
        // The checkout can be read-only, and a copy keeps the mode.
        QVERIFY(QFile::setPermissions(folder + u"/Nattog Night Train.mp4.part"_s, QFileDevice::ReadOwner | QFileDevice::WriteOwner));
        QFile manifest(stored.filePath(u"downloads.json"_s));
        QVERIFY(manifest.open(QIODevice::ReadOnly));
        const QByteArray moved = manifest.readAll()
                                     .replace("/tmp/anna/Videos/Baander", folder.toUtf8())
                                     .replace("http://media.baander.app", server.origin().toEncoded());
        QVERIFY(QtPrivateStorage(root.filePath(u"state"_s)).write("downloads.json", bytesToCore(moved)));

        const std::string id = "download_running000001";
        Client client(root, server, "user_anna0000000000001");
        QCOMPARE(client.entry(id).receivedBytes, 2500);
        QVERIFY(client.transfers.resume(client.account, id));
        QVERIFY(client.waitWhileTransferring(id));
        QVERIFY(client.entry(id).status == DownloadStatus::Ready);
        QCOMPARE(readFile(toCore(folder) + "/Nattog Night Train.mp4"), content);
        QCOMPARE(server.requests.first().headers.value("range"), "bytes=2500-");
        QCOMPARE(QFile::permissions(root.filePath(u"state/downloads.json"_s)) & ~(QFileDevice::ReadUser | QFileDevice::WriteUser),
                 QFileDevice::ReadOwner | QFileDevice::WriteOwner);
    }

    void aLostConnectionGoesOnWithTheRestByItself()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        server.holdAfter.reset();
        server.cut();
        QVERIFY(QTest::qWaitFor([&] { return client.entry().failure == client::transfer_failure::kNetworkError; }));
        QVERIFY(client.entry().status == DownloadStatus::Transferring);
        QCOMPARE(client.entry().receivedBytes, 200'000);

        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().failure, "");
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.requests.last().headers.value("range"), "bytes=200000-");
    }

    void redirectIsNotFollowed()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(1000);
        TransferServer server(content);
        TransferServer elsewhere(content);
        server.answer = "HTTP/1.1 302 Found\r\nLocation: " + elsewhere.origin().toEncoded()
            + "/file\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().failure, client::transfer_failure::kHttpError);
        QCOMPARE(server.requests.size(), 1);
        QVERIFY(elsewhere.requests.isEmpty());
    }

    void aSlowFileHoldsBackTheServer()
    {
#ifndef Q_OS_LINUX
        QSKIP("Only the test for Linux can slow a file and count what the client has read.");
#else
        constexpr qint64 kBlock = kHttpBlockBytes;
        QTemporaryDir root;
        const QByteArray content = fileContent(48 * kBlock);
        TransferServer server(content);
        Client client(root, server);
        diskStalls = true;
        const auto disk = qScopeGuard([] { diskStalls = false; });
        QVERIFY(client.start(content));
        qint64 read = -1;
        QTRY_VERIFY_WITH_TIMEOUT(std::exchange(read, server.readByClient()) == read && read >= kBlock, 10000);
        QTest::qWait(300);
        read = server.readByClient();
        // One block is being written and one waits for it. Qt's socket has a buffer of the same size again.
        QVERIFY2(read > kBlock && read <= 4 * kBlock, qPrintable(QString::number(read)));
        QCOMPARE(QFileInfo(toQt(client.entry().partPath())).size(), 0);

        diskStalls = false;
        QVERIFY(client.waitWhileTransferring());
        QVERIFY(client.entry().status == DownloadStatus::Ready);
        QCOMPARE(readFile(client.entry().path()), content);
#endif
    }

    void aFullDiskKeepsTheBytesItTook()
    {
#ifndef Q_OS_LINUX
        QSKIP("Only the test for Linux can fill a disk.");
#else
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        Client client(root, server);
        diskRoom = 123'456;
        const auto disk = qScopeGuard([] { diskRoom = -1; });
        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().failure, client::transfer_failure::kStorageError);
        QCOMPARE(client.entry().receivedBytes, 123'456);

        diskRoom = -1;
        QVERIFY(client.transfers.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.requests.last().headers.value("range"), "bytes=123456-");
#endif
    }

    void hashingLeavesTheEventLoopRunning()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(1000);
        TransferServer server(content);
        Client client(root, server);
        client.freeBytes = 0;
        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        client.freeBytes.reset();

        // A sparse file as large as the entry goes straight to the checksum.
        DownloadEntry entry = client.entry();
        entry.sizeBytes = 2LL * 1024 * 1024 * 1024;
        QVERIFY(client.manifest.put(client.account, entry));
        QFile part(toQt(entry.partPath()));
        QVERIFY(part.open(QIODevice::WriteOnly));
        QVERIFY(part.resize(entry.sizeBytes));
        part.close();
        QElapsedTimer timer;
        timer.start();
        QVERIFY(client.transfers.resume(client.account, kDownload));
        QTest::qWait(1);
        QVERIFY(client.entry().status == DownloadStatus::Transferring);
        client.transfers.pause(client.account, kDownload);
        QVERIFY2(timer.elapsed() < 500, qPrintable(QString::number(timer.elapsed())));
        QVERIFY(client.entry().pause == DownloadPause::User);
        QVERIFY(server.requests.isEmpty());
    }
};

QTEST_GUILESS_MAIN(DownloadTransfersTest)

#include "tst_download_transfers.moc"
