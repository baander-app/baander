#include "desktop/desktop_downloads.h"

#include "desktop_test_helpers.h"
#include "../downloads/transfer_server.h"

#include <QCryptographicHash>
#include <QFile>
#include <QJSEngine>
#include <QSignalSpy>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::desktop;
using namespace desktop_test;
using baander::downloads::DownloadEntry;
using baander::downloads::DownloadManifest;
using baander::downloads::DownloadStatus;
using baander::downloads::OfflineProgressQueue;

namespace {

const QString kAlice = u"user_00000000000000001"_s;
const QString kBob = u"user_00000000000000002"_s;
const QString kDownload = u"download_000000000001"_s;
const QByteArray kFile = "the bytes of a prepared film";

QString checksum()
{
    return QString::fromLatin1(QCryptographicHash::hash(kFile, QCryptographicHash::Sha256).toHex());
}

/** A Baander server with two members, `alice@…` and `bob@…`, and one prepared download. */
struct Server {
    LocalHttpServer http;
    int fetchedStatus = 200;
    /** Answers to progress reports by video; 200 for a video without one. */
    QHash<QString, int> progressStatus;

    explicit Server(quint16 port = 0)
        : http(port)
    {
        http.setHandler([this](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                const bool bob = request.body.contains("bob@");
                return jsonResponse(200, authResponse(bob ? u"token-bob"_s : u"token-alice"_s, u"refresh"_s,
                                                      profileJson(bob ? kBob : kAlice)));
            }
            if (request.path.endsWith("/file")) return LocalHttpServer::Response{200, {{"ETag", "\"one\""}}, kFile};
            if (request.path.endsWith("/fetched")) return answer(fetchedStatus);
            if (request.path.endsWith("/progress")) {
                return answer(progressStatus.value(QString::fromLatin1(request.path.split('/').at(4)), 200));
            }
            if (request.path == "/api/auth/logout") return answer(200);
            return answer(503);
        });
    }

    static LocalHttpServer::Response answer(int status)
    {
        return status == 200 ? jsonResponse(200, {{u"data"_s, QJsonObject()}}) : apiError(status, u"refused"_s, u"No."_s);
    }

    QList<LocalHttpServer::Request> sent(const QByteArray &suffix) const
    {
        QList<LocalHttpServer::Request> found;
        for (const auto &request : http.requests()) {
            if (request.path.endsWith(suffix)) found.append(request);
        }
        return found;
    }
};

struct Device : Fixture {
    QStringList revealed;

    explicit Device(const QUrl &server) { setServerUrl(server.toString()); }

    QString folder() const { return directory.filePath(u"Videos/Baander"_s); }
    QString statePath() const { return QDir(dataDirectory).filePath(u"downloads.json"_s); }

    DesktopDownloadsOptions downloadOptions(int retryMs = 60'000)
    {
        return {
            .defaultFolder = folder(),
            .freeSpace = [](const QString &) { return std::optional<qint64>(1'000'000); },
            .reveal = [this](const QString &path) { revealed.append(path); },
            .retryInterval = std::chrono::milliseconds(retryMs),
        };
    }
};

QVariantMap serverRow(const QString &id = kDownload)
{
    return {
        {u"id"_s, id},
        {u"video"_s, u"video_000000000000001"_s},
        {u"state"_s, u"ready"_s},
        {u"transferUrl"_s, u"/api/downloads/%1/file?chain=chain&token=token"_s.arg(id)},
        {u"sha256"_s, checksum()},
        {u"fileBytes"_s, double(kFile.size())},
        {u"selection"_s, QVariantMap{{u"original"_s, false}}},
    };
}

const QVariantMap kTitle{{u"title"_s, u"A Film"_s}, {u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie_000000000000001"_s}};

bool waitReady(const DesktopDownloads &downloads, const QString &id = kDownload)
{
    return waitUntil([&] { return downloads.download(id).value(u"status"_s) == u"ready"_s; });
}

QJsonObject bodyOf(const LocalHttpServer::Request &request)
{
    return QJsonDocument::fromJson(request.body).object();
}

bool logout(DesktopAuthController &auth)
{
    auth.logout();
    return waitUntil([&] { return !auth.isAuthenticated() && !auth.isLoading(); });
}

} // namespace

class DesktopDownloadsTest : public QObject
{
    Q_OBJECT

private slots:
    void finishedFileIsConfirmedOnce()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        {
            DesktopDownloads downloads(auth.get(), device.downloadOptions());
            QSignalSpy confirmed(&downloads, &DesktopDownloads::fetchConfirmed);
            QCOMPARE(downloads.account(), (QVariantMap{{u"serverOrigin"_s, server.http.baseUrl().toString()}, {u"userId"_s, kAlice}}));
            QVERIFY(downloads.isOnline());

            QVERIFY(downloads.startTransfer(serverRow(), kTitle));
            QVERIFY(waitReady(downloads));
            QTRY_COMPARE(confirmed.size(), 1);

            const QVariantMap entry = downloads.download(kDownload);
            QCOMPARE(entry.value(u"title"_s).toString(), u"A Film"_s);
            QCOMPARE(entry.value(u"path"_s).toString(), device.folder() + u"/A Film.mp4"_s);
            QVERIFY(!entry.contains(u"url"_s));
            QCOMPARE(downloads.totalBytes(), kFile.size());
            QCOMPARE(downloads.freeBytes(), 1'000'000);

            const auto fetched = server.sent("/fetched");
            QCOMPARE(fetched.size(), 1);
            QCOMPARE(fetched.first().path, "/api/downloads/download_000000000001/fetched");
            QCOMPARE(bodyOf(fetched.first()), (QJsonObject{{u"sha256"_s, checksum()}}));
            QCOMPARE(fetched.first().headers.value("authorization"), "DPoP token-alice");
            QVERIFY(!server.sent("/file").first().headers.contains("authorization"));
        }
        DesktopDownloads restarted(auth.get(), device.downloadOptions());
        QCOMPARE(restarted.download(kDownload).value(u"status"_s).toString(), u"ready"_s);
        QTest::qWait(100);
        QCOMPARE(server.sent("/fetched").size(), 1);
    }

    void titleOfAQueuedDownloadNamesItsFileAfterARestart()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        {
            DesktopDownloads downloads(auth.get(), device.downloadOptions());
            downloads.rememberTitle(kDownload, kTitle);
            QVERIFY(downloads.downloads().isEmpty());
            QVERIFY(downloads.accounts().isEmpty());
        }
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QCOMPARE(downloads.titleOf(kDownload), kTitle);
        QVERIFY(downloads.titleOf(u"download_000000000002"_s).isEmpty());
        QVERIFY(downloads.startTransfer(serverRow()));
        QVERIFY(waitReady(downloads));
        const QVariantMap entry = downloads.download(kDownload);
        QCOMPARE(entry.value(u"title"_s).toString(), u"A Film"_s);
        QCOMPARE(entry.value(u"titleId"_s).toString(), u"movie_000000000000001"_s);
        QCOMPARE(entry.value(u"fileName"_s).toString(), u"A Film.mp4"_s);

        QVERIFY(logout(*auth));
        QVERIFY(login(*auth, u"bob@baander.app"_s));
        QVERIFY(downloads.titleOf(kDownload).isEmpty());
    }

    void deviceCapabilitiesComeFromTheOption()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        DesktopDownloadsOptions options = device.downloadOptions();
        options.deviceCapabilities = [] { return QVariantMap{{u"screenClass"_s, u"desktop"_s}}; };
        DesktopDownloads downloads(auth.get(), options);
        QCOMPARE(downloads.deviceCapabilities(), (QVariantMap{{u"screenClass"_s, u"desktop"_s}}));
        QVERIFY(!downloads.deviceName().isEmpty());
    }

    void undeliveredConfirmationIsRepeated()
    {
        Server server;
        server.fetchedStatus = 503;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        {
            DesktopDownloads downloads(auth.get(), device.downloadOptions());
            QVERIFY(downloads.startTransfer(serverRow(), kTitle));
            QVERIFY(waitUntil([&] { return server.sent("/fetched").size() == 1; }));
        }
        DesktopDownloads downloads(auth.get(), device.downloadOptions(20));
        QSignalSpy confirmed(&downloads, &DesktopDownloads::fetchConfirmed);
        // One attempt at the start, then one per retry interval.
        QVERIFY(waitUntil([&] { return server.sent("/fetched").size() >= 3; }));
        QVERIFY(confirmed.isEmpty());
        server.fetchedStatus = 200;
        QTRY_COMPARE(confirmed.size(), 1);
        const qsizetype sent = server.sent("/fetched").size();
        QTest::qWait(100);
        QCOMPARE(server.sent("/fetched").size(), sent);
    }

    void refusedConfirmationIsNotRepeated()
    {
        Server server;
        server.fetchedStatus = 410;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions(20));
        QSignalSpy confirmed(&downloads, &DesktopDownloads::fetchConfirmed);
        QVERIFY(downloads.startTransfer(serverRow(), kTitle));
        QVERIFY(waitUntil([&] { return server.sent("/fetched").size() == 1; }));
        QTest::qWait(100);
        downloads.sync();
        QTest::qWait(50);
        QCOMPARE(server.sent("/fetched").size(), 1);
        QVERIFY(confirmed.isEmpty());
        QCOMPARE(downloads.download(kDownload).value(u"status"_s).toString(), u"ready"_s);
    }

    void offlineProgressWaitsForItsOwnAccount()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QSignalSpy accountChanged(&downloads, &DesktopDownloads::accountChanged);
        QVERIFY(downloads.startTransfer(serverRow(), kTitle));
        QVERIFY(waitReady(downloads));
        QVERIFY(waitUntil([&] { return server.sent("/fetched").size() == 1; }));

        QVERIFY(logout(*auth));
        QVERIFY(!accountChanged.isEmpty());
        QVERIFY(!downloads.isOnline());
        QCOMPARE(downloads.account().value(u"userId"_s).toString(), kAlice);
        QCOMPARE(downloads.downloads().size(), 1);
        const QDateTime before = QDateTime::currentDateTimeUtc();
        QVERIFY(downloads.reportProgress(kDownload, 61.5, u"pause"_s));
        const QDateTime after = QDateTime::currentDateTimeUtc();

        QVERIFY(login(*auth, u"bob@baander.app"_s));
        QCOMPARE(downloads.account().value(u"userId"_s).toString(), kBob);
        QVERIFY(downloads.isOnline());
        QVERIFY(downloads.downloads().isEmpty());
        QCOMPARE(downloads.accounts().size(), 1);
        QTest::qWait(100);
        QVERIFY(server.sent("/progress").isEmpty());

        QVERIFY(logout(*auth));
        QVERIFY(login(*auth));
        QVERIFY(waitUntil([&] { return server.sent("/progress").size() == 1; }));
        const auto report = server.sent("/progress").first();
        QCOMPARE(report.path, "/api/activity/videos/video_000000000000001/progress");
        QCOMPARE(report.headers.value("authorization"), "DPoP token-alice");
        const QJsonObject body = bodyOf(report);
        QCOMPARE(body.value(u"titleKind"_s).toString(), u"movie"_s);
        QCOMPARE(body.value(u"titleId"_s).toString(), u"movie_000000000000001"_s);
        QCOMPARE(body.value(u"positionSeconds"_s).toDouble(), 61.5);
        QCOMPARE(body.value(u"action"_s).toString(), u"pause"_s);
        const QDateTime observed = QDateTime::fromString(body.value(u"reportedAt"_s).toString(), Qt::ISODateWithMs);
        QVERIFY(observed >= before.addMSecs(-1) && observed <= after);
        QCOMPARE(observed.timeSpec(), Qt::UTC);

        downloads.sync();
        QTest::qWait(100);
        QCOMPARE(server.sent("/progress").size(), 1);
    }

    void refusedProgressIsDroppedAndAFailedDeliveryKept()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        {
            DownloadManifest manifest(device.statePath(), device.folder());
            OfflineProgressQueue queue(manifest);
            const auto alice = *baander::downloads::makeAccount(server.http.baseUrl(), kAlice);
            int minute = 0;
            for (const QString &video : {u"deleted"_s, u"unavailable"_s, u"kept"_s}) {
                QVERIFY(queue.enqueue(alice, {video, u"movie"_s, u"movie"_s, 5, u"end"_s,
                                              QDateTime::currentDateTimeUtc().addSecs(60 * minute++ - 600)}));
            }
        }
        server.progressStatus = {{u"deleted"_s, 404}, {u"unavailable"_s, 503}};
        DesktopDownloads downloads(auth.get(), device.downloadOptions(50));
        QSignalSpy dropped(&downloads, &DesktopDownloads::progressDropped);
        QVERIFY(login(*auth));
        QVERIFY(waitUntil([&] { return server.sent("/progress").size() >= 3; }));
        QCOMPARE(dropped.size(), 1);
        QCOMPARE(dropped.first().first().toString(), u"deleted"_s);
        // The later report waits behind the one that could not be delivered.
        for (const auto &request : server.sent("/progress")) QVERIFY(!request.path.contains("kept"));

        server.progressStatus.clear();
        QVERIFY(waitUntil([&] { return downloads.accounts().isEmpty(); }));
        QCOMPARE(server.sent("/progress").last().path, "/api/activity/videos/kept/progress");
        QCOMPARE(dropped.size(), 1);
    }

    void aReportThatFoundNoServerIsSentWhenItReturns()
    {
        auto server = std::make_unique<Server>();
        const quint16 port = server->http.port();
        Device device(server->http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions(50));
        QSignalSpy dropped(&downloads, &DesktopDownloads::progressDropped);
        QVERIFY(downloads.startTransfer(serverRow(), kTitle));
        QVERIFY(waitReady(downloads));
        QVERIFY(waitUntil([&] { return server->sent("/fetched").size() == 1; }));

        server.reset();
        QVERIFY(downloads.reportProgress(kDownload, 5400, u"end"_s));
        const QDateTime after = QDateTime::currentDateTimeUtc();
        QTest::qWait(150);
        QVERIFY(dropped.isEmpty());

        server = std::make_unique<Server>(port);
        QVERIFY(waitUntil([&] { return server->sent("/progress").size() == 1; }));
        const QJsonObject body = bodyOf(server->sent("/progress").first());
        QCOMPARE(body.value(u"action"_s).toString(), u"end"_s);
        QVERIFY(QDateTime::fromString(body.value(u"reportedAt"_s).toString(), Qt::ISODateWithMs) <= after);
        QTest::qWait(150);
        QCOMPARE(server->sent("/progress").size(), 1);
    }

    void signedOutDeviceShowsTheOnlyAccountOrTheChosenOne()
    {
        Device device(QUrl(u"https://media.baander.app"_s));
        auto auth = device.controller();
        const auto store = [&](const QString &user, const QString &id) {
            DownloadManifest manifest(device.statePath(), device.folder());
            DownloadEntry entry;
            entry.downloadId = id;
            entry.folder = device.folder();
            entry.fileName = id + u".mp4"_s;
            entry.status = DownloadStatus::Paused;
            return manifest.put(*baander::downloads::makeAccount(QUrl(u"https://media.baander.app"_s), user), entry);
        };
        QVERIFY(store(kAlice, u"first"_s));
        {
            DesktopDownloads downloads(auth.get(), device.downloadOptions());
            QCOMPARE(downloads.account().value(u"userId"_s).toString(), kAlice);
            QVERIFY(!downloads.isOnline());
            QCOMPARE(downloads.downloads().size(), 1);
            QSignalSpy failed(&downloads, &DesktopDownloads::actionFailed);
            QVERIFY(!downloads.startTransfer(serverRow()));
            QCOMPARE(failed.size(), 1);
            QVERIFY(downloads.remove(u"first"_s));
            QTRY_VERIFY(downloads.account().isEmpty());
        }

        QVERIFY(store(kAlice, u"first"_s));
        QVERIFY(store(kBob, u"second"_s));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QVERIFY(downloads.account().isEmpty());
        QVERIFY(downloads.downloads().isEmpty());
        QCOMPARE(downloads.accounts().size(), 2);
        downloads.selectAccount(u"https://media.baander.app"_s, kBob);
        QCOMPARE(downloads.downloads().size(), 1);
        QCOMPARE(downloads.download(u"second"_s).value(u"status"_s).toString(), u"paused"_s);
        QVERIFY(downloads.download(u"first"_s).isEmpty());
    }

    void newFolderIsUsedForLaterDownloadsOnly()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QSignalSpy failed(&downloads, &DesktopDownloads::actionFailed);
        QSignalSpy changed(&downloads, &DesktopDownloads::folderChanged);
        QVERIFY(downloads.startTransfer(serverRow(), kTitle));
        QVERIFY(waitReady(downloads));

        const QString other = device.directory.filePath(u"My 50% films"_s);
        QVERIFY(downloads.setFolder(QUrl::fromLocalFile(other)));
        QCOMPARE(downloads.folder(), other);
        QCOMPARE(changed.size(), 1);
        QVERIFY(QDir(other).isEmpty());
        QVERIFY(downloads.startTransfer(serverRow(u"download_000000000002"_s), kTitle));
        QVERIFY(waitReady(downloads, u"download_000000000002"_s));
        QCOMPARE(downloads.download(u"download_000000000002"_s).value(u"path"_s).toString(), other + u"/A Film.mp4"_s);
        QCOMPARE(downloads.download(kDownload).value(u"path"_s).toString(), device.folder() + u"/A Film.mp4"_s);
        QCOMPARE(downloads.totalBytes(), 2 * kFile.size());
        QVERIFY(failed.isEmpty());

        // Below a file rather than in a read-only folder, because CI runs as root.
        const QUrl belowAFile = QUrl::fromLocalFile(other + u"/A Film.mp4/more"_s);
        for (const QUrl &unusable : {QUrl(u"https://baander.app/videos"_s), QUrl(u"relative"_s), belowAFile}) {
            failed.clear();
            QVERIFY(!downloads.setFolder(unusable));
            QCOMPARE(failed.size(), 1);
            QVERIFY(!failed.first().first().toString().isEmpty());
            QCOMPARE(downloads.folder(), other);
        }
    }

    void removedAndMissingFiles()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QSignalSpy failed(&downloads, &DesktopDownloads::actionFailed);
        QVERIFY(downloads.startTransfer(serverRow(), kTitle));
        QVERIFY(waitReady(downloads));
        const QString path = downloads.download(kDownload).value(u"path"_s).toString();
        QVERIFY(downloads.reveal(kDownload));
        QCOMPARE(device.revealed, QStringList{path});

        QVERIFY(QFile::rename(path, path + u".away"_s));
        downloads.refresh();
        QCOMPARE(downloads.download(kDownload).value(u"status"_s).toString(), u"missing"_s);
        QCOMPARE(downloads.totalBytes(), 0);
        QVERIFY(!downloads.reveal(kDownload));
        QCOMPARE(failed.size(), 1);
        QCOMPARE(device.revealed.size(), 1);
        QVERIFY(QFile::rename(path + u".away"_s, path));
        downloads.refresh();
        QCOMPARE(downloads.download(kDownload).value(u"status"_s).toString(), u"ready"_s);

        QSignalSpy storage(&downloads, &DesktopDownloads::storageChanged);
        QVERIFY(downloads.remove(kDownload));
        QTRY_VERIFY(downloads.downloads().isEmpty());
        QVERIFY(!QFile::exists(path));
        QCOMPARE(downloads.totalBytes(), 0);
        QCOMPARE(storage.size(), 1);
        QVERIFY(!downloads.remove(kDownload));
        QCOMPARE(failed.size(), 2);
    }

    void arrivingBytesDoNotReplaceTheList()
    {
        TransferServer files(QByteArray(400'000, 'x'));
        files.holdAfter = 100'000;
        Device device(files.origin());
        auto auth = device.controller();
        {
            DownloadManifest manifest(device.statePath(), device.folder());
            DownloadEntry entry;
            entry.downloadId = kDownload;
            entry.folder = device.folder();
            entry.fileName = u"A Film.mp4"_s;
            entry.url = files.origin().resolved(QUrl(u"/file"_s));
            entry.sha256 = QString::fromLatin1(QCryptographicHash::hash(files.content, QCryptographicHash::Sha256).toHex());
            entry.status = DownloadStatus::Paused;
            entry.sizeBytes = files.content.size();
            QVERIFY(QDir().mkpath(entry.folder));
            QVERIFY(manifest.put(*baander::downloads::makeAccount(files.origin(), kAlice), entry));
        }
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QVERIFY(downloads.resume(kDownload));
        QTRY_COMPARE(downloads.download(kDownload).value(u"status"_s).toString(), u"transferring"_s);
        QVERIFY(waitUntil([&] { return QFileInfo(device.folder() + u"/A Film.mp4.part"_s).size() == 100'000; }));
        QTest::qWait(300);

        QSignalSpy rows(&downloads, &DesktopDownloads::downloadsChanged);
        QSignalSpy progress(&downloads, &DesktopDownloads::transferProgress);
        qint64 shown = 0;
        qsizetype replaced = -1;
        connect(&downloads, &DesktopDownloads::transferProgress, this, [&] {
            shown = downloads.download(kDownload).value(u"receivedBytes"_s).toLongLong();
            replaced = rows.size();
        }, Qt::SingleShotConnection);
        files.release();
        QTRY_VERIFY(!progress.isEmpty());
        QCOMPARE(progress.first().at(0).toString(), kDownload);
        QVERIFY(progress.first().at(1).toLongLong() > 100'000);
        QCOMPARE(progress.first().at(2).toLongLong(), 400'000);
        QCOMPARE(shown, progress.first().at(1).toLongLong());
        QCOMPARE(replaced, 0);
        QVERIFY(waitReady(downloads));
        QCOMPARE(downloads.totalBytes(), 400'000);
        QVERIFY(files.requests.first().headers.value("authorization").isEmpty());
    }

    void acceptsAServerRowFromJavaScript()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QJSEngine engine;
        QJSEngine::setObjectOwnership(&downloads, QJSEngine::CppOwnership);
        engine.globalObject().setProperty(u"desktopDownloads"_s, engine.newQObject(&downloads));
        const QString row = QString::fromUtf8(QJsonDocument(QJsonObject::fromVariantMap(serverRow())).toJson());
        const QJSValue started = engine.evaluate(
            u"desktopDownloads.startTransfer(%1, {title: 'A Film', titleKind: 'movie', titleId: 'movie_000000000000001'})"_s.arg(row));
        QVERIFY2(started.toBool(), qPrintable(started.toString()));
        QVERIFY(waitReady(downloads));
        QCOMPARE(engine.evaluate(u"desktopDownloads.downloads[0].sizeBytes"_s).toInt(), kFile.size());
        QCOMPARE(engine.evaluate(u"desktopDownloads.totalBytes + 1"_s).toInt(), kFile.size() + 1);
        QCOMPARE(engine.evaluate(u"desktopDownloads.deviceId"_s).toString(),
                 baander::core::DeviceIdentity(device.dataDirectory).id());
    }
};

QTEST_GUILESS_MAIN(DesktopDownloadsTest)

#include "tst_desktop_downloads.moc"
