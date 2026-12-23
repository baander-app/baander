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

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;
using baander::client::PartyMedia;
using baander::client::PartyMediaKind;
using baander::client::PartyPlayerState;

namespace {

using Action = PlaybackIntent::Action;
using Owner = PlaybackAuthority::Owner;

const QString kDevice = u"desktop-1"_s;

/** Players that obey at once, except that a load waits for the test. */
class Player : public baander::client::PartyPlayer
{
public:
    PartyPlayerState now;
    PartyMedia media;
    QStringList calls;
    double volume = 1;

    void silence() override { calls.append(u"silence"_s); }

    void load(const PartyMedia &next, double position) override
    {
        media = next;
        calls.append(u"load %1 at %2"_s.arg(toQt(next.mediaId)).arg(position));
        now = {};
        now.load = PartyPlayerState::Load::Loading;
        now.position = position;
    }

    void finishLoad()
    {
        now.load = PartyPlayerState::Load::Loaded;
        changed();
    }

    void failLoad(const char *refusal)
    {
        now.load = PartyPlayerState::Load::Failed;
        now.refusal = refusal;
        changed();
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
    }

    void setSpeed(double) override {}
    void setVolume(double value) override { volume = value; }

    void release() override
    {
        calls.append(u"release"_s);
        now = {};
    }

    PartyPlayerState state() const override { return now; }

    QStringList takeCalls() { return std::exchange(calls, {}); }
};

/** A member with this device beside a party on a local server. */
struct Member
{
    QTemporaryDir directory;
    FileKeyStore keys{directory.filePath(u"keys"_s)};
    FakePlaybackServer server;
    FakeParty party;
    ApiClient api;
    std::unique_ptr<LiveSocket> socket = std::make_unique<LiveSocket>(&api);
    PlaybackAuthority authority;
    PartyClient client;
    Player player;
    PartyPlayback playback{&client, player, &authority, kDevice};

    explicit Member(const QString &kind = u"jam"_s)
        : party(server, kind)
    {
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_desktop_001"_s);
        api.setDpopKey(keys.create(u"key"_s));
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);
        socket->setWebSocketUrl(server.webSocketUrl());
        party.setItem({u"item-1"_s, u"media-1"_s, u"Waterloo"_s, 200});
    }

    bool join()
    {
        socket->start();
        client.attach(&api, FakeParty::kUser, socket.get());
        return QTest::qWaitFor([this] { return !playback.party().isEmpty(); });
    }

    bool follow()
    {
        return join() && playback.playHere() && QTest::qWaitFor([this] { return player.now.load == PartyPlayerState::Load::Loading; });
    }
};

PlaybackIntent album()
{
    return {
        .action = Action::Load,
        .media = FakePlaybackServer::song(u"b"_s),
        .tracks = {QVariantMap{{u"publicId"_s, u"a"_s}, {u"title"_s, u"Dancing Queen"_s}},
                   QVariantMap{{u"publicId"_s, u"b"_s}, {u"title"_s, u"Mamma Mia"_s}}},
        .index = 1,
    };
}

} // namespace

class PartySyncTest : public QObject
{
    Q_OBJECT

private slots:
    void qmlSeesThePartyAndThePlayerItsItem()
    {
        Member member(u"watch_party"_s);
        member.party.pause(54);
        QCOMPARE(member.playback.property("mode").toString(), u"idle"_s);
        QVERIFY(!member.playback.property("connected").toBool());
        QVERIFY(member.join());
        QVERIFY(member.playback.property("connected").toBool());
        QCOMPARE(member.playback.property("sessionId").toString(), member.party.id);
        const QVariantMap party = member.playback.property("party").toMap();
        QCOMPARE(party.value(u"publicId"_s).toString(), member.party.id);
        QCOMPARE(party.value(u"revision"_s).toInt(), member.party.revision);
        QCOMPARE(party.value(u"members"_s).toList().size(), 2);
        QCOMPARE(member.playback.property("mode").toString(), u"standby"_s);
        QVERIFY(!member.playback.property("playsHere").toBool());
        QVERIFY(member.playback.artworkPath().isEmpty());

        QVERIFY(member.playback.playHere());
        QTRY_COMPARE(member.playback.property("mode").toString(), u"following"_s);
        QVERIFY(member.playback.property("playsHere").toBool());
        QCOMPARE(member.party.followDevice, kDevice);
        QCOMPARE(member.playback.artworkPath(), u"/api/party/sessions/%1/items/item-1/artwork"_s.arg(member.party.id));
        QCOMPARE(member.authority.owner(), Owner::Party);
        QCOMPARE(member.player.takeCalls(), (QStringList{u"silence"_s, u"load media-1 at 54"_s}));
        QCOMPARE(toQt(member.player.media.party), member.party.id);
        QCOMPARE(member.player.media.kind, PartyMediaKind::Video);
        QCOMPARE(toQt(member.player.media.title), u"Waterloo"_s);
        QCOMPARE(toQt(member.player.media.subtitle), u"ABBA"_s);
        QCOMPARE(member.player.media.duration, 200.0);

        QTRY_VERIFY(!member.party.heard(u"party.time"_s).isEmpty());
        member.player.finishLoad();
        QTRY_VERIFY(member.party.last(u"party.report"_s).value(u"loaded"_s).toBool());

        QVERIFY(!member.playback.property("hasControl").toBool());
        member.party.controlShared = true;
        member.party.push();
        QTRY_VERIFY(member.playback.property("hasControl").toBool());
        QVERIFY(member.authority.offer({.action = Action::Seek, .value = 90}));
        QTRY_COMPARE(member.player.now.position, 90.0);
        QVERIFY(member.authority.offer({.action = Action::Volume, .value = 0.4}));
        QCOMPARE(member.player.volume, 0.4);

        member.playback.stepOut();
        QCOMPARE(member.playback.property("mode").toString(), u"stepped-out"_s);
        member.playback.backToParty();
        QCOMPARE(member.playback.property("mode").toString(), u"following"_s);
        member.party.followDevice = u"browser-1"_s;
        member.party.push();
        QTRY_COMPARE(member.playback.property("mode").toString(), u"elsewhere"_s);
        member.playback.leave();
        QCOMPARE(member.playback.property("mode").toString(), u"idle"_s);
        QVERIFY(member.playback.property("party").toMap().isEmpty());
        QTRY_VERIFY(!member.party.takesPart);
    }

    void whatIsHeldReachesQmlAndTheAnswerTheParty()
    {
        Member member;
        QVERIFY(member.follow());
        QSignalSpy held(&member.playback, &PartyPlayback::pendingStartChanged);
        QSignalSpy messages(&member.playback, &PartyPlayback::message);
        QSignalSpy started(&member.playback, &PartyPlayback::playRequested);
        QVERIFY(member.playback.pendingStart().isEmpty());

        QVERIFY(member.authority.offer(album()));
        QCOMPARE(held.size(), 1);
        QCOMPARE(member.playback.pendingStart(), (QVariantMap{{u"title"_s, u"Mamma Mia"_s}, {u"kind"_s, u"song"_s}, {u"addable"_s, true}}));
        member.playback.resolvePendingStart(u"cancel"_s);
        QCOMPARE(held.size(), 2);
        QVERIFY(member.playback.pendingStart().isEmpty());

        QVERIFY(member.authority.offer(album()));
        member.playback.resolvePendingStart(u"add"_s);
        QTRY_COMPARE(messages.size(), 1);
        QCOMPARE(messages.first(), (QVariantList{u"Added to the party"_s, u"info"_s}));
        QCOMPARE(member.party.added, (QList<QJsonObject>{{{u"type"_s, u"song"_s}, {u"id"_s, u"b"_s}}}));
        QCOMPARE(started.size(), 0);

        QVERIFY(member.authority.offer(album()));
        member.playback.resolvePendingStart(u"leave"_s);
        QTRY_COMPARE(started.size(), 1);
        const auto intent = started.first().first().value<PlaybackIntent>();
        QCOMPARE(intent.action, Action::Load);
        QCOMPARE(intent.index, 1);
        QCOMPARE(intent.tracks, album().tracks);
        QCOMPARE(member.playback.modeName(), u"idle"_s);
    }

    void aFailedLoadIsToldWithTheReasonOfThePlayer()
    {
        Member member;
        QVERIFY(member.follow());
        QSignalSpy messages(&member.playback, &PartyPlayback::message);
        member.player.failLoad("party_no_stream_free");
        QTRY_COMPARE(messages.size(), 1);
        QCOMPARE(messages.first(), (QVariantList{
            u"No stream is free for this party. Try again when another member stops playing."_s, u"error"_s}));
        member.player.calls.clear();
        member.playback.retry();
        QCOMPARE(member.player.calls, QStringList{u"load media-1 at 0"_s});
    }

    void whatTheServerSaysReachesQml()
    {
        Member member;
        QVERIFY(member.join());
        QSignalSpy notices(&member.playback, &PartyPlayback::noticeReceived);
        QSignalSpy events(&member.playback, &PartyPlayback::memberEvent);
        QSignalSpy refusals(&member.playback, &PartyPlayback::refused);
        member.party.broadcast({{u"type"_s, u"error"_s}, {u"reason"_s, u"party_full"_s}, {u"message"_s, u"The party is full."_s}});
        member.party.broadcast({{u"type"_s, u"party.member_event"_s}, {u"sessionId"_s, member.party.id},
                                {u"userId"_s, FakeParty::kHost}, {u"action"_s, u"leave"_s}, {u"reason"_s, u"left"_s}});
        member.party.notice(u"party_ended"_s);
        QTRY_COMPARE(notices.size(), 1);
        QCOMPARE(refusals, (QList<QVariantList>{{u"party_full"_s, u"The party is full. Try again when someone leaves."_s}}));
        QCOMPARE(events, (QList<QVariantList>{{FakeParty::kHost, u"leave"_s, u"left"_s}}));
        QCOMPARE(notices, (QList<QVariantList>{{member.party.id, u"party_ended"_s}}));
    }

    void anAccountThatGoesEndsTheParty_data()
    {
        QTest::addColumn<bool>("detached");
        QTest::newRow("detached") << true;
        QTest::newRow("without its socket") << false;
    }

    void anAccountThatGoesEndsTheParty()
    {
        QFETCH(const bool, detached);
        Member member;
        QVERIFY(member.follow());
        if (detached) member.client.attach(nullptr, {}, nullptr);
        else member.socket.reset();
        QCOMPARE(member.playback.modeName(), u"idle"_s);
        QVERIFY(!member.playback.isConnected());
        QCOMPARE(member.authority.owner(), Owner::Local);
        QCOMPARE(member.player.calls.last(), u"release"_s);
    }
};

QTEST_GUILESS_MAIN(PartySyncTest)
#include "tst_party_sync.moc"
