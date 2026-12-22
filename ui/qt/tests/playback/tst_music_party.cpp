#include "core/playback_authority.h"
#include "playback/music_engine.h"

#include "music_fixture.h"

#include <QSignalSpy>
#include <QTest>
#include <QUrlQuery>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

using Action = PlaybackIntent::Action;

const QString kParty = u"partyFriday0000000001"_s;

struct PartyFixture : MusicFixture
{
    PlaybackAuthority authority;

    PartyFixture()
    {
        engine.setLocalPlayback(true);
        engine.setAuthority(&authority);
        mainBackend->emitDuration(200);
    }

    /** The listener's own second track plays at 42 seconds. */
    bool playOwn()
    {
        queue.startPlaylist(u"album-1"_s, u"Album"_s, threeTracks(), 1);
        if (!QTest::qWaitFor([this] { return engine.state() == u"playing"_s && !engine.isSettling(); })) return false;
        mainBackend->emitPosition(42);
        return true;
    }

    bool loadParty(const QString &song, double position = 0)
    {
        engine.loadPartyTrack(kParty, musicTrack(song, u"Party "_s + song, 200), position);
        return QTest::qWaitFor([this] { return !engine.isSettling(); });
    }
};

} // namespace

class MusicPartyTest : public QObject
{
    Q_OBJECT

private slots:
    void aPartysTrackPlaysBesideTheQueue()
    {
        PartyFixture fixture;
        QVERIFY(fixture.playOwn());
        fixture.engine.pause();
        QVERIFY(fixture.loadParty(u"party-1"_s, 30));

        QVERIFY(fixture.engine.playsForParty());
        QCOMPARE(fixture.engine.currentTrack().value(u"title"_s).toString(), u"Party party-1"_s);
        QCOMPARE(fixture.engine.currentIndex(), -1);
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        QCOMPARE(fixture.mainBackend->loads.last().start, 30.0);
        // Nothing of the listener's own queue follows it.
        QCOMPARE(fixture.mainBackend->playlist.size(), 1);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QCOMPARE(fixture.server.deliveriesOf(u"party-1"_s).last().value(u"party"_s).toString(), kParty);

        fixture.engine.resume();
        fixture.mainBackend->emitPosition(31);
        QCOMPARE(fixture.engine.playhead(), 31.0);
        QTest::qWait(20);
        QCOMPARE(fixture.server.playedIds(), QStringList{u"song-2"_s});
    }

    void theQueueCanBeEditedMeanwhile()
    {
        PartyFixture fixture;
        QVERIFY(fixture.playOwn());
        QVERIFY(fixture.loadParty(u"party-1"_s));
        const qsizetype loads = fixture.mainBackend->loads.size();
        QVERIFY(fixture.engine.removeFromQueue(0));
        QVERIFY(fixture.engine.addToQueue({musicTrack(u"song-9"_s, u"Nine"_s)}));
        QCOMPARE(fixture.queue.queue().size(), 3);
        QCOMPARE(fixture.queue.currentIndex(), 0);
        fixture.engine.clearQueue();
        QVERIFY(!fixture.queue.hasQueue());
        QCOMPARE(fixture.mainBackend->loads.size(), loads);
        QCOMPARE(fixture.engine.currentTrack().value(u"publicId"_s).toString(), u"party-1"_s);
        QCOMPARE(fixture.engine.state(), u"paused"_s);
    }

    void theEndOfThePartyBringsTheOwnTrackBackPaused()
    {
        PartyFixture fixture;
        QVERIFY(fixture.playOwn());
        QVERIFY(fixture.loadParty(u"party-1"_s));
        fixture.engine.setSpeed(1.03);
        QVERIFY(fixture.loadParty(u"party-2"_s));
        QVERIFY(fixture.engine.removeFromQueue(0));
        fixture.engine.endParty(true);
        QTRY_VERIFY(!fixture.engine.isSettling());

        QVERIFY(!fixture.engine.playsForParty());
        QCOMPARE(fixture.engine.currentIndex(), 0);
        QCOMPARE(fixture.engine.currentTrack().value(u"publicId"_s).toString(), u"song-2"_s);
        QCOMPARE(fixture.engine.position(), 42.0);
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        QVERIFY(!fixture.server.deliveriesOf(u"song-2"_s).last().contains(u"party"_s));
        QCOMPARE(fixture.mainBackend->properties.value(u"speed"_s).toString(), u"1"_s);
        fixture.engine.play();
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        // It was recorded when it first started.
        QTest::qWait(20);
        QCOMPARE(fixture.server.playedIds(), QStringList{u"song-2"_s});
    }

    void anOwnTrackThatLeftTheQueueStaysAway()
    {
        PartyFixture fixture;
        QVERIFY(fixture.playOwn());
        QVERIFY(fixture.loadParty(u"party-1"_s));
        QVERIFY(fixture.engine.removeFromQueue(1));
        fixture.engine.endParty(true);
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QVERIFY(fixture.engine.currentTrack().isEmpty());
    }

    void aPartysTrackEndsWithoutTheQueueGoingOn()
    {
        PartyFixture fixture;
        QVERIFY(fixture.playOwn());
        QVERIFY(fixture.loadParty(u"party-1"_s, 199));
        fixture.engine.resume();
        QSignalSpy finished(&fixture.engine, &MusicEngine::playbackFinished);
        fixture.mainBackend->emitPosition(199.9);
        fixture.mainBackend->emitFinished();
        QCOMPARE(finished.size(), 1);
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(fixture.engine.playhead(), 200.0);
        QCOMPARE(fixture.engine.currentTrack().value(u"publicId"_s).toString(), u"party-1"_s);
    }

    void everythingTheListenerAsksIsOfferedWithAnEmptyQueue()
    {
        PartyFixture fixture;
        QVERIFY(fixture.loadParty(u"party-1"_s));
        QList<Action> asked;
        fixture.authority.take(PlaybackAuthority::Owner::Party, [&asked](const PlaybackIntent &intent) {
            asked.append(intent.action);
            return true;
        });
        fixture.engine.play();
        fixture.engine.next();
        fixture.engine.previous();
        fixture.engine.seek(12);
        fixture.engine.togglePause();
        QCOMPARE(asked, (QList<Action>{Action::Play, Action::Next, Action::Previous, Action::Seek, Action::TogglePause}));
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        QCOMPARE(fixture.mainBackend->seeks, QList<double>{});
    }

    void aStartThatIsHeldLeavesTheQueueAsItWas()
    {
        PartyFixture fixture;
        QVERIFY(fixture.playOwn());
        QSignalSpy shown(&fixture.queue, &PlaybackQueue::nowPlayingRequested);
        fixture.authority.watch([&fixture](const PlaybackIntent &intent) {
            if (intent.action != Action::Load) return false;
            fixture.engine.dropStart();
            return true;
        });
        fixture.queue.startPlaylist(u"album-2"_s, u"Other"_s, {musicTrack(u"song-8"_s, u"Eight"_s)}, 0);
        QCOMPARE(fixture.queue.sourceId(), u"album-1"_s);
        QCOMPARE(fixture.queue.queue().size(), 3);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QVERIFY(fixture.queue.isPlaying());
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(shown.size(), 0);
        // The next track comes as if nothing had happened.
        fixture.engine.next();
        QTRY_COMPARE(fixture.engine.currentTrack().value(u"publicId"_s).toString(), u"song-3"_s);
    }

    void aRadioStationIsHeldAndCanStartLater()
    {
        PartyFixture fixture;
        QList<PlaybackIntent> held;
        fixture.authority.watch([&held](const PlaybackIntent &intent) {
            held.append(intent);
            return true;
        });
        QVERIFY(fixture.engine.playRadioStream(u"https://radio.baander.app/live"_s, u"Radio"_s, u"station-1"_s));
        QCOMPARE(held.size(), 1);
        QCOMPARE(held.first().title, u"Radio"_s);
        QVERIFY(!fixture.engine.isRadioActive());
        fixture.authority.watch({});
        held.first().start();
        QVERIFY(fixture.engine.isRadioActive());
        QCOMPARE(fixture.engine.radioStationId(), u"station-1"_s);
    }

    void aSeekSettlesOnceTheBackendPlaysOn()
    {
        PartyFixture fixture;
        QVERIFY(fixture.loadParty(u"party-1"_s));
        QSignalSpy settled(&fixture.engine, &MusicEngine::playbackSettled);
        fixture.engine.seek(80);
        QVERIFY(fixture.engine.isSettling());
        QCOMPARE(fixture.engine.playhead(), 80.0);
        QTRY_COMPARE(settled.size(), 1);
        QVERIFY(!fixture.engine.isSettling());
    }

    void anEncodedTrackIsAskedForAsPartOfTheParty()
    {
        PartyFixture fixture;
        fixture.server.encodedIds = {u"party-1"_s};
        QVERIFY(fixture.loadParty(u"party-1"_s));
        const auto stream = fixture.mainBackend->streamOpener(fixture.mainBackend->loadedUrl);
        QVERIFY(stream);
        QTRY_VERIFY(!fixture.server.trackQueries.isEmpty());
        QCOMPARE(QUrlQuery(fixture.server.trackQueries.last()).queryItemValue(u"party"_s), kParty);
    }

    void thePartysRefusalIsNamed()
    {
        PartyFixture fixture;
        fixture.server.refusal = u"party_no_stream_free"_s;
        fixture.engine.loadPartyTrack(kParty, musicTrack(u"party-1"_s, u"One"_s, 200), 0);
        QTRY_COMPARE(fixture.engine.state(), u"error"_s);
        QCOMPARE(fixture.engine.errorReason(), u"party_no_stream_free"_s);

        // An encoded track is refused only when mpv opens it.
        fixture.server.encodedIds = {u"party-2"_s};
        fixture.server.refusal.clear();
        fixture.server.trackRefusal = u"party_no_stream_free"_s;
        QVERIFY(fixture.loadParty(u"party-2"_s));
        QVERIFY(fixture.engine.errorReason().isEmpty());
        const auto stream = fixture.mainBackend->streamOpener(fixture.mainBackend->loadedUrl);
        QTRY_VERIFY(!fixture.server.trackQueries.isEmpty());
        QTest::qWait(20);
        fixture.mainBackend->emitFinished(u"error"_s);
        QCOMPARE(fixture.engine.state(), u"error"_s);
        QCOMPARE(fixture.engine.errorReason(), u"party_no_stream_free"_s);
    }
};

QTEST_MAIN(MusicPartyTest)
#include "tst_music_party.moc"
