#include "playback/encoded_track_streams.h"
#include "playback/music_engine.h"

#include "music_fixture.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QSignalSpy>
#include <QStandardPaths>
#include <QTemporaryDir>
#include <QUrlQuery>
#include <QTest>

#include <algorithm>
#include <chrono>
#include <future>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

const auto kAccount = u"https://music.baander.app member-a"_s;

MusicRecovery::Timing fastRecovery()
{
    return {.budgetMs = 400, .firstBackoffMs = 20, .largestBackoffMs = 40, .stepMs = 300, .probeMs = 200};
}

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
    void recordsEveryStartedTrackOnce()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVariantMap first = musicTrack(u"song-1"_s, u"One"_s);
        first.insert(u"albumId"_s, u"album-1"_s);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s,
                                            {first, fixture.twoTracks().at(1), musicTrack(u"song-3"_s, u"Three"_s)}));
        QTRY_COMPARE(fixture.mainBackend->playlist.size(), 3);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.engine.seek(30);
        fixture.engine.pause();
        fixture.engine.resume();
        fixture.mainBackend->emitAdvance();
        fixture.mainBackend->emitAdvance();
        QTRY_COMPARE(fixture.server.plays.size(), 3);
        QTest::qWait(50);
        QCOMPARE(fixture.server.playedIds(), (QStringList{u"song-1"_s, u"song-2"_s, u"song-3"_s}));
        QCOMPARE(fixture.server.plays.first().value(u"albumId"_s).toString(), u"album-1"_s);
        QCOMPARE(fixture.server.plays.first().value(u"platform"_s).toString(), u"desktop"_s);
    }

    void aPausedTrackIsRecordedWhenItPlays()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        fixture.engine.pause();
        QTRY_COMPARE(fixture.mainBackend->loads.size(), 1);
        QTest::qWait(50);
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        QVERIFY(fixture.mainBackend->isPaused());
        QCOMPARE(fixture.server.plays.size(), 0);
        fixture.engine.togglePause();
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_COMPARE(fixture.server.playedIds(), QStringList{u"song-1"_s});
    }

    void playAfterTheQueueEndsRestartsTheLastTrack()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks(), 1));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.size(), 1);
        fixture.mainBackend->emitFinished();
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        fixture.engine.togglePause();
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.mainBackend->loads.size(), 2);
        QVERIFY(fixture.queue.isPlaying());
    }

    void eventsOfAnEarlierTrackDoNotChangeTheCurrentOne()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.threeTracks()));
        QTRY_COMPARE(fixture.mainBackend->playlist.size(), 3);
        const qint64 stale = fixture.mainBackend->playlist.at(1).id;
        fixture.engine.playAt(2);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        emit fixture.mainBackend->fileLoaded(stale);
        emit fixture.mainBackend->endFile(u"error"_s, stale);
        QCOMPARE(fixture.engine.currentIndex(), 2);
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        QVERIFY(!fixture.engine.recovering());
    }

    void reconnectsAtTheHeldPosition()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setRecoveryTiming(fastRecovery());
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(60);
        // The report of the play is still on its way, and the outage would refuse it.
        QTRY_COMPARE(fixture.server.plays.size(), 1);
        fixture.server.down = true;
        fixture.mainBackend->emitFinished(u"error"_s);
        QCOMPARE(fixture.engine.state(), u"loading"_s);
        QVERIFY(fixture.engine.recovering());
        QCOMPARE(fixture.engine.position(), 60.0);
        QTest::qWait(60);
        QCOMPARE(fixture.mainBackend->loads.size(), 1);

        fixture.server.down = false;
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.size(), 2);
        QCOMPARE(fixture.mainBackend->loads.last().start, 60.0);
        // The outage explains the failure, so the track's own file is asked for again.
        QVERIFY(!fixture.server.deliveries.last().contains(u"sourcePlaybackFailed"_s));
        fixture.mainBackend->emitPosition(60.2);
        QVERIFY(fixture.engine.recovering());
        fixture.mainBackend->emitPosition(61);
        QVERIFY(!fixture.engine.recovering());
        QTest::qWait(60);
        QCOMPARE(fixture.server.plays.size(), 1);
    }

    void showsAnErrorAfterTheBudgetAndPlayTriesAgain()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setRecoveryTiming(fastRecovery());
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(60);
        fixture.server.down = true;
        fixture.mainBackend->emitFinished(u"error"_s);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.engine.state(), u"error"_s, 3000);
        QVERIFY(!fixture.engine.recovering());
        QVERIFY(!fixture.engine.errorMessage().isEmpty());

        fixture.server.down = false;
        fixture.engine.togglePause();
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.last().start, 60.0);
    }

    void pausingAndSeekingActOnAnInterruptedTrack()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setRecoveryTiming(fastRecovery());
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(60);
        fixture.server.down = true;
        fixture.mainBackend->emitFinished(u"error"_s);
        fixture.engine.pause();
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        fixture.engine.seek(90);
        fixture.server.down = false;
        QTest::qWait(fastRecovery().budgetMs + 100);
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        QCOMPARE(fixture.mainBackend->loads.size(), 1);
        fixture.engine.resume();
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.last().start, 90.0);
    }

    void aSilentServerCountsAsAnInterruption()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setRecoveryTiming(fastRecovery());
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(20);
        fixture.mainBackend->setPausedForCache(true);
        QTRY_COMPARE(fixture.mainBackend->loads.size(), 2);
        QCOMPARE(fixture.mainBackend->loads.last().start, 20.0);
    }

    void aTrackThatEndsEarlyContinuesWhereItStopped()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setRecoveryTiming(fastRecovery());
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(80);
        fixture.mainBackend->emitFinished();
        QTRY_COMPARE(fixture.mainBackend->loads.size(), 2);
        QCOMPARE(fixture.mainBackend->loads.last().start, 80.0);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        // The file really ends there, although the catalogue says otherwise.
        fixture.mainBackend->emitPosition(81);
        fixture.mainBackend->emitFinished();
        QCOMPARE(fixture.engine.state(), u"idle"_s);
    }

    void aRefusedFileIsAskedForAsAnEncodeOnce()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        fixture.mainBackend->outcome = u"error"_s;
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"error"_s);
        QCOMPARE(fixture.server.deliveries.size(), 2);
        QVERIFY(!fixture.server.deliveries.first().contains(u"sourcePlaybackFailed"_s));
        QVERIFY(fixture.server.deliveries.last().value(u"sourcePlaybackFailed"_s).toBool());
        QCOMPARE(fixture.server.plays.size(), 0);
    }

    void aTrackThatCannotPlayHereSaysWhy()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        fixture.server.incompatibility = u"audio_transcoding_disabled"_s;
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"error"_s);
        QCOMPARE(fixture.engine.errorMessage(), u"This audio needs re-encoding, which is disabled in the server's settings."_s);
        QCOMPARE(fixture.engine.errorReason(), u"audio_transcoding_disabled"_s);
    }

    void withoutASoundOutputNoOtherVersionIsAskedFor()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitFinished(u"no-output"_s);
        QCOMPARE(fixture.engine.state(), u"error"_s);
        QVERIFY(fixture.engine.errorMessage().startsWith(u"No sound output"_s));
        QCOMPARE(fixture.server.deliveries.size(), 1);

        fixture.engine.togglePause();
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
    }

    void anExpiredUrlIsRenewedForTheSameFile()
    {
        MusicFixture fixture;
        QDateTime now = QDateTime::currentDateTimeUtc();
        fixture.engine.setClock([&now] { return now; });
        fixture.engine.setLocalPlayback(true);
        fixture.server.urlExpires = now.addSecs(3600).toSecsSinceEpoch();
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(60);
        now = now.addSecs(7200);
        fixture.server.urlExpires = now.addSecs(3600).toSecsSinceEpoch();
        fixture.mainBackend->emitFinished(u"error"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.server.deliveries.size(), 2);
        QVERIFY(!fixture.server.deliveries.last().contains(u"sourcePlaybackFailed"_s));
        QCOMPARE(fixture.mainBackend->loads.last().start, 60.0);
    }

    void theBoxAsksForAnEncodeWithoutReconnecting()
    {
        MusicFixture fixture;
        fixture.mainBackend->outcome = u"error"_s;
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"error"_s);
        QVERIFY(!fixture.engine.recovering());
        QVERIFY(fixture.server.deliveriesOf(u"song-1"_s).last().value(u"sourcePlaybackFailed"_s).toBool());
        fixture.engine.toggleShuffle();
        fixture.engine.toggleRepeat();
        fixture.engine.setMuted(true);
        QVERIFY(!fixture.engine.shuffle());
        QCOMPARE(fixture.engine.repeat(), u"off"_s);
        QVERIFY(!fixture.engine.muted());
    }

    void shufflePlaysEveryTrackOnce()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVariantList tracks;
        for (int i = 0; i < 8; ++i) tracks.append(musicTrack(u"song-%1"_s.arg(i), u"Track %1"_s.arg(i)));
        fixture.engine.toggleShuffle();
        QVERIFY(fixture.engine.shuffle());
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, tracks, 3));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QList<int> played{fixture.engine.currentIndex()};
        while (fixture.engine.state() == u"playing"_s) {
            const int before = fixture.engine.currentIndex();
            QTRY_VERIFY(fixture.mainBackend->playlist.size() > fixture.mainBackend->current + 1 || played.size() == 8);
            if (played.size() == 8) fixture.mainBackend->emitFinished();
            else fixture.mainBackend->emitAdvance();
            if (fixture.engine.currentIndex() != before) played.append(fixture.engine.currentIndex());
        }
        QCOMPARE(played.first(), 3);
        std::ranges::sort(played);
        QCOMPARE(played, (QList<int>{0, 1, 2, 3, 4, 5, 6, 7}));
    }

    void repeatModesFollowEachOtherAndReplaceShuffle()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks(), 1));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->playlist.size(), 1);
        fixture.engine.toggleShuffle();
        fixture.engine.toggleRepeat();
        QCOMPARE(fixture.engine.repeat(), u"all"_s);
        QVERIFY(!fixture.engine.shuffle());
        QTRY_COMPARE(fixture.mainBackend->playlist.size(), 3);
        fixture.mainBackend->emitAdvance();
        QCOMPARE(fixture.engine.currentIndex(), 0);

        fixture.engine.toggleRepeat();
        QCOMPARE(fixture.engine.repeat(), u"one"_s);
        QCOMPARE(fixture.mainBackend->playlist.size(), 1);
        const int loads = fixture.mainBackend->loads.size();
        fixture.mainBackend->emitFinished();
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.currentIndex(), 0);
        QCOMPARE(fixture.mainBackend->loads.size(), loads + 1);

        fixture.engine.toggleRepeat();
        QCOMPARE(fixture.engine.repeat(), u"off"_s);
        fixture.engine.next();
        QTRY_COMPARE(fixture.engine.currentIndex(), 1);
    }

    void previousRestartsATrackThatHasPlayedForAWhile()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks(), 1));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(5);
        fixture.engine.previous();
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.mainBackend->seeks, QList<double>{0.0});
        fixture.mainBackend->emitPosition(1);
        fixture.engine.previous();
        QCOMPARE(fixture.engine.currentIndex(), 0);
    }

    void editingTheQueueKeepsThePlayingTrack()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVariantList tracks = fixture.threeTracks();
        tracks.append(musicTrack(u"song-4"_s, u"Four"_s));
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, tracks, 1));
        QTRY_COMPARE(fixture.mainBackend->playlist.size(), 3);
        const auto idsInPlaylist = [&fixture] {
            QStringList ids;
            for (const QString &url : fixture.mainBackend->playlistUrls()) {
                ids.append(QUrlQuery(QUrl(url)).queryItemValue(u"id"_s));
            }
            return ids;
        };
        QCOMPARE(idsInPlaylist(), (QStringList{u"song-2"_s, u"song-3"_s, u"song-4"_s}));

        QVERIFY(fixture.engine.moveInQueue(3, 0));
        QCOMPARE(fixture.engine.currentIndex(), 2);
        QCOMPARE(fixture.engine.currentTrack().value(u"publicId"_s).toString(), u"song-2"_s);
        QCOMPARE(fixture.mainBackend->loads.size(), 1);
        QTRY_COMPARE(idsInPlaylist(), (QStringList{u"song-2"_s, u"song-3"_s}));

        QVERIFY(fixture.engine.removeFromQueue(0));
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QVERIFY(fixture.engine.removeFromQueue(1));
        QTRY_COMPARE(fixture.engine.currentTrack().value(u"publicId"_s).toString(), u"song-3"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.size(), 2);

        fixture.engine.clearQueue();
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(fixture.engine.currentIndex(), -1);
    }

    void keepsTheQueueAndPreferencesPerAccount()
    {
        QTemporaryDir directory;
        const auto listen = [&directory](MusicFixture &fixture, const QString &account) {
            fixture.engine.setQueueDirectory(directory.path());
            fixture.engine.setLocalPlayback(true);
            fixture.engine.setAccount(account);
        };
        {
            MusicFixture fixture;
            listen(fixture, kAccount);
            QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.threeTracks(), 2));
            fixture.engine.setVolume(0.4);
            fixture.engine.setMuted(true);
            fixture.engine.toggleRepeat();
        }
        MusicFixture restarted;
        listen(restarted, kAccount);
        QCOMPARE(restarted.queue.queue().size(), 3);
        QCOMPARE(restarted.queue.currentIndex(), 2);
        QCOMPARE(restarted.queue.sourceTitle(), u"Album"_s);
        QVERIFY(!restarted.queue.isPlaying());
        QCOMPARE(restarted.engine.state(), u"idle"_s);
        QCOMPARE(restarted.engine.volume(), 0.4);
        QVERIFY(restarted.engine.muted());
        QCOMPARE(restarted.engine.repeat(), u"all"_s);
        restarted.engine.play();
        QTRY_COMPARE(restarted.engine.state(), u"playing"_s);
        QCOMPARE(restarted.engine.currentIndex(), 2);

        restarted.engine.setAccount(u"https://music.baander.app member-b"_s);
        QVERIFY(!restarted.queue.hasQueue());
        QCOMPARE(restarted.engine.state(), u"idle"_s);
        QCOMPARE(restarted.engine.volume(), 1.0);
        QVERIFY(!restarted.engine.muted());
        restarted.engine.setAccount(kAccount);
        QCOMPARE(restarted.queue.queue().size(), 3);
    }

    void theQueueIsAPrivateFileInTheApplicationsData()
    {
        QStandardPaths::setTestModeEnabled(true);
        const QString name = QString::fromLatin1(QCryptographicHash::hash(kAccount.toUtf8(), QCryptographicHash::Sha256).toHex());
        const QString path = QDir(QStandardPaths::writableLocation(QStandardPaths::AppDataLocation)).filePath(u"music-queues/%1.json"_s.arg(name));
        QFile::remove(path);
        auto queue = std::make_unique<PlaybackQueue>();
        MusicQueueStore store;
        store.setQueue(queue.get());
        store.open(kAccount);
        QVERIFY(queue->startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s)}));
        QTRY_VERIFY(QFile::exists(path));
        QCOMPARE(QFile::permissions(path) & (QFile::ReadGroup | QFile::WriteGroup | QFile::ReadOther | QFile::WriteOther), QFile::Permissions());

        // The store outlives a queue without writing an empty one.
        const QDateTime written = QFileInfo(path).lastModified();
        queue.reset();
        store.flush();
        QCOMPARE(QFileInfo(path).lastModified(), written);
        QVERIFY(QFile::remove(path));
    }

    void aMirroredQueueLeavesTheStoredOneAlone()
    {
        QTemporaryDir directory;
        const QVariantList theirs{musicTrack(u"song-8"_s, u"Eight"_s), musicTrack(u"song-9"_s, u"Nine"_s)};
        {
            MusicFixture fixture;
            fixture.engine.setQueueDirectory(directory.path());
            fixture.engine.setLocalPlayback(true);
            fixture.engine.setAccount(kAccount);
            QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks(), 1));
            fixture.engine.stop();

            // Both queues are at the same place, so only the track itself tells them apart.
            QSignalSpy trackChanges(&fixture.queue, &PlaybackQueue::currentIndexChanged);
            fixture.engine.mirrorQueue(theirs, 1, true);
            QVERIFY(!trackChanges.isEmpty());
            QCOMPARE(fixture.queue.currentTitle(), u"Nine"_s);
            QVERIFY(fixture.queue.isPlaying());
            QCOMPARE(fixture.engine.state(), u"idle"_s);
            QCOMPARE(fixture.queue.sourceTitle(), QString());
            // What the program stores while it shows the other queue is still this device's own.
            fixture.engine.setAccount({});
            fixture.engine.setAccount(kAccount);
            QCOMPARE(fixture.queue.currentTitle(), u"Two"_s);

            fixture.engine.mirrorQueue(theirs, 0, true);
            fixture.engine.endMirror(false);
            QCOMPARE(fixture.queue.currentTitle(), u"Two"_s);
            QCOMPARE(fixture.queue.sourceTitle(), u"Album"_s);
            QVERIFY(!fixture.queue.isPlaying());

            fixture.engine.mirrorQueue(theirs, 0, true);
            fixture.engine.endMirror(true);
        }
        MusicFixture next;
        next.engine.setQueueDirectory(directory.path());
        next.engine.setLocalPlayback(true);
        next.engine.setAccount(kAccount);
        QCOMPARE(next.queue.currentTitle(), u"Eight"_s);
    }

    void aQueueFromAnotherDeviceIsNotRecordedAsANewPlay()
    {
        MusicFixture fixture;
        fixture.engine.setLocalPlayback(true);
        QVERIFY(fixture.engine.startQueue(fixture.twoTracks(), 0, 42, false));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.last().start, 42.0);
        fixture.mainBackend->emitAdvance();
        QTRY_COMPARE(fixture.server.playedIds(), QStringList{u"song-2"_s});
    }

    void whoeverHasPlaybackReceivesWhatTheListenerAsks()
    {
        using Action = PlaybackIntent::Action;
        MusicFixture fixture;
        PlaybackAuthority authority;
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setAuthority(&authority);
        QList<PlaybackIntent> intents;
        authority.take(PlaybackAuthority::Owner::Remote, [&](const PlaybackIntent &intent) {
            intents.append(intent);
            return true;
        });
        fixture.engine.mirrorQueue(fixture.threeTracks(), 1, true);

        fixture.engine.togglePause();
        fixture.engine.next();
        fixture.engine.previous();
        fixture.engine.seek(30);
        fixture.engine.setVolume(0.5);
        QVERIFY(fixture.engine.removeFromQueue(1));
        QVERIFY(fixture.engine.removeFromQueue(2));
        fixture.engine.playAt(0);
        fixture.engine.clearQueue();
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks(), 1));

        const QList<Action> expected{Action::TogglePause, Action::Next, Action::Previous, Action::Seek, Action::Volume,
                                     Action::Load, Action::Queue, Action::Load, Action::Queue, Action::Load};
        QCOMPARE(intents.size(), expected.size());
        for (qsizetype i = 0; i < expected.size(); ++i) QCOMPARE(intents.at(i).action, expected.at(i));
        QCOMPARE(intents.at(1).index, 2);
        QCOMPARE(intents.at(2).index, 0);
        QCOMPARE(intents.at(3).value, 30.0);
        // The current track left the queue, so the one behind it takes its place in the same state.
        QCOMPARE(intents.at(5).media.value(u"publicId"_s).toString(), u"song-3"_s);
        QVERIFY(intents.at(5).keepState);
        QCOMPARE(intents.at(6).index, 1);
        QCOMPARE(intents.last().media.value(u"publicId"_s).toString(), u"song-2"_s);
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(fixture.engine.volume(), 1.0);
        QCOMPARE(fixture.mainBackend->loads.size(), 0);

        // The owner's own command reaches the engine.
        const PlaybackAuthority::Driver driver(&authority);
        fixture.engine.setVolume(0.5);
        QCOMPARE(fixture.engine.volume(), 0.5);
    }

    void savesChangedPreferencesOverAnotherClientsVersion()
    {
        MusicFixture fixture;
        fixture.server.preferences = {{u"volume"_s, 0.8}, {u"repeat"_s, u"all"_s}};
        fixture.server.preferencesVersion = 3;
        fixture.engine.setLocalPlayback(true);
        fixture.engine.refreshPreferences();
        QTRY_COMPARE(fixture.engine.volume(), 0.8);
        QCOMPARE(fixture.engine.repeat(), u"all"_s);

        // Another client saves in between, so this one's version is refused once.
        fixture.server.preferences.insert(u"crossfadeEnabled"_s, true);
        fixture.server.preferencesVersion = 9;
        fixture.engine.setVolume(0.3);
        fixture.engine.setMuted(true);
        QTRY_COMPARE_WITH_TIMEOUT(fixture.server.preferenceSaves.size(), 1, 5000);
        const QJsonObject saved = fixture.server.preferenceSaves.first();
        QCOMPARE(saved.value(u"volume"_s).toDouble(), 0.3);
        QVERIFY(saved.value(u"muted"_s).toBool());
        QVERIFY(saved.value(u"crossfadeEnabled"_s).toBool());
        QCOMPARE(saved.value(u"repeat"_s).toString(), u"all"_s);
        QVERIFY(fixture.engine.playerPreferences().crossfadeEnabled);
        QCOMPARE(fixture.engine.volume(), 0.3);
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

    void anInterruptedEncodeIsRequestedAgainFromTheStart()
    {
        MusicFixture fixture;
        fixture.server.encodedIds = {u"song-1"_s};
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setRecoveryTiming(fastRecovery());
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 200)}));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.mainBackend->emitPosition(40);
        // The encode has not arrived whole, so its end is an interruption.
        fixture.mainBackend->emitFinished();
        QTRY_COMPARE(fixture.mainBackend->loads.size(), 2);
        QCOMPARE(fixture.mainBackend->loads.last().url, EncodedTrackStreams::url(u"song-1"_s, true));
        QCOMPARE(fixture.mainBackend->loads.last().start, 40.0);
    }
};

QTEST_GUILESS_MAIN(MusicLocalPlaybackTest)
#include "tst_music_local_playback.moc"
