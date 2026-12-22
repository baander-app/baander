#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/live_socket.h"
#include "core/party_client.h"
#include "core/playback_authority.h"
#include "playback/party_sync.h"

#include "../core/fake_party_server.h"

#include <QDateTime>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

using Action = PlaybackIntent::Action;
using Owner = PlaybackAuthority::Owner;
using Sync = PartySyncDecision::Action;

const QString kDevice = u"desktop-1"_s;

/** Players that obey at once, except that a load waits for finishLoad(). */
class Player : public PartyPlayer
{
public:
    PartyPlayerState now;
    PartyMedia media;
    QStringList calls;
    double speed = 1;
    double volume = 1;
    /** Seeks stay under way until the test ends them. */
    bool slowSeeks = false;

    void silence() override { calls.append(u"silence"_s); }

    void load(const PartyMedia &next, double position) override
    {
        media = next;
        calls.append(u"load "_s + next.mediaId);
        now = {};
        now.load = PartyPlayerState::Load::Loading;
        now.position = position;
    }

    void finishLoad()
    {
        now.load = PartyPlayerState::Load::Loaded;
        emit changed();
    }

    void failLoad(const QString &refusal = {})
    {
        now.load = PartyPlayerState::Load::Failed;
        now.refusal = refusal;
        emit changed();
    }

    void play() override
    {
        calls.append(u"play"_s);
        now.paused = false;
    }

    void pause() override
    {
        calls.append(u"pause"_s);
        now.paused = true;
    }

    void seek(double position) override
    {
        calls.append(u"seek %1"_s.arg(position));
        now.position = position;
        now.ended = false;
        now.settling = slowSeeks;
    }

    void setSpeed(double value) override { speed = value; }
    void setVolume(double value) override { volume = value; }

    void release() override
    {
        calls.append(u"release"_s);
        now = {};
    }

    PartyPlayerState state() const override { return now; }

    bool did(const QString &call) const { return calls.contains(call); }
    QStringList takeCalls() { return std::exchange(calls, {}); }
};

/** A member with this device beside a fake party. The test moves the time and ticks by hand. */
struct Member
{
    QTemporaryDir directory;
    FileKeyStore keys{directory.filePath(u"keys"_s)};
    FakePlaybackServer server;
    FakeParty party;
    ApiClient api;
    LiveSocket socket{&api};
    PlaybackAuthority authority;
    PartyClient client;
    Player player;
    std::unique_ptr<PartyPlayback> playback;
    /** Milliseconds on this device's clock; the server's is a day ahead. */
    qint64 clock = 1'000'000'000;
    QList<PlaybackIntent> started;
    QStringList messages;

    explicit Member(const QString &kind = u"jam"_s)
        : party(server, kind)
    {
        party.now = [this] { return QDateTime::fromMSecsSinceEpoch(clock + 86'400'000, QTimeZone::UTC); };
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_desktop_001"_s);
        api.setDpopKey(keys.create(u"key"_s));
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);
        socket.setWebSocketUrl(server.webSocketUrl());
        socket.setReconnectPolicy(10, 10);
        client.clock().setNow([this] { return clock; });
        client.setTiming({10, 40});
        playback = std::make_unique<PartyPlayback>(&client, &player, &authority, kDevice);
        playback->setTiming({3'600'000, 2000, 5000});
        playback->setNow([this] { return clock; });
        QObject::connect(playback.get(), &PartyPlayback::playRequested, &player,
                         [this](const PlaybackIntent &intent) { started.append(intent); });
        QObject::connect(playback.get(), &PartyPlayback::message, &player,
                         [this](const QString &text) { messages.append(text); });
        party.setItem({u"item-1"_s, u"song-1"_s, u"Waterloo"_s, 200});
    }

    bool join()
    {
        socket.start();
        client.attach(&api, FakeParty::kUser, &socket);
        return QTest::qWaitFor([this] { return !client.state().isEmpty() && client.clock().serverNow(); });
    }

    /** Joins, plays here and has the item loaded. The first seek takes no time, so later ones aim at the party. */
    bool follow()
    {
        if (!join() || !playback->playHere()) return false;
        if (!QTest::qWaitFor([this] { return playback->mode() == PartyPlayback::Mode::Following; })) return false;
        player.finishLoad();
        playback->tick();
        playback->tick();
        player.calls.clear();
        return true;
    }

    /** Time passes, and the media plays through it at its speed. */
    void pass(int milliseconds)
    {
        clock += milliseconds;
        if (!player.now.paused && !player.now.settling) player.now.position += milliseconds / 1000.0 * player.speed;
    }

    /** Waits until this member's client knows the party's newest state. */
    bool caughtUp()
    {
        return QTest::qWaitFor([this] {
            return client.state().value(u"revision"_s).toInt() == party.revision;
        });
    }

    bool offer(Action action, double value = 0) { return authority.offer({.action = action, .value = value}); }

    /** Waits for what the member sent; the server handles a socket's messages in order. */
    QJsonObject lastSent(const QString &type, int count = 1)
    {
        if (!QTest::qWaitFor([&] { return party.heard(type).size() >= count; })) return {};
        return party.last(type);
    }
};

PlaybackIntent album(const QStringList &songs, int index)
{
    QVariantList tracks;
    for (const QString &song : songs) tracks.append(QVariantMap{{u"publicId"_s, song}, {u"title"_s, u"Title "_s + song}});
    return {.action = Action::Load, .media = FakePlaybackServer::song(songs.at(index)), .tracks = tracks, .index = index};
}

} // namespace

class PartySyncTest : public QObject
{
    Q_OBJECT

private slots:
    void theTargetRunsOnFromTheAnchorWhileThePartyPlays()
    {
        QCOMPARE(partyTargetPosition(30, 10'000, true, 12'500), 32.5);
        QCOMPARE(partyTargetPosition(30, 10'000, false, 12'500), 30.0);
        QCOMPARE(partyTargetPosition(0, 10'000, true, 9'990), 0.0);
    }

    void theSizeOfTheDriftDecidesHowItIsClosed_data()
    {
        QTest::addColumn<PartyMediaKind>("kind");
        QTest::addColumn<double>("drift");
        QTest::addColumn<bool>("seekNow");
        QTest::addColumn<PartySyncDecision::Action>("action");
        QTest::addColumn<double>("speed");
        QTest::newRow("in tolerance") << PartyMediaKind::Song << 0.1 << false << Sync::None << 1.0;
        QTest::newRow("song ahead") << PartyMediaKind::Song << 0.2 << false << Sync::Nudge << 0.97;
        QTest::newRow("song behind") << PartyMediaKind::Song << -0.2 << false << Sync::Nudge << 1.03;
        QTest::newRow("song at the boundary") << PartyMediaKind::Song << 0.65 << false << Sync::Nudge << 0.97;
        QTest::newRow("song beyond it") << PartyMediaKind::Song << 0.7 << false << Sync::Seek << 1.0;
        QTest::newRow("video ahead") << PartyMediaKind::Video << 0.7 << false << Sync::Nudge << 0.95;
        QTest::newRow("video behind") << PartyMediaKind::Video << -0.7 << false << Sync::Nudge << 1.05;
        QTest::newRow("video at the boundary") << PartyMediaKind::Video << -0.75 << false << Sync::Nudge << 1.05;
        QTest::newRow("video beyond it") << PartyMediaKind::Video << -0.8 << false << Sync::Seek << 1.0;
        QTest::newRow("after joining") << PartyMediaKind::Video << 0.0 << true << Sync::Seek << 1.0;
    }

    void theSizeOfTheDriftDecidesHowItIsClosed()
    {
        QFETCH(PartyMediaKind, kind);
        QFETCH(double, drift);
        QFETCH(bool, seekNow);
        const PartySyncDecision decision = decidePartySync(kind, drift, 0, seekNow);
        QTEST(decision.action, "action");
        QTEST(decision.speed, "speed");
        QCOMPARE(decision.drift, drift);
    }

    void followingTakesTheEnginesAndGoesToTheParty()
    {
        Member member;
        member.party.play(50);
        member.clock += 4'000;
        QVERIFY(member.join());
        QCOMPARE(member.playback->modeName(), u"standby"_s);
        QCOMPARE(member.authority.owner(), Owner::Local);
        QCOMPARE(member.player.calls, QStringList{});

        QVERIFY(member.playback->playHere());
        QTRY_COMPARE(member.playback->modeName(), u"following"_s);
        QCOMPARE(member.authority.owner(), Owner::Party);
        QCOMPARE(member.player.takeCalls(), (QStringList{u"silence"_s, u"load song-1"_s}));
        QCOMPARE(member.player.now.position, 54.0);
        QCOMPARE(member.player.media.title, u"Waterloo"_s);
        QCOMPARE(member.lastSent(u"party.report"_s).value(u"loaded"_s), QJsonValue(false));
        QCOMPARE(member.lastSent(u"party.report"_s).value(u"health"_s).toString(), u"buffering"_s);

        // The load took a second and a half; the seek aims at where the party will be once it has settled.
        member.pass(1500);
        member.player.finishLoad();
        QTRY_VERIFY(member.player.did(u"play"_s));
        QCOMPARE(member.player.takeCalls(), (QStringList{u"seek 55.75"_s, u"play"_s}));
        const QJsonObject report = member.lastSent(u"party.report"_s, 2);
        QCOMPARE(report.value(u"loaded"_s), QJsonValue(true));
        QCOMPARE(report.value(u"itemId"_s).toString(), u"item-1"_s);
        QCOMPARE(report.value(u"deviceId"_s).toString(), kDevice);
    }

    void aSmallDriftChangesTheSpeedAndALargeOneSeeks()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        member.player.now.position = 10.4;
        member.playback->tick();
        QCOMPARE(member.player.speed, 0.97);
        QCOMPARE(member.player.calls, QStringList{});
        // 0.4 s at 3 % take more than ten seconds.
        member.pass(11'000);
        member.playback->tick();
        QCOMPARE(member.player.speed, 1.0);

        member.player.now.position -= 5;
        member.playback->tick();
        QCOMPARE(member.player.takeCalls(), (QStringList{u"seek 21"_s, u"play"_s}));
        QCOMPARE(member.player.speed, 1.0);
    }

    void aSeekAimsAheadByTheTimeTheLastOneTook()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        member.player.slowSeeks = true;
        member.player.now.position = 90;
        member.playback->tick();
        QVERIFY(member.player.did(u"seek 10"_s));
        member.pass(500);
        member.playback->tick();
        QCOMPARE(member.player.calls.size(), 2);
        member.player.now.settling = false;
        member.playback->tick();
        // It stands half a second behind now, which the speed closes; the next seek knows better.
        QCOMPARE(member.player.speed, 1.03);
        member.player.calls.clear();
        member.party.play(100);
        QVERIFY(member.caughtUp());
        QVERIFY(member.player.did(u"seek 100.5"_s));
    }

    void anotherMembersSeekMovesThisDevice()
    {
        Member member(u"watch_party"_s);
        member.party.play(10);
        QVERIFY(member.follow());
        member.party.play(90);
        QVERIFY(member.caughtUp());
        QCOMPARE(member.player.takeCalls(), (QStringList{u"seek 90"_s, u"play"_s}));
        member.party.pause(95);
        QVERIFY(member.caughtUp());
        QCOMPARE(member.player.takeCalls(), (QStringList{u"pause"_s, u"seek 95"_s}));
        QVERIFY(member.player.now.paused);
    }

    void theNextItemIsLoadedAndReportedAtOnce()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        member.party.setItem({u"item-2"_s, u"song-2"_s, u"Mamma Mia"_s, 180});
        member.party.pause(0);
        QVERIFY(member.caughtUp());
        QCOMPARE(member.player.takeCalls(), (QStringList{u"load song-2"_s}));
        member.player.finishLoad();
        QTRY_COMPARE(member.party.last(u"party.report"_s).value(u"itemId"_s).toString(), u"item-2"_s);
        QTRY_COMPARE(member.party.last(u"party.report"_s).value(u"loaded"_s), QJsonValue(true));
        QVERIFY(!member.player.did(u"play"_s));
    }

    void anItemThatEndedStaysAtItsEnd()
    {
        Member member;
        member.party.play(199);
        QVERIFY(member.follow());
        member.player.now.position = 199.8;
        member.player.now.ended = true;
        member.pass(3'000);
        member.playback->tick();
        member.playback->tick();
        QCOMPARE(member.player.calls, (QStringList{u"pause"_s}));
        QTRY_COMPARE(member.party.last(u"party.report"_s).value(u"ended"_s), QJsonValue(true));
        // The host goes back in it.
        member.party.play(20);
        QVERIFY(member.caughtUp());
        QVERIFY(member.player.did(u"seek 20"_s));
    }

    void anItemThatEndsHereALittleEarlyIsNotStartedAgain()
    {
        Member member(u"watch_party"_s);
        member.party.play(190);
        QVERIFY(member.follow());
        // The picture ended before the party reached that point, let alone the length of the item.
        member.player.now.position = 190.5;
        member.player.now.ended = true;
        member.player.now.paused = true;
        for (int tick = 0; tick < 8; ++tick) {
            member.clock += 250;
            member.playback->tick();
        }
        QCOMPARE(member.player.calls, QStringList{});
        member.party.play(20);
        QVERIFY(member.caughtUp());
        QCOMPARE(member.player.takeCalls(), (QStringList{u"seek 20"_s, u"play"_s}));
    }

    void reportsKeepTheMemberPresentPastTheLease()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        for (int second = 0; second < 150; ++second) {
            member.pass(1000);
            member.playback->tick();
            // The report has arrived once the server answers what was sent after it.
            const int asked = member.party.heard(u"party.time"_s).size();
            member.client.clock().start();
            QTRY_VERIFY(member.party.heard(u"party.time"_s).size() > asked);
            QTRY_VERIFY(member.client.clock().serverNow());
            member.party.endStaleLease();
        }
        QCOMPARE(member.party.followDevice, kDevice);
        QCOMPARE(member.party.memberState, u"following"_s);
        const int reports = member.party.heard(u"party.report"_s).size();
        QVERIFY2(reports >= 70 && reports <= 80, qPrintable(QString::number(reports)));
    }

    void aReconnectLeavesTheDeviceThatFollowsAlone()
    {
        Member member;
        member.party.followDevice = u"browser-1"_s;
        QVERIFY(member.join());
        QCOMPARE(member.playback->modeName(), u"elsewhere"_s);
        member.server.dropSockets();
        QTRY_COMPARE(member.party.heard(u"party.join"_s).size(), 2);
        QTRY_VERIFY(member.playback->isConnected());
        QVERIFY(member.caughtUp());
        member.playback->tick();
        QCOMPARE(member.party.followDevice, u"browser-1"_s);
        QCOMPARE(member.playback->modeName(), u"elsewhere"_s);
        QVERIFY(member.party.heard(u"party.report"_s).isEmpty());
        QCOMPARE(member.player.calls, QStringList{});
    }

    void playbackGoesOnWhileTheConnectionIsLost()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        QStringList modes;
        connect(member.playback.get(), &PartyPlayback::changed, this, [&] {
            modes.append(member.playback->modeName() + (member.playback->isConnected() ? u" online"_s : u" offline"_s));
        });
        member.server.dropSockets();
        QTRY_VERIFY(modes.contains(u"following offline"_s));
        QCOMPARE(member.authority.owner(), Owner::Party);
        QTRY_COMPARE(member.party.heard(u"party.join"_s).size(), 3);
        QVERIFY(!member.party.last(u"party.join"_s).contains(u"deviceId"_s));
        QCOMPARE(member.playback->modeName(), u"following"_s);
        QVERIFY(!member.player.did(u"release"_s));
    }

    void anotherDeviceThatTakesOverEndsPlaybackHere()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        member.party.followDevice = u"browser-1"_s;
        member.party.push();
        QTRY_COMPARE(member.playback->modeName(), u"elsewhere"_s);
        QCOMPARE(member.authority.owner(), Owner::Local);
        QCOMPARE(member.player.takeCalls(), QStringList{u"release"_s});
    }

    void controlsMoveThePartyForAMemberWithControl()
    {
        Member member;
        member.party.controlShared = true;
        member.party.play(10);
        QVERIFY(member.follow());
        QVERIFY(member.playback->hasControl());
        QVERIFY(member.offer(Action::Seek, 90));
        QCOMPARE(member.lastSent(u"party.command"_s).value(u"action"_s).toString(), u"seek"_s);
        QCOMPARE(member.lastSent(u"party.command"_s).value(u"position"_s).toDouble(), 90.0);
        QTRY_VERIFY(member.player.did(u"seek 90"_s));
        QVERIFY(member.offer(Action::TogglePause));
        QCOMPARE(member.lastSent(u"party.command"_s, 2).value(u"action"_s).toString(), u"pause"_s);
        QTRY_VERIFY(member.player.now.paused);
        QVERIFY(member.offer(Action::Play));
        QCOMPARE(member.lastSent(u"party.command"_s, 3).value(u"action"_s).toString(), u"play"_s);
        QVERIFY(member.offer(Action::Next));
        QCOMPARE(member.lastSent(u"party.command"_s, 4).value(u"action"_s).toString(), u"skip"_s);
        QVERIFY(member.offer(Action::Volume, 0.4));
        QCOMPARE(member.player.volume, 0.4);
        QCOMPARE(member.playback->modeName(), u"following"_s);
        // The listener's own queue is not the party's.
        QVERIFY(!member.offer(Action::Queue));
    }

    void aSeekWithoutControlStepsTheMemberOut()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        QVERIFY(!member.playback->hasControl());
        const double anchor = member.party.anchorPosition;
        QVERIFY(member.offer(Action::Seek, 90));
        QCOMPARE(member.playback->modeName(), u"stepped-out"_s);
        QCOMPARE(member.player.takeCalls(), (QStringList{u"pause"_s, u"seek 90"_s}));
        QTRY_COMPARE(member.party.memberState, u"stepped_out"_s);
        QVERIFY(member.party.heard(u"party.command"_s).isEmpty());
        QCOMPARE(member.party.anchorPosition, anchor);
        QCOMPARE(member.party.playbackState, u"playing"_s);

        // Out of the party, the controls are this device's own.
        QVERIFY(member.caughtUp());
        QVERIFY(member.offer(Action::Play));
        QVERIFY(member.offer(Action::Seek, 20));
        member.pass(3000);
        member.playback->tick();
        QCOMPARE(member.player.takeCalls(), (QStringList{u"play"_s, u"seek 20"_s}));
        QTRY_VERIFY(!member.party.last(u"party.report"_s).contains(u"drift"_s));

        member.playback->backToParty();
        QCOMPARE(member.playback->modeName(), u"following"_s);
        QCOMPARE(member.player.takeCalls(), (QStringList{u"seek 13"_s, u"play"_s}));
        QTRY_COMPARE(member.party.memberState, u"following"_s);
        QVERIFY(member.caughtUp());
        QCOMPARE(member.playback->modeName(), u"following"_s);
    }

    void aSkipWithoutControlIsExplained()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        QVERIFY(member.offer(Action::Next));
        QCOMPARE(member.messages, QStringList{u"Only the host can skip while shared control is off."_s});
        QCOMPARE(member.playback->modeName(), u"following"_s);
    }

    void leavingReturnsTheEngines()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        QSignalSpy owners(&member.authority, &PlaybackAuthority::ownerChanged);
        member.playback->leave();
        QCOMPARE(member.playback->modeName(), u"idle"_s);
        QCOMPARE(member.authority.owner(), Owner::Local);
        QCOMPARE(owners.size(), 1);
        QCOMPARE(member.player.takeCalls(), QStringList{u"release"_s});
        QVERIFY(!member.offer(Action::Play));
        QTRY_VERIFY(!member.party.takesPart);
    }

    void startingSomethingElseWaitsForTheListener()
    {
        Member member;
        member.party.followDevice = u"browser-1"_s;
        QVERIFY(member.join());
        QSignalSpy pending(member.playback.get(), &PartyPlayback::pendingStartChanged);
        QVERIFY(member.authority.offer(album({u"a"_s, u"b"_s, u"c"_s}, 1)));
        QCOMPARE(pending.size(), 1);
        QCOMPARE(member.playback->pendingStart(), (QVariantMap{{u"title"_s, u"Title b"_s}, {u"kind"_s, u"song"_s}, {u"addable"_s, true}}));
        // Everything else goes to whoever owns playback.
        QVERIFY(!member.offer(Action::Pause));

        member.playback->resolvePendingStart(u"cancel"_s);
        QVERIFY(member.playback->pendingStart().isEmpty());
        QVERIFY(member.started.isEmpty());

        QVERIFY(member.authority.offer(album({u"a"_s, u"b"_s, u"c"_s}, 1)));
        member.playback->resolvePendingStart(u"add"_s);
        QTRY_COMPARE(member.messages, QStringList{u"Added 2 songs to the party"_s});
        QCOMPARE(member.party.added.first().value(u"id"_s).toString(), u"b"_s);
        QCOMPARE(member.playback->modeName(), u"elsewhere"_s);

        // Removing the current track of the own queue loads the next one, which is no start.
        PlaybackIntent edit = album({u"a"_s, u"c"_s}, 1);
        edit.keepState = true;
        QVERIFY(!member.authority.offer(edit));

        QVERIFY(member.authority.offer(album({u"a"_s, u"b"_s, u"c"_s}, 1)));
        member.playback->resolvePendingStart(u"leave"_s);
        QCOMPARE(member.started.size(), 1);
        QCOMPARE(member.started.first().index, 1);
        QCOMPARE(member.playback->modeName(), u"idle"_s);
    }

    void aPartyLeftWithoutAConnectionIsLeftOnTheServerWithTheNextOne()
    {
        Member member;
        member.party.play(10);
        QVERIFY(member.follow());
        member.socket.stop();
        member.client.handleSessionEnded();
        member.api.setBaseUrl(QUrl(u"http://127.0.0.1:1"_s));
        QVERIFY(member.offer(Action::Load));
        member.playback->resolvePendingStart(u"leave"_s);
        QTRY_COMPARE(member.started.size(), 1);
        QCOMPARE(member.messages, QStringList{});
        QCOMPARE(member.authority.owner(), Owner::Local);
        QVERIFY(member.party.takesPart);

        member.api.setBaseUrl(member.server.baseUrl());
        member.socket.start();
        QTRY_VERIFY(!member.party.takesPart);
        QTRY_VERIFY(member.client.isConnected());
        QTest::qWait(50);
        QCOMPARE(member.playback->modeName(), u"idle"_s);
    }

    void aVideoIsHeldButAJamCannotAddIt()
    {
        Member member;
        QVERIFY(member.follow());
        QVERIFY(member.authority.offer({.action = Action::Load,
                                        .media = {{u"kind"_s, u"video"_s}, {u"publicId"_s, u"film"_s}},
                                        .title = u"Arrival"_s}));
        QCOMPARE(member.playback->pendingStart(), (QVariantMap{{u"title"_s, u"Arrival"_s}, {u"kind"_s, u"video"_s}, {u"addable"_s, false}}));
        QCOMPARE(member.playback->modeName(), u"following"_s);
    }

    void ownMusicBehindAWatchPartyIsHeldToo()
    {
        Member member(u"watch_party"_s);
        member.party.play(10);
        QVERIFY(member.follow());
        PlaybackIntent resume = album({u"a"_s}, 0);
        resume.action = Action::TogglePause;
        QVERIFY(member.authority.offer(resume));
        QVERIFY(!member.playback->pendingStart().isEmpty());
        QVERIFY(member.party.heard(u"party.command"_s).isEmpty());
        QCOMPARE(member.playback->modeName(), u"following"_s);
    }

    void aFailedLoadIsRepeatedAndTold()
    {
        Member member;
        QVERIFY(member.join());
        QVERIFY(member.playback->playHere());
        QTRY_VERIFY(member.player.did(u"load song-1"_s));
        member.player.calls.clear();
        member.player.failLoad(u"party_no_stream_free"_s);
        QTRY_COMPARE(member.messages.size(), 1);
        QTRY_COMPARE(member.party.last(u"party.report"_s).value(u"health"_s).toString(), u"no_stream"_s);
        member.pass(4'900);
        member.playback->tick();
        QCOMPARE(member.player.calls, QStringList{});
        member.pass(200);
        member.playback->tick();
        QCOMPARE(member.player.takeCalls(), QStringList{u"load song-1"_s});
        // The same failure again is not told again; a retry does not wait.
        member.player.failLoad(u"party_no_stream_free"_s);
        QTest::qWait(20);
        QCOMPARE(member.messages.size(), 1);
        member.playback->retry();
        QCOMPARE(member.player.takeCalls(), QStringList{u"load song-1"_s});
        member.player.finishLoad();
        QTRY_COMPARE(member.party.last(u"party.report"_s).value(u"health"_s).toString(), u"in_sync"_s);
    }
};

QTEST_GUILESS_MAIN(PartySyncTest)
#include "tst_party_sync.moc"
