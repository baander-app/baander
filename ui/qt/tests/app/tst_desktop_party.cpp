#include "desktop_fixture.h"

#include "../core/fake_party_server.h"
#include "app/now_playing.h"

namespace {

using Mode = PartyPlayback::Mode;

const FakeParty::Item kSong{u"item-1"_s, u"song-9"_s, u"Waterloo"_s, 180};
const FakeParty::Item kFilm{u"item-1"_s, u"video-movie-arrival"_s, u"Arrival"_s, 240};

/** The desktop program of a member whose party the browser of the host leads. */
struct PartyMember : Desktop
{
    FakeParty party;

    PartyMember(FakePlaybackServer &server, const QString &directory, const QString &kind = u"jam"_s)
        : Desktop(server, directory)
        , party(server, kind)
    {
        party.setItem(kind == u"jam"_s ? kSong : kFilm);
    }

    PartyPlayback &playback() { return controller->party(); }
    VideoPlaybackEngine &video() { return controller->videoEngine(); }
    PlaybackAuthority::Owner owner() { return controller->playbackAuthority().owner(); }

    bool online()
    {
        return joined() && QTest::qWaitFor([this] { return playback().mode() == Mode::Standby; });
    }

    /** Makes this device play for the member and waits until the party's item is there. */
    bool follow()
    {
        return online() && playback().playHere() && QTest::qWaitFor([this] {
            return playback().mode() == Mode::Following && party.last(u"party.report"_s).value(u"loaded"_s).toBool();
        });
    }
};

bool isNear(double position, double expected) { return qAbs(position - expected) < 5; }

} // namespace

class DesktopPartyTest : public QObject
{
    Q_OBJECT

private slots:
    void init()
    {
        directory_ = std::make_unique<QTemporaryDir>();
        server_ = std::make_unique<FakePlaybackServer>();
    }

    void cleanup() { server_.reset(); }

    void aJamPlaysBesideTheOwnQueueWhichComesBackPaused()
    {
        PartyMember member(*server_, directory_->path());
        QVERIFY(member.online());
        QVERIFY(!member.playback().playsHere());
        // Until this device plays for the member, the account's own playback goes on.
        QCOMPARE(member.owner(), PlaybackAuthority::Owner::Local);
        member.playback().leave();
        QTRY_COMPARE(member.playback().mode(), Mode::Idle);
        QVERIFY(member.playAlbum());
        member.music().seek(42);
        QTRY_VERIFY(server_->clientIsActive());

        member.party.takesPart = true;
        member.party.play(100);
        member.playback().follow(member.party.id);
        QVERIFY(member.follow());
        QCOMPARE(member.owner(), PlaybackAuthority::Owner::Party);
        QTRY_COMPARE(member.music().state(), u"playing"_s);
        QTRY_VERIFY(isNear(member.music().position(), 100));
        QCOMPARE(member.queue().queue().size(), 2);
        QCOMPARE(member.queue().currentTitle(), u"One"_s);
        // The account's session hears of none of it.
        QTRY_VERIFY(!server_->clientIsActive() || server_->observed != u"playing"_s);
        QCOMPARE(server_->queue, (QJsonArray{u"song-1"_s, u"song-2"_s}));

        member.playback().leave();
        QTRY_COMPARE(member.playback().mode(), Mode::Idle);
        QCOMPARE(member.owner(), PlaybackAuthority::Owner::Local);
        QTRY_COMPARE(member.music().state(), u"paused"_s);
        QCOMPARE(member.music().currentIndex(), 0);
        QCOMPARE(member.music().position(), 42.0);
        member.music().resume();
        QTRY_COMPARE(member.music().state(), u"playing"_s);
    }

    void aSeekInTheBrowserMovesTheVideoHere()
    {
        PartyMember member(*server_, directory_->path(), u"watch_party"_s);
        member.party.play(30);
        QVERIFY(member.follow());
        QTRY_COMPARE(member.video().state(), u"playing"_s);
        QVERIFY(member.controller->playerOpen());
        QCOMPARE(member.controller->playerTitle(), u"Arrival"_s);

        member.party.play(150);
        QTRY_VERIFY(isNear(member.video().playhead(), 150));
        member.party.pause(152);
        QTRY_VERIFY(member.video().paused());
        QTRY_COMPARE(member.video().playhead(), 152.0);
        QCOMPARE(member.playback().mode(), Mode::Following);
    }

    void closingThePlayerStepsOutAndComingBackOpensIt()
    {
        PartyMember member(*server_, directory_->path(), u"watch_party"_s);
        member.party.play(30);
        QVERIFY(member.follow());
        QTRY_COMPARE(member.video().state(), u"playing"_s);

        member.controller->requestLeavePlayer();
        QVERIFY(!member.controller->playerOpen());
        QTRY_COMPARE(member.party.memberState, u"stepped_out"_s);
        QVERIFY(member.video().paused());
        QCOMPARE(member.owner(), PlaybackAuthority::Owner::Party);

        member.party.play(90);
        QTest::qWait(300);
        QVERIFY(!member.controller->playerOpen());
        member.playback().backToParty();
        QVERIFY(member.controller->playerOpen());
        QTRY_VERIFY(!member.video().paused());
        QTRY_VERIFY(isNear(member.video().playhead(), 90));

        member.playback().leave();
        QTRY_COMPARE(member.video().state(), u"idle"_s);
        QVERIFY(!member.controller->playerOpen());
        QCOMPARE(member.owner(), PlaybackAuthority::Owner::Local);
    }

    void aFilmChosenDuringAJamPlaysOnceThePartyIsLeft()
    {
        PartyMember member(*server_, directory_->path());
        member.party.play(20);
        QVERIFY(member.follow());
        member.controller->playViewingItem(film());
        QCOMPARE(member.playback().pendingStart().value(u"title"_s).toString(), u"Arrival"_s);
        QVERIFY(!member.controller->playerOpen());
        QCOMPARE(member.playback().mode(), Mode::Following);

        member.playback().resolvePendingStart(u"leave"_s);
        QTRY_COMPARE(member.video().state(), u"playing"_s);
        QVERIFY(member.controller->playerOpen());
        QCOMPARE(member.video().position(), 300.0);
        QCOMPARE(member.playback().mode(), Mode::Idle);
    }

    void theMediaKeysFollowThePartysControl()
    {
        PartyMember member(*server_, directory_->path());
        NowPlaying keys(member.controller.get());
        member.party.play(20);
        QVERIFY(member.follow());
        QTRY_COMPARE(keys.state().status, baander::platform::MediaState::Status::Playing);
        QCOMPARE(keys.state().id, u"song-9"_s);
        QVERIFY(!keys.state().canSeek);
        QVERIFY(!keys.state().canSkip);
        QTRY_VERIFY(member.party.httpRequests.contains(
            u"GET /api/party/sessions/%1/items/item-1/artwork"_s.arg(member.party.id)));

        member.party.controlShared = true;
        member.party.push();
        QTRY_VERIFY(keys.state().canSeek && keys.state().canSkip);
        keys.seek(60);
        QTRY_COMPARE(member.party.heard(u"party.command"_s).size(), 1);
        QCOMPARE(member.party.heard(u"party.command"_s).first().value(u"action"_s).toString(), u"seek"_s);
        QCOMPARE(member.playback().mode(), Mode::Following);

        member.playback().leave();
        QTRY_COMPARE(member.playback().mode(), Mode::Idle);
        QVERIFY(member.controller->playbackAuthority().hasControl());
    }

    void theOtherDevicePausesForThePartyAndIsControlledAgainAfterIt()
    {
        server_->addDevice(u"Kitchen"_s);
        server_->playOn(u"Kitchen"_s, {u"song-1"_s}, 0, 10);
        PartyMember member(*server_, directory_->path());
        QVERIFY(member.joined());
        QTRY_VERIFY(member.session().isRemote());
        member.party.play(20);
        QVERIFY(member.follow());
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->observed, u"paused"_s);
        QCOMPARE(member.owner(), PlaybackAuthority::Owner::Party);

        member.playback().leave();
        QTRY_COMPARE(member.owner(), PlaybackAuthority::Owner::Remote);
        QCOMPARE(member.music().state(), u"idle"_s);
        member.music().togglePause();
        QTRY_COMPARE(server_->device(u"Kitchen"_s)->observed, u"playing"_s);
    }

    void signingOutEndsThePartysPlaybackHere()
    {
        PartyMember member(*server_, directory_->path(), u"watch_party"_s);
        member.party.play(30);
        QVERIFY(member.follow());
        member.controller->setDesktopSession(nullptr);
        QCOMPARE(member.playback().mode(), Mode::Idle);
        QCOMPARE(member.owner(), PlaybackAuthority::Owner::Local);
        QCOMPARE(member.video().state(), u"idle"_s);
        QVERIFY(!member.controller->playerOpen());
    }

private:
    std::unique_ptr<QTemporaryDir> directory_;
    std::unique_ptr<FakePlaybackServer> server_;
};

QTEST_GUILESS_MAIN(DesktopPartyTest)
#include "tst_desktop_party.moc"
