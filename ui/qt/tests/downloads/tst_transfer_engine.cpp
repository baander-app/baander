#include "downloads/transfer_engine.h"

#include "transfer_server.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::downloads;

namespace {

const QString kDownload = u"download_000000000001"_s;

QByteArray fileContent(qsizetype size, char seed = 0)
{
    QByteArray content(size, Qt::Uninitialized);
    for (qsizetype index = 0; index < size; ++index) content[index] = static_cast<char>((index * 31 + seed) % 251);
    return content;
}

QString sha256(const QByteArray &content)
{
    return QString::fromLatin1(QCryptographicHash::hash(content, QCryptographicHash::Sha256).toHex());
}

QByteArray readFile(const QString &path)
{
    QFile file(path);
    return file.open(QIODevice::ReadOnly) ? file.readAll() : QByteArray();
}

/** One client process: a manifest and an engine over a directory that outlives them. */
struct Client {
    DownloadManifest manifest;
    std::optional<qint64> freeBytes;
    TransferEngine engine;
    Account account;

    Client(const QTemporaryDir &root, const TransferServer &server)
        : manifest(root.filePath(u"state/downloads.json"_s), root.filePath(u"Videos/Baander"_s))
        , engine(manifest, [this](const QString &) { return freeBytes; })
        , account(*makeAccount(server.origin(), u"member_00000000000001"_s))
    {
    }

    bool start(const QByteArray &expected, const QString &title = u"A Film"_s, const QString &id = kDownload,
               QString *error = nullptr)
    {
        return engine.start(account, requestFor(expected, title, id), error);
    }

    static TransferRequest requestFor(const QByteArray &expected, const QString &title = u"A Film"_s,
                                      const QString &id = kDownload)
    {
        return {
            .downloadId = id,
            .videoPublicId = u"video_000000000000001"_s,
            .titleKind = u"movie"_s,
            .titleId = u"movie_000000000000001"_s,
            .title = title,
            .url = QUrl(u"/api/downloads/%1/file?chain=chain&token=token"_s.arg(id)),
            .sha256 = sha256(expected),
            .original = false,
            .sizeBytes = expected.size(),
        };
    }

    DownloadEntry entry(const QString &id = kDownload) const
    {
        return manifest.entry(account, id).value_or(DownloadEntry{});
    }

    bool waitWhileTransferring(const QString &id = kDownload)
    {
        return QTest::qWaitFor([&] { return entry(id).status != DownloadStatus::Transferring; }, 10000);
    }

    bool waitForPart(qint64 bytes)
    {
        return QTest::qWaitFor([&] { return QFileInfo(entry().partPath()).size() == bytes; }, 10000);
    }
};

} // namespace

class TransferEngineTest : public QObject
{
    Q_OBJECT

private slots:
    void storesAVerifiedFileWithoutCredentials()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(3 * 1024 * 1024 + 17);
        TransferServer server(content);
        Client client(root, server);
        QSignalSpy changed(&client.engine, &TransferEngine::changed);

        QVERIFY(client.start(content));
        QVERIFY(changed.isEmpty());
        QVERIFY(client.waitWhileTransferring());

        const DownloadEntry entry = client.entry();
        QCOMPARE(entry.status, DownloadStatus::Ready);
        QCOMPARE(entry.path(), root.filePath(u"Videos/Baander/A Film.mp4"_s));
        QCOMPARE(readFile(entry.path()), content);
        QVERIFY(!QFileInfo::exists(entry.partPath()));
        QCOMPARE(entry.sizeBytes, content.size());
        QCOMPARE(entry.receivedBytes, content.size());
        QVERIFY(entry.confirmationPending);
        QCOMPARE(server.requests.size(), 1);
        QCOMPARE(server.requests.first().target, "/api/downloads/download_000000000001/file?chain=chain&token=token");
        for (const char *header : {"authorization", "dpop", "cookie", "range", "if-range"}) {
            QVERIFY2(!server.requests.first().headers.contains(header), header);
        }
        QCOMPARE(server.requests.first().headers.value("accept-encoding"), "identity");
        QTRY_VERIFY(!changed.isEmpty());
        QCOMPARE(changed.last().at(1).toString(), kDownload);
    }

    void stoppedTransferRequestsTheRemainderAfterARestart()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        {
            Client client(root, server);
            QVERIFY(client.start(content));
            QVERIFY(client.waitForPart(200'000));
            client.engine.pause(client.account, kDownload);
            QCOMPARE(client.entry().status, DownloadStatus::Paused);
            QCOMPARE(client.entry().pauseReason, PauseReason::User);
            QCOMPARE(client.entry().receivedBytes, 200'000);
            QVERIFY(!QFileInfo::exists(client.entry().path()));
        }

        server.holdAfter.reset();
        Client client(root, server);
        QCOMPARE(client.entry().status, DownloadStatus::Paused);
        QCOMPARE(client.entry().pauseReason, PauseReason::User);
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.statuses, (QList<int>{200, 206}));
        QCOMPARE(server.requests.last().headers.value("range"), "bytes=200000-");
        QCOMPARE(server.requests.last().headers.value("if-range"), "\"one\"");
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
        QCOMPARE(client.entry().status, DownloadStatus::Paused);
        QCOMPARE(client.entry().pauseReason, PauseReason::Interrupted);
        QCOMPARE(client.entry().receivedBytes, 200'000);
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.requests.last().headers.value("range"), "bytes=200000-");
    }

    void changedFileOnTheServerStartsAgainFromZero()
    {
        QTemporaryDir root;
        const QByteArray replacement = fileContent(300'000, 7);
        TransferServer server(fileContent(500'000));
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(replacement));
        QVERIFY(client.waitForPart(200'000));
        client.engine.pause(client.account, kDownload);

        server.content = replacement;
        server.etag = "\"two\"";
        server.holdAfter.reset();
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
        QCOMPARE(readFile(client.entry().path()), replacement);
        QCOMPARE(client.entry().etag, "\"two\"");
        QCOMPARE(server.requests.last().headers.value("if-range"), "\"one\"");
        QCOMPARE(server.statuses, (QList<int>{200, 200}));
    }

    void rangeAtAnotherOffsetFailsWithoutWriting()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        client.engine.pause(client.account, kDownload);

        server.answer = "HTTP/1.1 206 Partial Content\r\nContent-Range: bytes 100000-100004/500000\r\n"
                        "Content-Length: 5\r\nConnection: close\r\n\r\nwrong";
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Failed);
        QCOMPARE(client.entry().failure, failure::httpError);
        QCOMPARE(readFile(client.entry().partPath()), content.first(200'000));

        server.answer.clear();
        server.holdAfter.reset();
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(readFile(client.entry().path()), content);
    }

    void unsatisfiableRangeRestartsOnce()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(100'000);
        TransferServer server(fileContent(500'000));
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        client.engine.pause(client.account, kDownload);

        // Same ETag, shorter file: the stored bytes reach past its end.
        server.content = content;
        server.holdAfter.reset();
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.statuses, (QList<int>{200, 416, 200}));

        const QByteArray unsatisfiable = "HTTP/1.1 416 Range Not Satisfiable\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
        server.answer = unsatisfiable;
        QVERIFY(client.start(content, u"Another"_s, u"download_000000000002"_s));
        QVERIFY(client.waitWhileTransferring(u"download_000000000002"_s));
        QCOMPARE(client.entry(u"download_000000000002"_s).failure, failure::httpError);
        QCOMPARE(server.requests.size(), 4);
    }

    void wrongChecksumLeavesNoFileAndResumeStartsFromZero()
    {
        QTemporaryDir root;
        const QByteArray expected = fileContent(300'000);
        QByteArray damaged = expected;
        damaged[150'000] = static_cast<char>(damaged[150'000] + 1);
        TransferServer server(damaged);
        Client client(root, server);
        QVERIFY(client.start(expected));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Failed);
        QCOMPARE(client.entry().failure, failure::checksumMismatch);
        QVERIFY(!client.entry().confirmationPending);
        QVERIFY(!QFileInfo::exists(client.entry().path()));

        server.content = expected;
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
        QCOMPARE(readFile(client.entry().path()), expected);
        QVERIFY(!server.requests.last().headers.contains("range"));
    }

    void completePartIsVerifiedWithoutAnotherRequest()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(300'000);
        TransferServer server(content);
        server.holdAfter = 100'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(100'000));
        client.engine.pause(client.account, kDownload);
        QFile part(client.entry().partPath());
        QVERIFY(part.open(QIODevice::Append));
        part.write(content.sliced(100'000));
        part.close();

        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.requests.size(), 1);
    }

    void lowSpacePausesAndResumeContinues()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(300'000);
        TransferServer server(content);
        Client client(root, server);
        client.freeBytes = content.size() - 1;
        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Paused);
        QCOMPARE(client.entry().pauseReason, PauseReason::LowSpace);
        QVERIFY(server.requests.isEmpty());

        client.freeBytes = content.size();
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
    }

    void spaceThatRunsOutDuringATransferPausesIt()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(24 * 1024 * 1024);
        TransferServer server(content);
        server.holdAfter = 4 * 1024 * 1024;
        Client client(root, server);
        client.freeBytes = content.size();
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(4 * 1024 * 1024));
        client.engine.pause(client.account, kDownload);

        int checks = 0;
        TransferEngine engine(client.manifest, [&checks](const QString &) { return ++checks <= 2 ? qint64(1) << 40 : 1024; });
        server.holdAfter.reset();
        QVERIFY(engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().pauseReason, PauseReason::LowSpace);
        QVERIFY(client.entry().receivedBytes > 4 * 1024 * 1024);
        QVERIFY(client.entry().receivedBytes < content.size());
        QCOMPARE(QFileInfo(client.entry().partPath()).size(), client.entry().receivedBytes);
    }

    void lostConnectionKeepsTheBytesForResume()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        server.cut();
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Failed);
        QCOMPARE(client.entry().failure, failure::networkError);
        QCOMPARE(client.entry().receivedBytes, 200'000);

        server.holdAfter.reset();
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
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
        QCOMPARE(client.entry().failure, failure::httpError);
        QCOMPARE(server.requests.size(), 1);
        QVERIFY(elsewhere.requests.isEmpty());
    }

    void unusableRequestsAreRefusedBeforeAnythingIsStored_data()
    {
        QTest::addColumn<QString>("url");
        QTest::addColumn<QString>("checksum");
        const QString good = sha256("bytes");
        QTest::newRow("another host") << u"https://cdn.baander.app/file"_s << good;
        QTest::newRow("another host without a scheme") << u"//cdn.baander.app/file"_s << good;
        QTest::newRow("another port") << u"http://127.0.0.1:1/file"_s << good;
        QTest::newRow("local file") << u"file:///etc/hostname"_s << good;
        QTest::newRow("no URL") << QString() << good;
        QTest::newRow("no checksum") << u"/api/downloads/x/file"_s << QString();
    }

    void unusableRequestsAreRefusedBeforeAnythingIsStored()
    {
        QFETCH(QString, url);
        QFETCH(QString, checksum);
        QTemporaryDir root;
        TransferServer server("bytes");
        Client client(root, server);
        TransferRequest request = Client::requestFor("bytes");
        request.url = QUrl(url);
        request.sha256 = checksum;
        QString error;
        QVERIFY(!client.engine.start(client.account, request, &error));
        QVERIFY(!error.isEmpty());
        QVERIFY(client.manifest.entries(client.account).isEmpty());
        QVERIFY(server.requests.isEmpty());
        QVERIFY(!QFileInfo::exists(client.manifest.folder()));
    }

    void refusalsNameTheirCause_data()
    {
        QTest::addColumn<int>("status");
        QTest::addColumn<QString>("code");
        QTest::newRow("403") << 403 << failure::urlRefused.toString();
        QTest::newRow("409") << 409 << failure::sourceChanged.toString();
        QTest::newRow("410") << 410 << failure::released.toString();
        QTest::newRow("500") << 500 << failure::httpError.toString();
    }

    void refusalsNameTheirCause()
    {
        QFETCH(int, status);
        QFETCH(QString, code);
        QTemporaryDir root;
        TransferServer server("bytes");
        server.answer = "HTTP/1.1 " + QByteArray::number(status)
            + " No\r\nContent-Type: application/json\r\nContent-Length: 2\r\nConnection: close\r\n\r\n{}";
        Client client(root, server);
        QVERIFY(client.start("bytes"));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Failed);
        QCOMPARE(client.entry().failure, code);
        QVERIFY(!QFileInfo::exists(client.entry().partPath()));
    }

    void newUrlContinuesARefusedTransfer()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        client.engine.pause(client.account, kDownload);
        server.answer = "HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\nConnection: close\r\n\r\n";
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().failure, failure::urlRefused);

        server.answer.clear();
        server.holdAfter.reset();
        TransferRequest renewed = Client::requestFor(content);
        renewed.url = QUrl(u"/api/downloads/%1/file?chain=new&token=new"_s.arg(kDownload));
        renewed.title.clear();
        renewed.titleKind.clear();
        renewed.titleId.clear();
        QVERIFY(client.engine.start(client.account, renewed));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(server.requests.last().target, "/api/downloads/download_000000000001/file?chain=new&token=new");
        QCOMPARE(server.requests.last().headers.value("range"), "bytes=200000-");
        QCOMPARE(client.entry().title, u"A Film"_s);
        QCOMPARE(client.entry().titleId, u"movie_000000000000001"_s);
        QCOMPARE(client.manifest.entries(client.account).size(), 1);
    }

    void newChecksumDropsBytesOfTheEarlierFile()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        const QByteArray prepared = fileContent(500'000, 9);
        TransferServer server(content);
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        client.engine.pause(client.account, kDownload);

        server.content = prepared;
        server.holdAfter.reset();
        QVERIFY(client.start(prepared));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(readFile(client.entry().path()), prepared);
        QVERIFY(!server.requests.last().headers.contains("range"));
    }

    void originalKeepsItsContainersExtension()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(1000);
        TransferServer server(content);
        server.extraHeaders = "Content-Disposition: attachment; filename=\"A Film.mkv\"\r\n";
        Client client(root, server);
        TransferRequest request = Client::requestFor(content);
        request.original = true;
        QVERIFY(client.engine.start(client.account, request));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().path(), root.filePath(u"Videos/Baander/A Film.mkv"_s));
        QCOMPARE(readFile(client.entry().path()), content);

        server.extraHeaders = "Content-Disposition: attachment; filename=\"Tool.exe\"\r\n";
        request.downloadId = u"download_000000000002"_s;
        request.title = u"Tool"_s;
        QVERIFY(client.engine.start(client.account, request));
        QVERIFY(client.waitWhileTransferring(request.downloadId));
        QCOMPARE(client.entry(request.downloadId).fileName, u"Tool.mp4"_s);
    }

    void titlesGiveDistinctNamesInsideTheFolder()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(1000);
        TransferServer server(content);
        Client client(root, server);
        const QStringList titles{u"Face/Off (1997)"_s, u"../../escape"_s, u"CON"_s, u"Face/Off (1997)"_s, u"face/off (1997)"_s};
        QStringList names;
        for (int index = 0; index < titles.size(); ++index) {
            const QString id = u"download_%1"_s.arg(index, 12, 10, '0'_L1);
            QVERIFY(client.start(content, titles.at(index), id));
        }
        for (int index = 0; index < titles.size(); ++index) {
            const QString id = u"download_%1"_s.arg(index, 12, 10, '0'_L1);
            QVERIFY(client.waitWhileTransferring(id));
            QCOMPARE(client.entry(id).status, DownloadStatus::Ready);
            QCOMPARE(QFileInfo(client.entry(id).path()).canonicalPath(), QFileInfo(client.manifest.folder()).canonicalFilePath());
            names.append(client.entry(id).fileName);
        }
        QCOMPARE(names, (QStringList{u"Face Off (1997).mp4"_s, u"escape.mp4"_s, u"download.mp4"_s,
                                     u"Face Off (1997) (2).mp4"_s, u"face off (1997) (3).mp4"_s}));
    }

    void anotherProgramsFileIsNotOverwritten()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        client.engine.pause(client.account, kDownload);
        QFile other(client.entry().path());
        QVERIFY(other.open(QIODevice::WriteOnly));
        other.write("mine");
        other.close();

        server.holdAfter.reset();
        QVERIFY(client.engine.resume(client.account, kDownload));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().fileName, u"A Film (2).mp4"_s);
        QCOMPARE(readFile(client.entry().path()), content);
        QCOMPARE(readFile(other.fileName()), "mine");
    }

    void removeStopsTheTransferAndDeletesOnlyItsFiles()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(500'000);
        TransferServer server(content);
        server.holdAfter = 200'000;
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitForPart(200'000));
        const QString part = client.entry().partPath();
        QVERIFY(client.engine.remove(client.account, kDownload));
        QVERIFY(!QFileInfo::exists(part));
        QVERIFY(client.manifest.entries(client.account).isEmpty());

        server.holdAfter.reset();
        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        const QString path = client.entry().path();
        QVERIFY(QFileInfo::exists(path));
        QVERIFY(client.engine.remove(client.account, kDownload));
        QVERIFY(!QFileInfo::exists(path));
        QVERIFY(!client.engine.remove(client.account, kDownload));
    }

    void missingFileIsFetchedAgain()
    {
        QTemporaryDir root;
        const QByteArray content = fileContent(1000);
        TransferServer server(content);
        Client client(root, server);
        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        QVERIFY(client.start(content));
        QCOMPARE(client.entry().status, DownloadStatus::Ready);
        const QString path = client.entry().path();
        QVERIFY(QFile::remove(path));
        const QFileInfo folder(client.manifest.folder());
        QVERIFY(QDir().rmdir(folder.filePath()));
        QFile blocker(folder.filePath());
        QVERIFY(blocker.open(QIODevice::WriteOnly));
        QVERIFY(!client.start(content));
        QCOMPARE(client.manifest.entries(client.account).size(), 1);
        QVERIFY(blocker.remove());

        QVERIFY(client.start(content));
        QVERIFY(client.waitWhileTransferring());
        QCOMPARE(client.entry().path(), path);
        QCOMPARE(readFile(path), content);
        QCOMPARE(server.requests.size(), 2);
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
        QFile part(entry.partPath());
        QVERIFY(part.open(QIODevice::WriteOnly));
        QVERIFY(part.resize(entry.sizeBytes));
        part.close();
        QElapsedTimer timer;
        timer.start();
        QVERIFY(client.engine.resume(client.account, kDownload));
        QTest::qWait(1);
        QCOMPARE(client.entry().status, DownloadStatus::Transferring);
        client.engine.pause(client.account, kDownload);
        QVERIFY2(timer.elapsed() < 500, qPrintable(QString::number(timer.elapsed())));
        QCOMPARE(client.entry().pauseReason, PauseReason::User);
        QVERIFY(server.requests.isEmpty());
    }

    void freeSpaceOfAFolderThatDoesNotExistYetIsItsParents()
    {
        QTemporaryDir root;
        QVERIFY(TransferEngine::availableBytes(root.filePath(u"not/there/yet"_s)).value_or(0) > 0);
    }
};

QTEST_GUILESS_MAIN(TransferEngineTest)

#include "tst_transfer_engine.moc"
