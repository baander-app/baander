#include "downloads/download_manifest.h"
#include "downloads/offline_progress_queue.h"

#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::downloads;

namespace {

const QUrl kServer(u"https://media.baander.app"_s);
const QFileDevice::Permissions kOwnerOnly = QFileDevice::ReadOwner | QFileDevice::WriteOwner;

Account member(int number)
{
    return *makeAccount(kServer, u"member_%1"_s.arg(number, 14, 10, '0'_L1));
}

DownloadEntry entryNamed(const QString &id, const QString &folder)
{
    DownloadEntry entry;
    entry.downloadId = id;
    entry.videoPublicId = u"video_000000000000001"_s;
    entry.titleKind = u"episode"_s;
    entry.titleId = u"episode_0000000000001"_s;
    entry.title = u"Pilot"_s;
    entry.folder = folder;
    entry.fileName = id + u".mp4"_s;
    entry.url = QUrl(u"https://media.baander.app/api/downloads/x/file?chain=a%2Bb&token=c%2Fd"_s);
    entry.original = true;
    entry.sha256 = QString(64, 'a'_L1);
    entry.status = DownloadStatus::Ready;
    entry.sizeBytes = 5'000'000'000;
    entry.receivedBytes = 5'000'000'000;
    entry.etag = "\"etag\"";
    entry.confirmationPending = true;
    entry.createdAt = entry.updatedAt = QDateTime::fromString(u"2026-12-22T10:00:00.123Z"_s, Qt::ISODateWithMs);
    return entry;
}

ProgressReport reportFor(const QString &video, const QString &time, double position)
{
    return {video, u"movie"_s, u"movie_000000000000001"_s, position, u"pause"_s,
            QDateTime::fromString(time, Qt::ISODateWithMs)};
}

QList<double> positions(const QList<ProgressReport> &reports)
{
    QList<double> found;
    for (const ProgressReport &report : reports) found.append(report.positionSeconds);
    return found;
}

QStringList damagedCopies(const QTemporaryDir &root)
{
    return QDir(root.path()).entryList({u"downloads.json.damaged-*"_s}, QDir::Files);
}

} // namespace

class DownloadManifestTest : public QObject
{
    Q_OBJECT

private slots:
    void entriesSurviveARestart()
    {
        QTemporaryDir root;
        const QString path = root.filePath(u"downloads.json"_s);
        const DownloadEntry stored = entryNamed(u"one"_s, root.path());
        {
            DownloadManifest manifest(path, u"/videos"_s);
            QVERIFY(manifest.put(member(1), stored));
            QVERIFY(manifest.setFolder(u"/other"_s));
        }
        const DownloadManifest manifest(path, u"/videos"_s);
        QCOMPARE(manifest.folder(), u"/other"_s);
        const DownloadEntry loaded = manifest.entry(member(1), u"one"_s).value();
        QCOMPARE(loaded.url, stored.url);
        QCOMPARE(loaded.path(), stored.path());
        QCOMPARE(loaded.title, stored.title);
        QCOMPARE(loaded.titleKind, stored.titleKind);
        QCOMPARE(loaded.titleId, stored.titleId);
        QCOMPARE(loaded.videoPublicId, stored.videoPublicId);
        QCOMPARE(loaded.original, stored.original);
        QCOMPARE(loaded.sha256, stored.sha256);
        QCOMPARE(loaded.status, stored.status);
        QCOMPARE(loaded.sizeBytes, stored.sizeBytes);
        QCOMPARE(loaded.receivedBytes, stored.receivedBytes);
        QCOMPARE(loaded.etag, stored.etag);
        QCOMPARE(loaded.confirmationPending, stored.confirmationPending);
        QCOMPARE(loaded.createdAt, stored.createdAt);
    }

    void stateFileIsPrivateAfterEveryWrite()
    {
        QTemporaryDir root;
        const QString path = root.filePath(u"downloads.json"_s);
        DownloadManifest manifest(path, root.path());
        QVERIFY(manifest.put(member(1), entryNamed(u"one"_s, root.path())));
        const auto mode = [&path] {
            return QFileInfo(path).permissions() & ~(QFileDevice::ReadUser | QFileDevice::WriteUser);
        };
        QCOMPARE(mode(), kOwnerOnly);
        QVERIFY(manifest.put(member(1), entryNamed(u"two"_s, root.path())));
        QCOMPARE(mode(), kOwnerOnly);
    }

    void transferOfAnEndedProcessLoadsAsInterrupted()
    {
        QTemporaryDir root;
        const QString path = root.filePath(u"downloads.json"_s);
        DownloadEntry entry = entryNamed(u"one"_s, root.path());
        entry.status = DownloadStatus::Transferring;
        entry.receivedBytes = 0;
        QVERIFY(DownloadManifest(path, root.path()).put(member(1), entry));
        QFile part(entry.partPath());
        QVERIFY(part.open(QIODevice::WriteOnly));
        part.write("1234567");
        part.close();

        const DownloadEntry loaded = DownloadManifest(path, root.path()).entry(member(1), u"one"_s).value();
        QCOMPARE(loaded.status, DownloadStatus::Paused);
        QCOMPARE(loaded.pauseReason, PauseReason::Interrupted);
        QCOMPARE(loaded.receivedBytes, 7);
    }

    void damagedManifestIsKeptAside_data()
    {
        QTest::addColumn<QByteArray>("contents");
        QTest::newRow("cut short") << QByteArray("{\"version\": 1, \"accounts\": [{\"serverOr");
        QTest::newRow("another version") << QByteArray("{\"version\": 2, \"accounts\": []}");
        QTest::newRow("empty") << QByteArray();
    }

    void damagedManifestIsKeptAside()
    {
        QFETCH(QByteArray, contents);
        QTemporaryDir root;
        const QString path = root.filePath(u"downloads.json"_s);
        QFile file(path);
        QVERIFY(file.open(QIODevice::WriteOnly));
        file.write(contents);
        file.close();
        QVERIFY(file.setPermissions(kOwnerOnly));

        QTest::ignoreMessage(QtWarningMsg, QRegularExpression(u"could not be read in full"_s));
        DownloadManifest manifest(path, root.path());
        QVERIFY(manifest.accounts().isEmpty());
        QVERIFY(manifest.put(member(1), entryNamed(u"one"_s, root.path())));
        QCOMPARE(damagedCopies(root).size(), 1);
        QFile aside(root.filePath(damagedCopies(root).first()));
        QVERIFY(aside.open(QIODevice::ReadOnly));
        QCOMPARE(aside.readAll(), contents);
        QCOMPARE(DownloadManifest(path, root.path()).entries(member(1)).size(), 1);
        QCOMPARE(damagedCopies(root).size(), 1);
    }

    void oneDamagedEntryKeepsTheOthersAndACopy()
    {
        QTemporaryDir root;
        const QString path = root.filePath(u"downloads.json"_s);
        {
            DownloadManifest manifest(path, root.path());
            QVERIFY(manifest.put(member(1), entryNamed(u"one"_s, root.path())));
            QVERIFY(manifest.put(member(1), entryNamed(u"two"_s, root.path())));
        }
        QFile file(path);
        QVERIFY(file.open(QIODevice::ReadWrite));
        QByteArray contents = file.readAll();
        contents.replace("\"downloadId\": \"one\"", "\"downloadId\": \"../1\"");
        file.seek(0);
        file.write(contents);
        file.close();

        QTest::ignoreMessage(QtWarningMsg, QRegularExpression(u"could not be read in full"_s));
        const DownloadManifest manifest(path, root.path());
        QCOMPARE(manifest.entries(member(1)).size(), 1);
        QCOMPARE(manifest.entries(member(1)).first().downloadId, u"two"_s);
        QCOMPARE(damagedCopies(root).size(), 1);
    }

    void accountsAreKeptApart()
    {
        QTemporaryDir root;
        DownloadManifest manifest(root.filePath(u"downloads.json"_s), root.path());
        OfflineProgressQueue queue(manifest);
        const Account elsewhere = *makeAccount(QUrl(u"https://other.baander.app"_s), member(1).userId);
        QVERIFY(manifest.put(member(1), entryNamed(u"one"_s, root.path())));
        QVERIFY(manifest.put(member(2), entryNamed(u"two"_s, root.path())));
        QVERIFY(queue.enqueue(elsewhere, reportFor(u"video"_s, u"2026-12-22T10:00:00Z"_s, 3)));

        QCOMPARE(manifest.entries(member(1)).size(), 1);
        QVERIFY(!manifest.entry(member(1), u"two"_s));
        QVERIFY(!manifest.entry(elsewhere, u"one"_s));
        QVERIFY(queue.pending(member(1)).isEmpty());
        QCOMPARE(queue.pending(elsewhere).size(), 1);
        QCOMPARE(manifest.ownerOf(u"two"_s), member(2));
        QCOMPARE(manifest.accounts(), (QList<Account>{member(1), member(2), elsewhere}));
        QCOMPARE(manifest.usedPaths().size(), 2);

        QVERIFY(manifest.remove(member(2), u"two"_s));
        QCOMPARE(manifest.accounts(), (QList<Account>{member(1), elsewhere}));
    }

    void newerObservationReplacesAnOlderOne()
    {
        QTemporaryDir root;
        const QString path = root.filePath(u"downloads.json"_s);
        {
            DownloadManifest manifest(path, root.path());
            OfflineProgressQueue queue(manifest);
            QVERIFY(queue.enqueue(member(1), reportFor(u"first"_s, u"2026-12-22T11:00:00Z"_s, 20)));
            QVERIFY(queue.enqueue(member(1), reportFor(u"second"_s, u"2026-12-22T10:30:00Z"_s, 30)));
            QVERIFY(queue.enqueue(member(1), reportFor(u"first"_s, u"2026-12-22T10:00:00Z"_s, 10)));
            QCOMPARE(positions(queue.pending(member(1))), (QList<double>{30, 20}));
            QVERIFY(queue.enqueue(member(1), reportFor(u"first"_s, u"2026-12-22T12:00:00Z"_s, 25)));
            QCOMPARE(positions(queue.pending(member(1))), (QList<double>{30, 25}));
        }
        DownloadManifest manifest(path, root.path());
        QCOMPARE(positions(OfflineProgressQueue(manifest).pending(member(1))), (QList<double>{30, 25}));
    }

    void answerSettlesOnlyTheReportItWasFor()
    {
        QTemporaryDir root;
        DownloadManifest manifest(root.filePath(u"downloads.json"_s), root.path());
        OfflineProgressQueue queue(manifest);
        const ProgressReport sent = reportFor(u"video"_s, u"2026-12-22T10:00:00Z"_s, 10);
        const ProgressReport later = reportFor(u"video"_s, u"2026-12-22T10:05:00Z"_s, 300);
        QVERIFY(queue.enqueue(member(1), sent));
        QVERIFY(queue.enqueue(member(1), later));
        queue.settle(member(1), sent);
        QCOMPARE(positions(queue.pending(member(1))), (QList<double>{300}));
        queue.settle(member(1), later);
        QVERIFY(queue.pending(member(1)).isEmpty());
    }

    void malformedReportsAreRefused()
    {
        QTemporaryDir root;
        DownloadManifest manifest(root.filePath(u"downloads.json"_s), root.path());
        OfflineProgressQueue queue(manifest);
        const ProgressReport good = reportFor(u"video"_s, u"2026-12-22T10:00:00Z"_s, 10);
        for (const auto &spoil : {
                 +[](ProgressReport &report) { report.videoPublicId = u"../video"_s; },
                 +[](ProgressReport &report) { report.titleKind = u"season"_s; },
                 +[](ProgressReport &report) { report.titleId.clear(); },
                 +[](ProgressReport &report) { report.positionSeconds = -1; },
                 +[](ProgressReport &report) { report.positionSeconds = qQNaN(); },
                 +[](ProgressReport &report) { report.action = u"seek"_s; },
                 +[](ProgressReport &report) { report.reportedAt = {}; },
             }) {
            ProgressReport report = good;
            spoil(report);
            QVERIFY(!queue.enqueue(member(1), report));
        }
        QVERIFY(queue.pending(member(1)).isEmpty());
    }

    void originsAreNormalized()
    {
        QCOMPARE(urlOrigin(QUrl(u"HTTPS://Media.Baander.app:443/api"_s)), u"https://media.baander.app"_s);
        QCOMPARE(urlOrigin(QUrl(u"http://media.baander.app:8080"_s)), u"http://media.baander.app:8080"_s);
        QCOMPARE(urlOrigin(QUrl(u"http://[::1]:80/"_s)), u"http://[::1]"_s);
        QCOMPARE(urlOrigin(QUrl(u"https://user@media.baander.app"_s)), QString());
        QCOMPARE(urlOrigin(QUrl(u"file:///tmp"_s)), QString());
        QVERIFY(!makeAccount(kServer, u"a/b"_s));
        QVERIFY(!makeAccount(kServer, QString()));
    }

    void fileStemsAreLegalEverywhere()
    {
        QCOMPARE(safeFileStem(u"  Who: What? <1/2> \"x\" "_s), u"Who What 1 2 x"_s);
        QCOMPARE(safeFileStem(u"../..\\escape.."_s), u"escape"_s);
        QCOMPARE(safeFileStem(u"  ...  "_s), u"download"_s);
        QCOMPARE(safeFileStem(u"aux.1"_s), u"download"_s);
        QCOMPARE(safeFileStem(u"Console"_s), u"Console"_s);
        QCOMPARE(safeFileStem(u"千と千尋の神隠し"_s), u"千と千尋の神隠し"_s);
        QCOMPARE(safeFileStem(QString(300, u'千')).toUtf8().size(), 198);
        const QString emoji = safeFileStem(u"🎬"_s.repeated(80));
        QCOMPARE(emoji, u"🎬"_s.repeated(50));
    }
};

QTEST_GUILESS_MAIN(DownloadManifestTest)

#include "tst_download_manifest.moc"
