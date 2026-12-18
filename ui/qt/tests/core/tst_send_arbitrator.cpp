#include "core/active_member.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_live_session.h"
#include "core/member_live_sessions.h"
#include "core/member_store.h"
#include "core/pin_store.h"
#include "core/playback_adapter.h"
#include "core/send_arbitrator.h"
#include "core/tpm_key_store.h"

#include "fake_session_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QVariantMap>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

struct Fixture
{
    QTemporaryDir directory;
    FileKeyStore fileStore;
    TpmKeyStore tpmStore;
    KeyStorage keyStorage;
    MemberStore store;
    PinStore pins;

    Fixture()
        : fileStore(QDir(directory.path()).filePath(u"keys"_s))
        , tpmStore(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileStore, tpmStore, [] { return TpmProbeResult::missing(); })
        , store(QDir(directory.path()).filePath(u"members"_s))
        , pins(QDir(directory.path()).filePath(u"pins"_s))
    {
    }

    Member addMember(const QString &id, const QString &displayName = {})
    {
        const QString keyId = u"key-"_s + id;
        const auto key = fileStore.create(keyId);
        if (key == nullptr) qFatal("Could not create a test key.");
        Member member;
        member.id = id;
        member.subject = u"subject-"_s + id;
        member.displayName = displayName.isEmpty() ? id : displayName;
        member.keyId = keyId;
        member.keyBackend = KeyBackend::File;
        if (!store.add(member)) qFatal("Could not add a test member.");
        TokenPair tokens;
        tokens.accessToken = u"access-"_s + id;
        tokens.refreshToken = u"refresh-"_s + id;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        tokens.scope = u"profile library playlist preferences live"_s;
        if (!store.saveTokens(id, tokens)) qFatal("Could not save test member tokens.");
        return member;
    }

    QHash<QString, QString> tokens(const QStringList &ids) const
    {
        QHash<QString, QString> result;
        for (const QString &id : ids) result.insert(id, u"access-"_s + id);
        return result;
    }
};

class TestAdapter : public PlaybackAdapter
{
public:
    PlaybackObservation observation;
    bool failPrepare = false;
    QString failReason;
    int prepareCalls = 0;
    int stopCalls = 0;
    int executeCalls = 0;
    int startCalls = 0;

    void prepare(const PlaybackCommand &, PlaybackAdapterCallback done) override
    {
        ++prepareCalls;
        PlaybackAdapterResult result;
        if (failPrepare) {
            result.ok = false;
            result.rejectionReason = failReason;
            result.error = QStringLiteral("Test prepare failure");
        } else {
            result.ok = true;
            result.observation = observation;
        }
        done(result);
    }

    void execute(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        ++executeCalls;
        PlaybackAdapterResult result;
        if (command.type == QStringLiteral("start")) {
            ++startCalls;
            observation.observedState = QStringLiteral("playing");
        } else if (command.type == QStringLiteral("stop")) {
            observation.observedState = QStringLiteral("stopped");
        } else if (command.type == QStringLiteral("play")) {
            observation.observedState = QStringLiteral("playing");
        } else if (command.type == QStringLiteral("pause")) {
            observation.observedState = QStringLiteral("paused");
        }
        result.observation = observation;
        done(result);
    }

    void stop(PlaybackAdapterCallback done) override
    {
        ++stopCalls;
        PlaybackAdapterResult result;
        result.observation = observation;
        result.observation.observedState = QStringLiteral("stopped");
        observation = result.observation;
        done(result);
    }

    PlaybackObservation observe() override { return observation; }
};

class TestGroupState : public WatchTogetherState
{
public:
    bool active = false;
    QStringList members;
    QString starter;
    int endCalls = 0;
    QStringList starterHistory;

    bool isWatchingTogether() const override { return active; }
    QStringList memberIds() const override { return members; }
    QString starterId() const override { return starter; }
    void setStarter(const QString &memberId) override
    {
        starter = memberId;
        starterHistory.append(memberId);
    }
    void endWatchingTogether() override
    {
        ++endCalls;
        active = false;
        members.clear();
        starter.clear();
    }
};

QJsonObject movie(const QString &id)
{
    return QJsonObject{{u"kind"_s, u"video"_s},
                       {u"publicId"_s, id},
                       {u"viewing"_s, QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movieTitle0000000001"_s}}}};
}

QJsonObject song(const QString &id)
{
    return QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, id}};
}

struct Box
{
    Fixture &fixture;
    FakeSessionServer &server;
    MemberLiveSessions sessions;
    ActiveMember active;
    SendArbitrator arbitrator;

    Box(Fixture &fixture, FakeSessionServer &server)
        : fixture(fixture)
        , server(server)
        , sessions(fixture.store, fixture.keyStorage, server.baseUrl(),
                   u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s)
        , active(fixture.store, &sessions)
        , arbitrator(fixture.store, active, &sessions, fixture.pins)
    {
        sessions.setWebSocketUrl(server.webSocketUrl());
        sessions.start();
    }

    MemberLiveSession *session(const QString &id) const { return sessions.session(id); }
};

bool hasAck(const FakeSessionServer &server, const QString &memberId, const QString &type,
            const QString &outcome, const QString &reason = {})
{
    for (const FakeSessionServer::AckRecord &ack : server.acks) {
        if (ack.memberId != memberId || ack.type != type) continue;
        if (ack.ack.value(u"outcome"_s).toString() != outcome) continue;
        if (!reason.isEmpty() && ack.ack.value(u"rejectionReason"_s).toString() != reason) continue;
        return true;
    }
    return false;
}

} // namespace

class SendArbitratorTest : public QObject
{
    Q_OBJECT

private slots:
    void declineKeepsPreviousMemberPlayingAndReportsDeclineToSender()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));
        Box box(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        MemberLiveSession *boxA = box.session(u"member-a"_s);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        QVERIFY(boxA != nullptr && boxB != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered(), 5000);

        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 42.5, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        box.active.switchTo(u"member-a"_s);
        QCOMPARE(box.active.memberId(), u"member-a"_s);
        server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 42.5);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        int wakes = 0;
        box.arbitrator.setWakeFunction([&wakes] { ++wakes; });
        QSignalSpy startedSpy(&box.arbitrator, &SendArbitrator::sendStarted);
        QSignalSpy declinedSpy(&box.arbitrator, &SendArbitrator::promptDeclined);

        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);
        QCOMPARE(box.arbitrator.promptSenderId(), u"member-b"_s);
        QCOMPARE(box.arbitrator.promptSenderName(), u"Ben"_s);
        QCOMPARE(box.arbitrator.promptRemainingSeconds(), 30);
        QVERIFY(box.arbitrator.promptTitle().contains(u"Ben"_s));
        QVERIFY(box.arbitrator.promptMessage().contains(u"Ben"_s));
        QCOMPARE(wakes, 1);
        QCOMPARE(startedSpy.count(), 0);
        QCOMPARE(adapterA.stopCalls, 0);
        QVERIFY(server.closeReports.isEmpty());
        QCOMPARE(adapterB.prepareCalls, 0);

        QVERIFY(box.arbitrator.declinePrompt());
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s, u"declined_at_destination"_s), 5000);
        QCOMPARE(server.member(u"member-b"_s).lastTransferResult.value(u"state"_s).toString(), u"failed"_s);
        QCOMPARE(server.member(u"member-b"_s).lastTransferResult.value(u"rejectionReason"_s).toString(),
                 u"declined_at_destination"_s);
        QCOMPARE(declinedSpy.count(), 1);
        QCOMPARE(declinedSpy.at(0).at(2).toBool(), false);
        QVERIFY(!box.arbitrator.promptOpen());
        QVERIFY(box.active.memberId() == u"member-a"_s);
        QCOMPARE(adapterA.stopCalls, 0);
        QVERIFY(server.closeReports.isEmpty());
        QCOMPARE(server.member(u"member-a"_s).desiredState, u"playing"_s);
        QCOMPARE(adapterB.prepareCalls, 0);
    }

    void timeoutDeclinesAndReportsDeclinedReasonToSender()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));
        Box box(fixture, server);
        box.arbitrator.setPromptTimeoutSeconds(1);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        MemberLiveSession *boxA = box.session(u"member-a"_s);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered(), 5000);
        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 10.0, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        box.active.switchTo(u"member-a"_s);
        server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 10.0);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        QSignalSpy declinedSpy(&box.arbitrator, &SendArbitrator::promptDeclined);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);
        QCOMPARE(box.arbitrator.promptRemainingSeconds(), 1);

        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s, u"declined_at_destination"_s), 5000);
        QVERIFY(!box.arbitrator.promptOpen());
        QCOMPARE(declinedSpy.count(), 1);
        QCOMPARE(declinedSpy.at(0).at(2).toBool(), true);
        QCOMPARE(server.member(u"member-b"_s).lastTransferResult.value(u"state"_s).toString(), u"failed"_s);
        QCOMPARE(server.member(u"member-b"_s).lastTransferResult.value(u"rejectionReason"_s).toString(),
                 u"declined_at_destination"_s);
        QVERIFY(box.active.memberId() == u"member-a"_s);
        QCOMPARE(adapterA.stopCalls, 0);
        QCOMPARE(server.member(u"member-a"_s).desiredState, u"playing"_s);
    }

    void secondSendDuringOpenPromptIsRefusedAsBusy()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        fixture.addMember(u"member-c"_s, u"Cara"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s, u"member-c"_s}));
        Box box(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 3, 5000);
        MemberLiveSession *boxA = box.session(u"member-a"_s);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        MemberLiveSession *boxC = box.session(u"member-c"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered() && boxC->isRegistered(), 5000);
        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 20.0, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        TestAdapter adapterC;
        boxC->setAdapter(&adapterC);
        box.active.switchTo(u"member-a"_s);
        server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 20.0);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        int wakes = 0;
        box.arbitrator.setWakeFunction([&wakes] { ++wakes; });
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);
        QCOMPARE(wakes, 1);

        server.sendTransferPrepare(u"member-c"_s, movie(u"video0000000000000003"_s));
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-c"_s, u"prepare"_s, u"rejected"_s, u"destination_busy"_s), 5000);
        QCOMPARE(server.member(u"member-c"_s).lastTransferResult.value(u"state"_s).toString(), u"failed"_s);
        QCOMPARE(server.member(u"member-c"_s).lastTransferResult.value(u"rejectionReason"_s).toString(),
                 u"destination_busy"_s);
        QVERIFY(box.arbitrator.promptOpen());
        QCOMPARE(box.arbitrator.promptSenderId(), u"member-b"_s);
        QCOMPARE(wakes, 1);
        QCOMPARE(adapterC.prepareCalls, 0);
        QCOMPARE(adapterB.prepareCalls, 0);

        QVERIFY(box.arbitrator.declinePrompt());
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s, u"declined_at_destination"_s), 5000);
        QVERIFY(box.active.memberId() == u"member-a"_s);
        QCOMPARE(adapterA.stopCalls, 0);
    }

    void acceptingSwitchesToSenderReleasesPreviousAndPlays()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));
        Box box(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        MemberLiveSession *boxA = box.session(u"member-a"_s);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered(), 5000);
        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 42.5, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        box.active.switchTo(u"member-a"_s);
        server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 42.5);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        QSignalSpy startedSpy(&box.arbitrator, &SendArbitrator::sendStarted);
        QSignalSpy acceptedSpy(&box.arbitrator, &SendArbitrator::promptAccepted);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);

        QVERIFY(box.arbitrator.acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"prepare"_s, u"prepared"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"start"_s, u"started"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(box.active.memberId() == u"member-b"_s, 5000);
        QCOMPARE(acceptedSpy.count(), 1);
        QCOMPARE(acceptedSpy.at(0).at(0).toString(), u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(adapterB.prepareCalls == 1 && adapterB.startCalls == 1, 5000);
        QVERIFY(adapterA.stopCalls >= 1);
        QCOMPARE(server.controls.size(), 1);
        QCOMPARE(server.controls.first().memberId, u"member-a"_s);
        QCOMPARE(server.controls.first().action, u"stop"_s);
        QCOMPARE(server.closeReports.size(), 1);
        QCOMPARE(server.closeReports.first().memberId, u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"start"_s, u"started"_s), 5000);
        const auto &stateB = server.member(u"member-b"_s);
        QCOMPARE(stateB.desiredState, u"playing"_s);
        QTRY_VERIFY_WITH_TIMEOUT(
            stateB.activeIncarnationId == boxB->endpoint()->endpoint().incarnationId, 5000);
        QCOMPARE(stateB.lastTransferResult.value(u"state"_s).toString(), u"committed"_s);
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.at(0).at(0).toString(), u"member-b"_s);
        QCOMPARE(startedSpy.at(0).at(2).toBool(), true);
        QVERIFY(!box.arbitrator.promptOpen());
        QTRY_VERIFY_WITH_TIMEOUT(!box.arbitrator.acceptedPreparePending(), 5000);
    }

    void failedPrepareAfterAcceptShowsFailureAndOffersPreviousResume()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));
        Box box(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        MemberLiveSession *boxA = box.session(u"member-a"_s);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered(), 5000);
        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 42.5, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        adapterB.failPrepare = true;
        adapterB.failReason = u"audio_codec_unsupported"_s;
        boxB->setAdapter(&adapterB);
        box.active.switchTo(u"member-a"_s);
        server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 42.5);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        QSignalSpy resumeSpy(&box.arbitrator, &SendArbitrator::resumeRequested);
        QSignalSpy failureSpy(&box.arbitrator, &SendArbitrator::failureChanged);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);
        QVERIFY(box.arbitrator.acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(
            hasAck(server, u"member-b"_s, u"prepare"_s, u"rejected"_s, u"audio_codec_unsupported"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.failureOpen(), 5000);
        QCOMPARE(server.member(u"member-b"_s).lastTransferResult.value(u"state"_s).toString(), u"failed"_s);
        QCOMPARE(server.member(u"member-b"_s).lastTransferResult.value(u"rejectionReason"_s).toString(),
                 u"audio_codec_unsupported"_s);
        QCOMPARE(box.arbitrator.failureSenderName(), u"Ben"_s);
        QCOMPARE(box.arbitrator.failureReason(), u"audio_codec_unsupported"_s);
        QVERIFY(box.arbitrator.failureMessage().contains(u"Ben"_s));
        QCOMPARE(box.arbitrator.previousMemberId(), u"member-a"_s);
        QCOMPARE(box.arbitrator.previousMemberName(), u"Alice"_s);
        QCOMPARE(box.arbitrator.previousMedia().value(u"publicId"_s).toString(),
                 u"video0000000000000001"_s);
        QCOMPARE(box.arbitrator.previousPosition(), 42.5);
        QVERIFY(box.arbitrator.resumeText().contains(u"Alice"_s));
        QVERIFY(box.active.memberId() == u"member-b"_s);
        QCOMPARE(resumeSpy.count(), 0);
        QVERIFY(failureSpy.count() >= 1);
        QCOMPARE(adapterA.prepareCalls, 0);
        QVERIFY(!box.arbitrator.acceptedPreparePending());

        QVERIFY(box.arbitrator.resumePrevious());
        QTRY_VERIFY_WITH_TIMEOUT(resumeSpy.count() == 1, 5000);
        QCOMPARE(resumeSpy.at(0).at(0).toString(), u"member-a"_s);
        QCOMPARE(resumeSpy.at(0).at(1).toString(), u"Alice"_s);
        QCOMPARE(resumeSpy.at(0).at(2).toMap().value(u"publicId"_s).toString(),
                 u"video0000000000000001"_s);
        QCOMPARE(resumeSpy.at(0).at(3).toDouble(), 42.5);
        QTRY_VERIFY_WITH_TIMEOUT(box.active.memberId() == u"member-a"_s, 5000);
        QVERIFY(!box.arbitrator.failureOpen());
    }

    void ownSendSkipsPinAndAcceptedSendAsksPinWhenLeavingPlayerForRail()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        QVERIFY(fixture.pins.setPin(u"member-b"_s, u"2468"_s).ok());
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));
        Box box(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        MemberLiveSession *boxA = box.session(u"member-a"_s);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered(), 5000);
        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 15.0, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        box.active.switchTo(u"member-a"_s);
        server.setPlaying(u"member-a"_s, song(u"song00000000000000001"_s), 15.0);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        QSignalSpy startedSpy(&box.arbitrator, &SendArbitrator::sendStarted);
        server.sendTransferPrepare(u"member-a"_s, song(u"song00000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-a"_s, u"prepare"_s, u"prepared"_s), 5000);
        QVERIFY(!box.arbitrator.promptOpen());
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.at(0).at(0).toString(), u"member-a"_s);
        QCOMPARE(startedSpy.at(0).at(2).toBool(), false);
        QVERIFY(!box.arbitrator.railPinRequired());
        QVERIFY(!box.arbitrator.leavePlayer());

        startedSpy.clear();
        QSignalSpy railSpy(&box.arbitrator, &SendArbitrator::railPinPromptRequested);
        QSignalSpy clearedSpy(&box.arbitrator, &SendArbitrator::railPinCleared);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);
        QVERIFY(box.arbitrator.acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"prepare"_s, u"prepared"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(box.active.memberId() == u"member-b"_s, 5000);
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.at(0).at(2).toBool(), true);
        QVERIFY(box.arbitrator.railPinRequired());
        QCOMPARE(box.arbitrator.railPinMemberId(), u"member-b"_s);
        QVERIFY(box.arbitrator.leavePlayer());
        QCOMPARE(railSpy.count(), 1);
        QCOMPARE(railSpy.at(0).at(0).toString(), u"member-b"_s);

        QVERIFY(!box.arbitrator.verifyRailPin(u"member-b"_s, u"0000"_s));
        QCOMPARE(box.arbitrator.railPinErrorMessage(), u"That PIN is incorrect. 4 attempts left."_s);
        QVERIFY(box.arbitrator.railPinRequired());
        QVERIFY(box.arbitrator.verifyRailPin(u"member-b"_s, u"2468"_s));
        QCOMPARE(clearedSpy.count(), 1);
        QVERIFY(!box.arbitrator.railPinRequired());
        QVERIFY(!box.arbitrator.leavePlayer());
    }

    void idlePickerSendPlaysForMemberWithoutPin()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        FakeSessionServer server(fixture.tokens({u"member-b"_s}));
        Box box(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 1, 5000);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxB->isRegistered(), 5000);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        QVERIFY(!box.active.hasActiveMember());

        QSignalSpy startedSpy(&box.arbitrator, &SendArbitrator::sendStarted);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"prepare"_s, u"prepared"_s), 5000);
        QVERIFY(!box.arbitrator.promptOpen());
        QTRY_VERIFY_WITH_TIMEOUT(box.active.memberId() == u"member-b"_s, 5000);
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.at(0).at(2).toBool(), false);
        QVERIFY(!box.arbitrator.railPinRequired());
        QVERIFY(!box.arbitrator.leavePlayer());
    }

    void idlePickerSendWithPinOpensPlayerAndBackAsksPin()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        QVERIFY(fixture.pins.setPin(u"member-b"_s, u"2468"_s).ok());
        FakeSessionServer server(fixture.tokens({u"member-b"_s}));
        Box box(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 1, 5000);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxB->isRegistered(), 5000);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        QVERIFY(!box.active.hasActiveMember());

        QSignalSpy startedSpy(&box.arbitrator, &SendArbitrator::sendStarted);
        QSignalSpy railSpy(&box.arbitrator, &SendArbitrator::railPinPromptRequested);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"prepare"_s, u"prepared"_s), 5000);
        QVERIFY(!box.arbitrator.promptOpen());
        QTRY_VERIFY_WITH_TIMEOUT(box.active.memberId() == u"member-b"_s, 5000);
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.at(0).at(2).toBool(), true);
        QVERIFY(box.arbitrator.railPinRequired());
        QVERIFY(box.arbitrator.leavePlayer());
        QCOMPARE(railSpy.count(), 1);
        QVERIFY(box.arbitrator.verifyRailPin(u"member-b"_s, u"2468"_s));
        QVERIFY(!box.arbitrator.railPinRequired());
    }

    void groupMemberSendPlaysAtOnceAndAcceptedOutsideSendEndsGroup()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        fixture.addMember(u"member-c"_s, u"Cara"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s, u"member-c"_s}));
        Box box(fixture, server);
        TestGroupState group;
        group.active = true;
        group.members = {u"member-a"_s, u"member-b"_s};
        group.starter = u"member-a"_s;
        box.arbitrator.setGroupState(&group);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 3, 5000);
        MemberLiveSession *boxA = box.session(u"member-a"_s);
        MemberLiveSession *boxB = box.session(u"member-b"_s);
        MemberLiveSession *boxC = box.session(u"member-c"_s);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered() && boxC->isRegistered(), 5000);
        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 30.0, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        TestAdapter adapterC;
        boxC->setAdapter(&adapterC);
        box.active.switchTo(u"member-a"_s);
        server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 30.0);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        QSignalSpy startedSpy(&box.arbitrator, &SendArbitrator::sendStarted);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"prepare"_s, u"prepared"_s), 5000);
        QVERIFY(!box.arbitrator.promptOpen());
        QCOMPARE(group.starter, u"member-b"_s);
        QVERIFY(group.members.contains(u"member-a"_s));
        QVERIFY(group.members.contains(u"member-b"_s));
        QCOMPARE(group.endCalls, 0);
        QTRY_VERIFY_WITH_TIMEOUT(box.active.memberId() == u"member-b"_s, 5000);
        QVERIFY(group.starterHistory.contains(u"member-b"_s));
        QCOMPARE(server.closeReports.size(), 1);
        QCOMPARE(server.closeReports.first().memberId, u"member-a"_s);
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.at(0).at(0).toString(), u"member-b"_s);
        QCOMPARE(startedSpy.at(0).at(2).toBool(), false);

        startedSpy.clear();
        server.sendTransferPrepare(u"member-c"_s, movie(u"video0000000000000003"_s));
        QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);
        QCOMPARE(box.arbitrator.promptSenderId(), u"member-c"_s);
        QCOMPARE(box.arbitrator.promptSenderName(), u"Cara"_s);
        QVERIFY(box.arbitrator.acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-c"_s, u"prepare"_s, u"prepared"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(box.active.memberId() == u"member-c"_s, 5000);
        QCOMPARE(group.endCalls, 1);
        QVERIFY(!group.active);
        QVERIFY(group.members.isEmpty());
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.at(0).at(0).toString(), u"member-c"_s);
        QCOMPARE(startedSpy.at(0).at(2).toBool(), true);
        bool bReleased = false;
        for (const auto &report : server.closeReports) {
            if (report.memberId == u"member-b"_s) bReleased = true;
        }
        QVERIFY(bReleased);
    }

    void powerLossDuringPromptFailsSenderTransferAndNewProcessStartsClean()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));
        {
            Box box(fixture, server);
            QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
            MemberLiveSession *boxA = box.session(u"member-a"_s);
            MemberLiveSession *boxB = box.session(u"member-b"_s);
            QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered(), 5000);
            TestAdapter adapterA;
            adapterA.observation = PlaybackObservation{u"playing"_s, 33.0, std::nullopt};
            boxA->setAdapter(&adapterA);
            TestAdapter adapterB;
            boxB->setAdapter(&adapterB);
            box.active.switchTo(u"member-a"_s);
            server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 33.0);
            QTRY_VERIFY_WITH_TIMEOUT(
                boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                    == boxA->endpoint()->endpoint().incarnationId,
                5000);

            server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
            QTRY_VERIFY_WITH_TIMEOUT(box.arbitrator.promptOpen(), 5000);
            server.simulatePowerLoss();
            QCOMPARE(server.member(u"member-b"_s).lastTransferResult.value(u"state"_s).toString(), u"failed"_s);
            QVERIFY(server.closeReports.isEmpty());
            for (MemberLiveSession *session : box.sessions.sessions()) session->stop();
        }

        const int beforeRestart = server.registrations.size();
        Box restarted(fixture, server);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == beforeRestart + 2, 5000);
        MemberLiveSession *newA = restarted.session(u"member-a"_s);
        MemberLiveSession *newB = restarted.session(u"member-b"_s);
        QVERIFY(newA != nullptr && newB != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(newA->isRegistered() && newB->isRegistered(), 5000);
        TestAdapter newAdapterA;
        newAdapterA.observation = PlaybackObservation{u"playing"_s, 5.0, std::nullopt};
        newA->setAdapter(&newAdapterA);
        TestAdapter newAdapterB;
        newB->setAdapter(&newAdapterB);
        QVERIFY(!restarted.arbitrator.promptOpen());
        QVERIFY(!restarted.arbitrator.failureOpen());
        restarted.active.switchTo(u"member-a"_s);
        QCOMPARE(restarted.active.memberId(), u"member-a"_s);

        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(restarted.arbitrator.promptOpen(), 5000);
        QCOMPARE(restarted.arbitrator.promptSenderName(), u"Ben"_s);
        QVERIFY(restarted.arbitrator.acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(hasAck(server, u"member-b"_s, u"prepare"_s, u"prepared"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(restarted.active.memberId() == u"member-b"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(newAdapterB.prepareCalls == 1 && newAdapterB.startCalls == 1, 5000);
    }
};

QTEST_GUILESS_MAIN(SendArbitratorTest)
#include "tst_send_arbitrator.moc"
