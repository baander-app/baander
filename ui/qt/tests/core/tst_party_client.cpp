#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/live_socket.h"
#include "core/party_client.h"

#include "fake_party_server.h"

#include <QDateTime>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

QString isoAt(qint64 milliseconds)
{
    return QDateTime::fromMSecsSinceEpoch(milliseconds, QTimeZone::UTC).toString(Qt::ISODateWithMs);
}

/** A clock whose requests the test answers after the round trip it chooses. */
struct Clock
{
    qint64 now = 5'000;
    QList<qint64> asked;
    PartyClock clock{[this](qint64 number) { asked.append(number); }};

    Clock()
    {
        clock.setNow([this] { return now; });
        clock.setTiming({5, 60'000});
    }

    /** The server's clock is `offset` ahead; `late` of the round trip passes on the way back. */
    void answer(qint64 offset, qint64 roundTrip, qint64 late)
    {
        const qint64 serverTime = now + (roundTrip - late) + offset;
        now += roundTrip;
        clock.receive(asked.last(), isoAt(serverTime));
    }

    bool ask(int count)
    {
        return QTest::qWaitFor([this, count] { return asked.size() >= count; });
    }
};

struct Program
{
    QTemporaryDir directory;
    FileKeyStore keys{directory.filePath(u"keys"_s)};
    FakePlaybackServer server;
    FakeParty party{server};
    ApiClient api;
    LiveSocket socket{&api};
    PartyClient client;

    Program()
    {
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
        client.setTiming({10, 40});
    }

    bool start()
    {
        socket.start();
        client.attach(&api, FakeParty::kUser, &socket);
        return QTest::qWaitFor([this] { return client.isConnected(); });
    }

    bool follows()
    {
        return start() && QTest::qWaitFor([this] { return !client.state().isEmpty(); });
    }

    QString playbackState() const { return client.state().value(u"playbackState"_s).toString(); }
};

} // namespace

class PartyClientTest : public QObject
{
    Q_OBJECT

private slots:
    void theSampleWithTheShortestRoundTripGivesTheOffset()
    {
        Clock clock;
        QVERIFY(!clock.clock.serverNow());
        clock.clock.start();
        // Most of these round trips lies in the way back, which spoils the estimate by half of it.
        clock.answer(1'000'000, 400, 390);
        QCOMPARE(*clock.clock.serverNow(), clock.now + 1'000'000 - 190.0);
        QVERIFY(clock.ask(2));
        clock.answer(1'000'000, 20, 10);
        QCOMPARE(*clock.clock.serverNow(), clock.now + 1'000'000.0);
        QVERIFY(clock.ask(3));
        clock.answer(1'000'000, 300, 299);
        QCOMPARE(*clock.clock.serverNow(), clock.now + 1'000'000.0);
        QVERIFY(clock.clock.isSettled());
    }

    void onlyTheLastEightSamplesCount()
    {
        Clock clock;
        clock.clock.setTiming({5, 5});
        clock.clock.start();
        clock.answer(500, 2, 1);
        for (int i = 2; i <= 9; ++i) {
            QVERIFY(clock.ask(i));
            clock.answer(9'000, 100, 50);
        }
        QCOMPARE(*clock.clock.serverNow(), clock.now + 9'000.0);
    }

    void aLostAnswerDoesNotEndTheSampling()
    {
        Clock clock;
        clock.clock.start();
        QVERIFY(clock.ask(4));
        QVERIFY(!clock.clock.serverNow());
        clock.answer(70, 0, 0);
        QCOMPARE(*clock.clock.serverNow(), clock.now + 70.0);
    }

    void aStoppedClockKeepsItsEstimateAndDropsLateAnswers()
    {
        Clock clock;
        clock.clock.start();
        clock.answer(1'000, 10, 5);
        QVERIFY(clock.ask(2));
        clock.clock.stop();
        clock.answer(9'999, 1, 0);
        QCOMPARE(*clock.clock.serverNow(), clock.now + 1'000.0);
        QTest::qWait(20);
        QCOMPARE(clock.asked.size(), 2);
        clock.clock.start();
        QVERIFY(!clock.clock.serverNow());
    }

    void openingTheSocketEntersTheRoomWithoutNamingADevice()
    {
        Program program;
        program.party.followDevice = u"browser-1"_s;
        QVERIFY(program.follows());
        QCOMPARE(program.client.sessionId(), program.party.id);
        QTRY_COMPARE(program.party.heard(u"party.join"_s).size(), 1);
        QVERIFY(!program.party.heard(u"party.join"_s).first().contains(u"deviceId"_s));
        QTRY_VERIFY(program.client.clock().serverNow());

        program.server.dropSockets();
        QTRY_VERIFY(!program.client.isConnected());
        QCOMPARE(program.client.sessionId(), program.party.id);
        QTRY_COMPARE(program.party.heard(u"party.join"_s).size(), 2);
        QVERIFY(!program.party.last(u"party.join"_s).contains(u"deviceId"_s));
        QCOMPARE(program.party.followDevice, u"browser-1"_s);
    }

    void aReconnectReadsWhatWasMissedAndStartsTheClockOver()
    {
        Program program;
        QVERIFY(program.follows());
        QTRY_VERIFY(program.client.clock().serverNow());
        program.server.dropSockets();
        program.party.playbackState = u"playing"_s;
        program.party.revision = 9;
        const qsizetype samples = program.party.heard(u"party.time"_s).size();
        QTRY_COMPARE(program.playbackState(), u"playing"_s);
        QTRY_VERIFY(program.party.heard(u"party.time"_s).size() > samples);
    }

    void anOlderStateIsDropped()
    {
        Program program;
        program.party.revision = 5;
        QVERIFY(program.follows());
        QJsonObject old = program.party.state();
        old.insert(u"revision"_s, 4);
        old.insert(u"playbackState"_s, u"playing"_s);
        program.party.broadcast({{u"type"_s, u"party.state"_s}, {u"party"_s, old}});
        QJsonObject other = program.party.state();
        other.insert(u"publicId"_s, u"partySaturday00000002"_s);
        other.insert(u"revision"_s, 50);
        program.party.broadcast({{u"type"_s, u"party.state"_s}, {u"party"_s, other}});
        program.party.controlShared = true;
        program.party.push();
        QTRY_VERIFY(program.client.state().value(u"controlShared"_s).toBool());
        QCOMPARE(program.playbackState(), u"paused"_s);
        QCOMPARE(program.client.sessionId(), program.party.id);
    }

    void aFailedReadIsRepeated()
    {
        Program program;
        program.party.down = true;
        QVERIFY(program.start());
        QTRY_VERIFY(program.party.httpRequests.size() >= 2);
        QVERIFY(program.client.sessionId().isEmpty());
        program.party.down = false;
        QTRY_VERIFY(!program.client.state().isEmpty());
    }

    void playingHereNamesTheDevice()
    {
        Program program;
        QVERIFY(program.follows());
        QCOMPARE(program.client.ownMember().value(u"followDevice"_s), QJsonValue(QJsonValue::Null));
        QVERIFY(program.client.playHere(u"desktop-1"_s));
        QTRY_COMPARE(program.client.ownMember().value(u"followDevice"_s).toString(), u"desktop-1"_s);
        QCOMPARE(program.party.last(u"party.join"_s).value(u"deviceId"_s).toString(), u"desktop-1"_s);
    }

    void requestsCarryAnIdAndNeedAConnection()
    {
        Program program;
        QVERIFY(!program.client.command({{u"action"_s, u"play"_s}}));
        QVERIFY(program.follows());
        QVERIFY(program.client.command({{u"action"_s, u"seek"_s}, {u"position"_s, 12.5}}));
        QVERIFY(program.client.stepOut());
        QVERIFY(program.client.returnToParty());
        QTRY_COMPARE(program.party.heard(u"party.return"_s).size(), 1);
        const QJsonObject command = program.party.heard(u"party.command"_s).first();
        QCOMPARE(command.value(u"position"_s).toDouble(), 12.5);
        QCOMPARE(command.value(u"requestId"_s).toString().size(), 36);
        QVERIFY(command.value(u"requestId"_s) != program.party.heard(u"party.step"_s).first().value(u"requestId"_s));
    }

    void leavingWorksWithAndWithoutTheSocket()
    {
        {
            Program program;
            QVERIFY(program.follows());
            program.client.leave();
            QVERIFY(program.client.sessionId().isEmpty());
            QTRY_COMPARE(program.party.heard(u"party.leave"_s).size(), 1);
        }
        Program program;
        QVERIFY(program.follows());
        program.socket.stop();
        program.client.handleSessionEnded();
        QVERIFY(!program.client.isConnected());
        std::optional<bool> left;
        program.party.down = true;
        program.client.leave([&left](bool ok, const QString &) { left = ok; });
        QTRY_VERIFY(left.has_value());
        QVERIFY(!*left);
        QCOMPARE(program.client.sessionId(), program.party.id);
        program.party.down = false;
        program.client.leave();
        QTRY_VERIFY(program.client.sessionId().isEmpty());
    }

    void noticesEndAndBeginAParty()
    {
        Program program;
        QVERIFY(program.follows());
        QSignalSpy notices(&program.client, &PartyClient::noticeReceived);
        program.party.notice(u"party_ended"_s, u"partySaturday00000002"_s);
        QTRY_COMPARE(notices.size(), 1);
        QCOMPARE(program.client.sessionId(), program.party.id);
        program.party.notice(u"removed"_s);
        QTRY_COMPARE(notices.size(), 2);
        QVERIFY(program.client.sessionId().isEmpty());
        QVERIFY(program.client.state().isEmpty());
        // The account joins in a browser.
        program.party.notice(u"joined"_s);
        QTRY_VERIFY(!program.client.state().isEmpty());
        QVERIFY(!program.party.last(u"party.join"_s).contains(u"deviceId"_s));
    }

    void onlyRefusalsOfThePartyAreReported()
    {
        Program program;
        QVERIFY(program.follows());
        QSignalSpy refusals(&program.client, &PartyClient::refused);
        program.party.broadcast({{u"type"_s, u"error"_s}, {u"reason"_s, u"unknown_type"_s}, {u"message"_s, u"No."_s}});
        program.party.broadcast({{u"type"_s, u"error"_s}, {u"reason"_s, u"party_full"_s}, {u"message"_s, u"The party is full."_s}});
        QTRY_COMPARE(refusals.size(), 1);
        QCOMPARE(refusals.first().at(1).toString(), u"The party is full."_s);
    }

    void songsAreAddedInOrder()
    {
        Program program;
        QVERIFY(program.follows());
        std::optional<bool> added;
        program.client.addToQueue(u"song"_s, {u"song-1"_s, u"song-2"_s}, [&added](bool ok, const QString &) { added = ok; });
        QTRY_VERIFY(added.has_value());
        QVERIFY(*added);
        QCOMPARE(program.party.added.size(), 2);
        QCOMPARE(program.party.added.last(), (QJsonObject{{u"type"_s, u"song"_s}, {u"id"_s, u"song-2"_s}}));
    }

    void anotherAccountForgetsTheParty()
    {
        Program program;
        QVERIFY(program.follows());
        program.client.attach(nullptr, {}, nullptr);
        QVERIFY(program.client.sessionId().isEmpty());
        QVERIFY(!program.client.isConnected());
        QVERIFY(program.party.heard(u"party.leave"_s).isEmpty());
    }
};

QTEST_GUILESS_MAIN(PartyClientTest)
#include "tst_party_client.moc"
