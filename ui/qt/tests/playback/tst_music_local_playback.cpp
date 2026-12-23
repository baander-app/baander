#include "playback/encoded_track_streams.h"
#include "playback/music_engine.h"

#include "music_fixture.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QStandardPaths>
#include <QTest>

#include <algorithm>
#include <chrono>
#include <future>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

const auto kAccount = u"https://music.baander.app member-a"_s;

/** Reads a stream as mpv does, on a thread of its own, while this thread serves the network. */
QByteArray readAll(const std::shared_ptr<MediaByteStream> &stream)
{
    auto reading = std::async(std::launch::async, [stream] {
        QByteArray all;
        char buffer[4096];
        for (qint64 count = stream->read(buffer, sizeof buffer); count > 0;
             count = stream->read(buffer, sizeof buffer)) {
            all.append(buffer, count);
        }
        return all;
    });
    while (reading.wait_for(std::chrono::seconds(0)) != std::future_status::ready) QTest::qWait(5);
    return reading.get();
}

} // namespace

class MusicLocalPlaybackTest : public QObject
{
    Q_OBJECT

private slots:
    void theQueueIsAPrivateFileInTheApplicationsData()
    {
        QStandardPaths::setTestModeEnabled(true);
        const QString name = QString::fromLatin1(QCryptographicHash::hash(kAccount.toUtf8(), QCryptographicHash::Sha256).toHex());
        const QString path = QDir(QStandardPaths::writableLocation(QStandardPaths::AppDataLocation)).filePath(u"music-queues/%1.json"_s.arg(name));
        QFile::remove(path);
        auto queue = std::make_unique<PlaybackQueue>();
        MusicEngine engine;
        engine.setBackend(std::make_unique<FakeMusicBackend>());
        engine.setQueue(queue.get());
        engine.setLocalPlayback(true);
        engine.setAccount(kAccount);
        QVERIFY(queue->startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s)}));
        QTRY_VERIFY(QFile::exists(path));
        QCOMPARE(QFile::permissions(path) & (QFile::ReadGroup | QFile::WriteGroup | QFile::ReadOther | QFile::WriteOther), QFile::Permissions());

        // The engine outlives a queue without writing an empty one.
        const QDateTime written = QFileInfo(path).lastModified();
        queue.reset();
        engine.setAccount({});
        QCOMPARE(QFileInfo(path).lastModified(), written);
        QVERIFY(QFile::remove(path));
    }

    void encodedTracksStreamThroughTheClientWithNewProofs()
    {
        MusicFixture fixture;
        fixture.server.encodedIds = {u"song-1"_s, u"song-2"_s};
        fixture.server.encodedBody = QByteArray(200'000, 'e');
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.mainBackend->playlist.size(), 2);
        const QStringList urls = fixture.mainBackend->playlistUrls();
        QVERIFY(std::ranges::all_of(urls, &EncodedTrackStreams::handles));
        for (const QString &url : urls) {
            const auto stream = fixture.mainBackend->streamOpener(url);
            QVERIFY(stream != nullptr);
            QCOMPARE(readAll(stream), fixture.server.encodedBody);
            QCOMPARE(stream->size(), fixture.server.encodedBody.size());
            QCOMPARE(stream->seek(199'990), 199'990);
            QCOMPARE(readAll(stream).size(), 10);
        }
        QSet<QByteArray> proofs;
        int requests = 0;
        for (const LocalHttpServer::Request &request : fixture.server.http.requests()) {
            if (request.path != "/api/stream/track") continue;
            ++requests;
            QVERIFY(request.target.contains("format=opus"));
            QCOMPARE(request.headers.value("authorization"), QByteArrayLiteral("DPoP access"));
            proofs.insert(request.headers.value("dpop"));
        }
        QCOMPARE(requests, 2);
        QCOMPARE(proofs.size(), 2);
    }

};

QTEST_GUILESS_MAIN(MusicLocalPlaybackTest)
#include "tst_music_local_playback.moc"
