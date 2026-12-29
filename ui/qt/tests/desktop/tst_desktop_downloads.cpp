#include "desktop/desktop_client.h"
#include "desktop/desktop_downloads.h"
#include "desktop/desktop_live.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include "baander/client/party/party_client.h"

#include "desktop_test_helpers.h"
#include "../downloads/transfer_server.h"

#include <QCryptographicHash>
#include <QFile>
#include <QSignalSpy>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::desktop;
using namespace desktop_test;
using namespace baander::core;
namespace client = baander::client;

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
    /** Answers to progress reports by video; 200 for a video without one. */
    QHash<QString, int> progressStatus;

    Server()
    {
        http.setHandler([this](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                const bool bob = request.body.contains("bob@");
                return jsonResponse(200, authResponse(bob ? u"token-bob"_s : u"token-alice"_s, u"refresh"_s,
                                                      profileJson(bob ? kBob : kAlice)));
            }
            if (request.path.endsWith("/file")) return LocalHttpServer::Response{200, {{"ETag", "\"one\""}}, kFile};
            if (request.path.endsWith("/fetched")) return answer(200);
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

    DesktopDownloadsOptions downloadOptions()
    {
        return {
            .defaultFolder = folder(),
            .freeSpace = [](const QString &) { return std::optional<qint64>(1'000'000); },
            .reveal = [this](const QString &path) { revealed.append(path); },
        };
    }
};

client::Json serverRow(const QString &id = kDownload)
{
    return jsonToCore(QJsonObject{
        {u"id"_s, id},
        {u"video"_s, u"video_000000000000001"_s},
        {u"state"_s, u"ready"_s},
        {u"transferUrl"_s, u"/api/downloads/%1/file?chain=chain&token=token"_s.arg(id)},
        {u"sha256"_s, checksum()},
        {u"fileBytes"_s, double(kFile.size())},
        {u"selection"_s, QJsonObject{{u"original"_s, false}}},
    });
}

const client::DownloadTitle kTitle{.kind = "movie", .id = "movie_000000000000001", .name = "A Film"};

bool start(DesktopDownloads &downloads, const QString &id = kDownload)
{
    return downloads.core().start(serverRow(id), kTitle).has_value();
}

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
            int confirmed = 0;
            const client::Connection counting = downloads.core().confirmed.connect([&confirmed](const std::string &) { ++confirmed; });
            QCOMPARE(downloads.account(), (QVariantMap{{u"serverOrigin"_s, server.http.baseUrl().toString()}, {u"userId"_s, kAlice}}));
            QVERIFY(downloads.isOnline());

            QVERIFY(start(downloads));
            QVERIFY(waitReady(downloads));
            QTRY_COMPARE(confirmed, 1);

            const QVariantMap entry = downloads.download(kDownload);
            QCOMPARE(entry.value(u"title"_s).toString(), u"A Film"_s);
            QCOMPARE(entry.value(u"path"_s).toString(), device.folder() + u"/A Film.mp4"_s);
            QVERIFY(!entry.contains(u"url"_s));
            QCOMPARE(downloads.core().storedBytes(), kFile.size());
            QCOMPARE(downloads.core().freeBytes(), 1'000'000);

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
            downloads.core().rememberTitle(toCore(kDownload), kTitle);
            QVERIFY(downloads.core().rows().empty());
            QVERIFY(downloads.accounts().isEmpty());
        }
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QVERIFY(downloads.core().titleOf(toCore(kDownload)) == kTitle);
        QVERIFY(!downloads.core().titleOf("download_000000000002"));
        QVERIFY(downloads.core().start(serverRow()));
        QVERIFY(waitReady(downloads));
        const QVariantMap entry = downloads.download(kDownload);
        QCOMPARE(entry.value(u"title"_s).toString(), u"A Film"_s);
        QCOMPARE(entry.value(u"titleId"_s).toString(), u"movie_000000000000001"_s);
        QCOMPARE(entry.value(u"fileName"_s).toString(), u"A Film.mp4"_s);

        QVERIFY(logout(*auth));
        QVERIFY(login(*auth, u"bob@baander.app"_s));
        QVERIFY(!downloads.core().titleOf(toCore(kDownload)));
    }

    void thisComputerSaysWhatItPlaysNow()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        DesktopDownloadsOptions options = device.downloadOptions();
        QString screen = u"desktop"_s;
        options.deviceCapabilities = [&screen] { return QVariantMap{{u"screenClass"_s, screen}}; };
        DesktopDownloads downloads(auth.get(), options);
        const client::DownloadDevice computer = downloads.device();
        QCOMPARE(toQt(computer.id), DeviceIdentity(device.dataDirectory).id());
        QVERIFY(!computer.name.empty());
        QCOMPARE(computer.capabilities()["screenClass"].string(), "desktop");
        screen = u"television"_s;
        QCOMPARE(computer.capabilities()["screenClass"].string(), "television");
    }

    void offlineProgressWaitsForItsOwnAccount()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QSignalSpy accountChanged(&downloads, &DesktopDownloads::accountChanged);
        QVERIFY(start(downloads));
        QVERIFY(waitReady(downloads));
        QVERIFY(waitUntil([&] { return server.sent("/fetched").size() == 1; }));

        QVERIFY(logout(*auth));
        QVERIFY(!accountChanged.isEmpty());
        QVERIFY(!downloads.isOnline());
        QCOMPARE(downloads.account().value(u"userId"_s).toString(), kAlice);
        QCOMPARE(downloads.core().rows().size(), 1);
        const QDateTime before = QDateTime::currentDateTimeUtc();
        QVERIFY(downloads.reportProgress(kDownload, 61.5, u"pause"_s));
        const QDateTime after = QDateTime::currentDateTimeUtc();

        QVERIFY(login(*auth, u"bob@baander.app"_s));
        QCOMPARE(downloads.account().value(u"userId"_s).toString(), kBob);
        QVERIFY(downloads.isOnline());
        QVERIFY(downloads.core().rows().empty());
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

    void aSignedOutDeviceShowsTheAccountThatIsChosen()
    {
        Server server;
        server.progressStatus.insert(u"video_000000000000001"_s, 404);
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QSignalSpy failed(&downloads, &DesktopDownloads::actionFailed);
        QSignalSpy dropped(&downloads, &DesktopDownloads::progressDropped);
        QVERIFY(downloads.account().isEmpty());
        const auto refused = downloads.core().start(serverRow());
        QVERIFY(!refused);
        QCOMPARE(refused.error().message, "Sign in to fetch this download.");
        QVERIFY(failed.isEmpty());

        QVERIFY(login(*auth));
        QVERIFY(start(downloads));
        QVERIFY(waitReady(downloads));
        QVERIFY(logout(*auth));
        QVERIFY(login(*auth, u"bob@baander.app"_s));
        QVERIFY(start(downloads, u"download_000000000002"_s));
        QVERIFY(waitReady(downloads, u"download_000000000002"_s));
        QVERIFY(downloads.reportProgress(u"download_000000000002"_s, 5, u"pause"_s));
        QTRY_COMPARE(dropped.size(), 1);
        QCOMPARE(dropped.first().first().toString(), u"video_000000000000001"_s);

        QVERIFY(logout(*auth));
        QVERIFY(downloads.account().isEmpty());
        QVERIFY(downloads.core().rows().empty());
        QCOMPARE(downloads.accounts().size(), 2);
        downloads.selectAccount(server.http.baseUrl().toString(), kAlice);
        QCOMPARE(downloads.account().value(u"userId"_s).toString(), kAlice);
        QCOMPARE(downloads.core().rows().size(), 1);
        QVERIFY(!downloads.download(kDownload).isEmpty());
        QVERIFY(downloads.download(u"download_000000000002"_s).isEmpty());
    }

    void newFolderIsUsedForLaterDownloadsOnly()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QSignalSpy failed(&downloads, &DesktopDownloads::actionFailed);
        int changed = 0;
        const client::Connection counting = downloads.core().folderChanged.connect([&changed] { ++changed; });
        QVERIFY(start(downloads));
        QVERIFY(waitReady(downloads));

        const QString other = device.directory.filePath(u"My 50% films"_s);
        QVERIFY(downloads.setFolder(QUrl::fromLocalFile(other)));
        QCOMPARE(toQt(downloads.core().folder()), other);
        QCOMPARE(changed, 1);
        QVERIFY(QDir(other).isEmpty());
        QVERIFY(start(downloads, u"download_000000000002"_s));
        QVERIFY(waitReady(downloads, u"download_000000000002"_s));
        QCOMPARE(downloads.download(u"download_000000000002"_s).value(u"path"_s).toString(), other + u"/A Film.mp4"_s);
        QCOMPARE(downloads.download(kDownload).value(u"path"_s).toString(), device.folder() + u"/A Film.mp4"_s);
        QCOMPARE(downloads.core().storedBytes(), 2 * kFile.size());
        QVERIFY(failed.isEmpty());

        // Below a file rather than in a read-only folder, because CI runs as root.
        const QUrl belowAFile = QUrl::fromLocalFile(other + u"/A Film.mp4/more"_s);
        for (const QUrl &unusable : {QUrl(u"https://baander.app/videos"_s), QUrl(u"relative"_s), belowAFile}) {
            failed.clear();
            QVERIFY(!downloads.setFolder(unusable));
            QCOMPARE(failed.size(), 1);
            QVERIFY(!failed.first().first().toString().isEmpty());
            QCOMPARE(toQt(downloads.core().folder()), other);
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
        QVERIFY(start(downloads));
        QVERIFY(waitReady(downloads));
        const QString path = downloads.download(kDownload).value(u"path"_s).toString();
        QVERIFY(downloads.reveal(kDownload));
        QCOMPARE(device.revealed, QStringList{path});

        QVERIFY(QFile::rename(path, path + u".away"_s));
        downloads.refresh();
        QCOMPARE(downloads.download(kDownload).value(u"status"_s).toString(), u"missing"_s);
        QCOMPARE(downloads.core().storedBytes(), 0);
        QVERIFY(!downloads.reveal(kDownload));
        QCOMPARE(failed.size(), 1);
        QCOMPARE(device.revealed.size(), 1);
        QVERIFY(QFile::rename(path + u".away"_s, path));
        downloads.refresh();
        QCOMPARE(downloads.download(kDownload).value(u"status"_s).toString(), u"ready"_s);

        int storage = 0;
        const client::Connection counting = downloads.core().storageChanged.connect([&storage] { ++storage; });
        QVERIFY(downloads.core().remove(toCore(kDownload)));
        QTRY_VERIFY(downloads.core().rows().empty());
        QVERIFY(!QFile::exists(path));
        QCOMPARE(downloads.core().storedBytes(), 0);
        QCOMPARE(storage, 1);
        QVERIFY(!downloads.core().remove(toCore(kDownload)));
        QCOMPARE(failed.size(), 1);
    }

    void arrivingBytesDoNotReplaceTheList()
    {
        TransferServer files(QByteArray(400'000, 'x'));
        files.holdAfter = 100'000;
        Device device(files.origin());
        auto auth = device.controller();
        {
            QtPrivateStorage storage(device.dataDirectory);
            QtFiles disk;
            QtLog log;
            client::DownloadManifest manifest(appLoop(), storage, disk, log, toCore(device.folder()));
            client::DownloadEntry entry;
            entry.downloadId = toCore(kDownload);
            entry.folder = toCore(device.folder());
            entry.fileName = "A Film.mp4";
            entry.url = toCore(files.origin().resolved(QUrl(u"/file"_s)).toString());
            entry.sha256 = QCryptographicHash::hash(files.content, QCryptographicHash::Sha256).toHex().toStdString();
            entry.status = client::DownloadStatus::Paused;
            entry.sizeBytes = files.content.size();
            QVERIFY(QDir().mkpath(device.folder()));
            QVERIFY(manifest.put(*client::downloadAccount(*urlToCore(files.origin()), toCore(kAlice)), entry));
        }
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        QVERIFY(downloads.resume(kDownload));
        QTRY_COMPARE(downloads.download(kDownload).value(u"status"_s).toString(), u"transferring"_s);
        QVERIFY(waitUntil([&] { return QFileInfo(device.folder() + u"/A Film.mp4.part"_s).size() == 100'000; }));
        QTest::qWait(300);

        int rows = 0;
        const client::Connection counting = downloads.core().rowsChanged.connect([&rows] { ++rows; });
        struct Progress { std::string id; std::int64_t received; std::int64_t size; qint64 shown; int replaced; };
        std::optional<Progress> first;
        const client::Connection following = downloads.core().progressed.connect([&](const std::string &id, std::int64_t received, std::int64_t size) {
            if (!first) first = Progress{id, received, size, downloads.download(kDownload).value(u"receivedBytes"_s).toLongLong(), rows};
        });
        files.release();
        QTRY_VERIFY(first);
        QCOMPARE(toQt(first->id), kDownload);
        QVERIFY(first->received > 100'000);
        QCOMPARE(first->size, 400'000);
        QCOMPARE(first->shown, first->received);
        QCOMPARE(first->replaced, 0);
        QVERIFY(waitReady(downloads));
        QCOMPARE(downloads.core().storedBytes(), 400'000);
        QVERIFY(files.requests.first().headers.value("authorization").isEmpty());
    }

    void theOriginalFileOfAnIssueGoesWhereThePersonChose()
    {
        Server server;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        DesktopDownloads downloads(auth.get(), device.downloadOptions());
        DesktopLive live(auth.get());
        client::PartyClient party(appLoop());
        const DesktopClient desktop(auth.get(), &live, &downloads, &party);

        const QString path = device.directory.filePath(u"Harbour Weekly, 31 December 2026.pdf"_s);
        const auto save = [&] {
            std::optional<client::NamedOutcome> outcome;
            const client::Connection saving = desktop.registry().call("reading.saveFile",
                {.parameters = client::Json::object({{"issueId", "winter"}, {"path", toCore(path)}})},
                [&outcome](client::NamedOutcome reply) { outcome = std::move(reply); });
            waitUntil([&outcome] { return outcome.has_value(); });
            return outcome.value_or(client::refused("silent", "Nothing was heard."));
        };
        QVERIFY(save());
        QFile file(path);
        QVERIFY(file.open(QIODevice::ReadOnly));
        QCOMPARE(file.readAll(), kFile);
        file.close();
        const auto asked = server.sent("/api/reading/issues/winter/file");
        QCOMPARE(asked.size(), 1);
        QCOMPARE(asked.first().headers.value("authorization"), "DPoP token-alice");

        QVERIFY(logout(*auth));
        QVERIFY(!save());
        QVERIFY(!QFile::exists(path));
    }
};

QTEST_GUILESS_MAIN(DesktopDownloadsTest)

#include "tst_desktop_downloads.moc"
