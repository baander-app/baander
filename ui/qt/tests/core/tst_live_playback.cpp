#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_live_session.h"
#include "core/member_live_sessions.h"
#include "core/member_store.h"
#include "core/playback_adapter.h"
#include "core/tpm_key_store.h"

#include "fake_session_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonArray>
#include <QJsonObject>
#include <QSet>
#include <QTemporaryDir>
#include <QTest>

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

    Fixture()
        : fileStore(QDir(directory.path()).filePath(u"keys"_s))
        , tpmStore(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileStore, tpmStore, [] { return TpmProbeResult::missing(); })
        , store(QDir(directory.path()).filePath(u"members"_s))
    {
    }

    Member addMember(const QString &id)
    {
        const QString keyId = u"key-"_s + id;
        auto key = fileStore.create(keyId);
        if (key == nullptr) qFatal("Could not create a test key.");
        Member member;
        member.id = id;
        member.subject = u"subject-"_s + id;
        member.displayName = id;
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
        result.observation = observation;
        if (command.type == QStringLiteral("stop")) {
            result.observation.observedState = QStringLiteral("stopped");
            observation = result.observation;
        } else if (command.type == QStringLiteral("play")) {
            result.observation.observedState = QStringLiteral("playing");
            observation = result.observation;
        }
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

QJsonObject song(const QString &id)
{
    return QJsonObject{{u"kind"_s, u"song"_s}, {u"publicId"_s, id}};
}

QJsonObject movie(const QString &id)
{
    return QJsonObject{{u"kind"_s, u"video"_s},
                       {u"publicId"_s, id},
                       {u"viewing"_s, QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movieTitle0000000001"_s}}}};
}

} // namespace

class LivePlaybackTest : public QObject
{
    Q_OBJECT

private slots:
    void twoMembersEachGetSocketEndpointAndOwnSnapshotDestinations()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s);
        fixture.addMember(u"member-b"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));

        MemberLiveSessions sessions(fixture.store, fixture.keyStorage, server.baseUrl(),
                                    u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s);
        sessions.setWebSocketUrl(server.webSocketUrl());
        sessions.start();

        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        MemberLiveSession *a = sessions.session(u"member-a"_s);
        MemberLiveSession *b = sessions.session(u"member-b"_s);
        QVERIFY(a != nullptr);
        QVERIFY(b != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(a->isRegistered() && b->isRegistered(), 5000);

        QCOMPARE(server.tickets.size(), 2);
        for (const FakeSessionServer::TicketRecord &ticket : server.tickets) {
            QCOMPARE(ticket.origin, server.expectedOrigin());
            QVERIFY(ticket.hasDpop);
        }
        QCOMPARE(server.handshakes.size(), 2);
        for (const FakeSessionServer::HandshakeRecord &handshake : server.handshakes) {
            QCOMPARE(handshake.origin, server.expectedOrigin());
        }

        QSet<QString> members;
        QSet<QString> destinationIds;
        for (const FakeSessionServer::Registration &registration : server.registrations) {
            members.insert(registration.memberId);
            destinationIds.insert(registration.endpointId);
            QCOMPARE(registration.deviceId, u"11111111-1111-4111-8111-111111111111"_s);
            QCOMPARE(registration.name, u"Living room TV"_s);
            QCOMPARE(registration.kind, u"tv"_s);
            QVERIFY(registration.capabilities.contains(u"song"_s));
            QVERIFY(registration.capabilities.contains(u"video"_s));
            QCOMPARE(registration.pageId, processPageIdentity());
            QCOMPARE(a->pageId(), registration.pageId);
            QCOMPARE(b->pageId(), registration.pageId);
        }
        QCOMPARE(members.size(), 2);
        QCOMPARE(destinationIds.size(), 2);

        for (MemberLiveSession *session : {a, b}) {
            const QJsonObject snapshot = session->endpoint()->snapshot();
            const QJsonArray destinations = snapshot.value(u"destinations"_s).toArray();
            QCOMPARE(destinations.size(), 1);
            const QJsonObject destination = destinations.first().toObject();
            QCOMPARE(destination.value(u"kind"_s).toString(), u"tv"_s);
            QCOMPARE(destination.value(u"available"_s).toBool(), true);
            QCOMPARE(destination.value(u"incarnationId"_s).toString(),
                     session->endpoint()->endpoint().incarnationId);
            QCOMPARE(destination.value(u"destinationId"_s).toString(),
                     session->endpoint()->endpoint().destinationId);
            QCOMPARE(snapshot.value(u"activeIncarnationId"_s), QJsonValue::Null);
        }
        QVERIFY(a->endpoint()->endpoint().destinationId != b->endpoint()->endpoint().destinationId);

        bool shutdownDone = false;
        sessions.shutdown([&](bool, const QString &) { shutdownDone = true; });
        QTRY_VERIFY_WITH_TIMEOUT(shutdownDone, 5000);
    }

    void failedPreparesAlwaysReturnAReason()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s}));

        MemberLiveSession session(fixture.store, fixture.keyStorage, u"member-a"_s, server.baseUrl(),
                                  u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s);
        session.setWebSocketUrl(server.webSocketUrl());
        TestAdapter adapter;
        session.setAdapter(&adapter);
        session.start();
        QTRY_VERIFY_WITH_TIMEOUT(session.isRegistered(), 5000);

        // An adapter rejection keeps its reason.
        adapter.failPrepare = true;
        adapter.failReason = u"audio_codec_unsupported"_s;
        server.sendTransferPrepare(u"member-a"_s, movie(u"video0000000000000001"_s));
        QTRY_VERIFY_WITH_TIMEOUT(server.acks.size() == 1, 5000);
        QCOMPARE(server.acks.last().type, u"prepare"_s);
        QCOMPARE(server.acks.last().ack.value(u"outcome"_s).toString(), u"rejected"_s);
        QCOMPARE(server.acks.last().ack.value(u"rejectionReason"_s).toString(), u"audio_codec_unsupported"_s);

        // A failure without a reason still names one.
        adapter.failReason.clear();
        server.sendTransferPrepare(u"member-a"_s, movie(u"video0000000000000001"_s));
        QTRY_VERIFY_WITH_TIMEOUT(server.acks.size() == 2, 5000);
        QCOMPARE(server.acks.last().ack.value(u"outcome"_s).toString(), u"rejected"_s);
        QCOMPARE(server.acks.last().ack.value(u"rejectionReason"_s).toString(), u"unknown"_s);

        // A prompt refusal keeps its own server reason and never reaches the player.
        int prepareCallsBefore = adapter.prepareCalls;
        session.setPrepareDecision([](const PlaybackCommand &) { return QStringLiteral("destination_busy"); });
        server.sendTransferPrepare(u"member-a"_s, movie(u"video0000000000000001"_s));
        QTRY_VERIFY_WITH_TIMEOUT(server.acks.size() == 3, 5000);
        QCOMPARE(server.acks.last().ack.value(u"rejectionReason"_s).toString(), u"destination_busy"_s);
        QCOMPARE(adapter.prepareCalls, prepareCallsBefore);

        session.stop();
    }

    void socketDropKeepsPageIdentityQueuesReportsAndReRegisters()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s}));

        MemberLiveSession session(fixture.store, fixture.keyStorage, u"member-a"_s, server.baseUrl(),
                                  u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s);
        session.setWebSocketUrl(server.webSocketUrl());
        session.setReconnectPolicy(60, 120);
        session.start();
        QTRY_VERIFY_WITH_TIMEOUT(session.isRegistered(), 5000);
        const FakeSessionServer::Registration first = server.registrations.last();
        QCOMPARE(first.epoch, 1);

        server.dropSocket(u"member-a"_s);
        QTRY_VERIFY_WITH_TIMEOUT(!session.isConnected(), 5000);
        QVERIFY(!session.isRegistered());

        const QString firstReportedAt = u"2026-12-18T20:00:01.000Z"_s;
        const QString secondReportedAt = u"2026-12-18T20:00:02.000Z"_s;
        session.queueReport(u"/api/test/reports"_s, QJsonObject{
            {u"reportedAt"_s, firstReportedAt}, {u"positionSeconds"_s, 12.5},
        });
        session.queueReport(u"/api/test/reports"_s, QJsonObject{
            {u"reportedAt"_s, secondReportedAt}, {u"positionSeconds"_s, 15.0},
        });
        QCOMPARE(session.reports()->size(), 2);
        QCOMPARE(server.reports.size(), 0);

        QTRY_VERIFY_WITH_TIMEOUT(session.isRegistered(), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        const FakeSessionServer::Registration second = server.registrations.last();
        QCOMPARE(second.memberId, first.memberId);
        QCOMPARE(second.endpointId, first.endpointId);
        QCOMPARE(second.pageId, first.pageId);
        QCOMPARE(second.pageId, processPageIdentity());
        QCOMPARE(second.epoch, first.epoch + 1);
        QVERIFY(second.incarnationId != first.incarnationId);
        QVERIFY(session.endpoint()->endpoint().incarnationId == second.incarnationId);

        QTRY_VERIFY_WITH_TIMEOUT(server.reports.size() == 2, 5000);
        QCOMPARE(server.reports.at(0).body.value(u"reportedAt"_s).toString(), firstReportedAt);
        QCOMPARE(server.reports.at(0).body.value(u"positionSeconds"_s).toDouble(), 12.5);
        QCOMPARE(server.reports.at(1).body.value(u"reportedAt"_s).toString(), secondReportedAt);
        QCOMPARE(server.reports.at(1).body.value(u"positionSeconds"_s).toDouble(), 15.0);
        QVERIFY(server.reports.at(0).seq < server.reports.at(1).seq);
        // Reports waited for the registration answer after the reconnect.
        QVERIFY(second.seq < server.reports.at(0).seq);
        // The server records a report before its answer reaches the client, which dequeues it.
        QTRY_VERIFY_WITH_TIMEOUT(session.reports()->size() == 0, 5000);
        session.stop();
    }

    void leavingMemberReleasesSessionAndNextSendArrivesAsPrepare()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s);
        fixture.addMember(u"member-b"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));

        MemberLiveSessions sessions(fixture.store, fixture.keyStorage, server.baseUrl(),
                                    u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s);
        sessions.setWebSocketUrl(server.webSocketUrl());
        sessions.start();
        QTRY_VERIFY_WITH_TIMEOUT(sessions.session(u"member-a"_s) != nullptr
                                 && sessions.session(u"member-b"_s) != nullptr, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(sessions.session(u"member-a"_s)->isRegistered()
                                 && sessions.session(u"member-b"_s)->isRegistered(), 5000);

        MemberLiveSession *boxB = sessions.session(u"member-b"_s);
        const QString bOldCapability = boxB->endpoint()->endpoint().capability;
        TestAdapter adapterB;
        adapterB.observation = PlaybackObservation{u"playing"_s, 42.5, std::nullopt};
        boxB->setAdapter(&adapterB);
        FakeSessionServer::Registration bFirst;
        for (const auto &registration : server.registrations) {
            if (registration.memberId == u"member-b"_s) bFirst = registration;
        }
        QCOMPARE(bFirst.memberId, u"member-b"_s);
        server.setPlaying(u"member-b"_s, song(u"song00000000000000001"_s), 42.5);
        QTRY_VERIFY_WITH_TIMEOUT(boxB->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                                 == boxB->endpoint()->endpoint().incarnationId, 5000);

        bool leaveDone = false;
        bool leaveOk = false;
        QString leaveError;
        sessions.leaveMember(u"member-b"_s, [&](bool ok, const QString &error) {
            leaveDone = true;
            leaveOk = ok;
            leaveError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(leaveDone, 5000);
        QVERIFY2(leaveOk, qPrintable(leaveError));

        const FakeSessionServer::Registration bFresh = server.registrations.last();
        QCOMPARE(bFresh.memberId, u"member-b"_s);
        QCOMPARE(bFresh.endpointId, bFirst.endpointId);
        QCOMPARE(bFresh.pageId, bFirst.pageId);
        QCOMPARE(bFresh.epoch, bFirst.epoch + 1);
        QVERIFY(bFresh.incarnationId != bFirst.incarnationId);

        QCOMPARE(server.controls.size(), 1);
        QCOMPARE(server.controls.first().memberId, u"member-b"_s);
        QCOMPARE(server.controls.first().action, u"stop"_s);
        QCOMPARE(server.acks.size(), 1);
        QCOMPARE(server.acks.first().type, u"stop"_s);
        QCOMPARE(server.acks.first().ack.value(u"outcome"_s).toString(), u"stopped"_s);
        QCOMPARE(server.closeReports.size(), 1);
        QCOMPARE(server.closeReports.first().memberId, u"member-b"_s);
        QVERIFY(server.acks.first().seq < server.closeReports.first().seq);
        QVERIFY(server.closeReports.first().seq < bFresh.seq);
        QCOMPARE(server.closeReports.first().body.value(u"incarnationId"_s).toString(), bFirst.incarnationId);
        QCOMPARE(server.closeReports.first().capability, bOldCapability);
        // The close named the old capability and the fresh endpoint uses its own.
        QVERIFY(server.closeReports.first().capability != boxB->endpoint()->endpoint().capability);

        const auto &stateB = server.member(u"member-b"_s);
        QVERIFY(stateB.activeIncarnationId.isEmpty());
        QCOMPARE(stateB.desiredState, u"paused"_s);
        QCOMPARE(stateB.observedState, u"paused"_s);
        QCOMPARE(boxB->endpoint()->endpoint().incarnationId, bFresh.incarnationId);
        QVERIFY(boxB->isRegistered());
        QVERIFY(sessions.session(u"member-a"_s)->isRegistered());

        // AE8: after the switch B's next send is a transfer with a prepare, not a direct control.
        boxB->setPrepareDecision([](const PlaybackCommand &) { return QStringLiteral("declined_at_destination"); });
        const int commandsBefore = server.commandsSent.size();
        const int acksBefore = server.acks.size();
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000001"_s), 0.0);
        QTRY_VERIFY_WITH_TIMEOUT(server.acks.size() == acksBefore + 1, 5000);
        QVERIFY(server.commandsSent.size() > commandsBefore);
        const FakeSessionServer::CommandRecord prepare = server.commandsSent.last();
        QCOMPARE(prepare.memberId, u"member-b"_s);
        QCOMPARE(prepare.type, u"prepare"_s);
        const FakeSessionServer::AckRecord refused = server.acks.last();
        QCOMPARE(refused.type, u"prepare"_s);
        QCOMPARE(refused.ack.value(u"outcome"_s).toString(), u"rejected"_s);
        QCOMPARE(refused.ack.value(u"rejectionReason"_s).toString(), u"declined_at_destination"_s);
        const auto &afterRefusal = server.member(u"member-b"_s);
        QVERIFY(afterRefusal.activeIncarnationId.isEmpty());
        QCOMPARE(afterRefusal.lastTransferResult.value(u"state"_s).toString(), u"failed"_s);
        QCOMPARE(afterRefusal.lastTransferResult.value(u"rejectionReason"_s).toString(), u"declined_at_destination"_s);
        QVERIFY(server.snapshotForTest(u"member-b"_s).value(u"transfer"_s).isNull());

        bool shutdownDone = false;
        sessions.shutdown([&](bool, const QString &) { shutdownDone = true; });
        QTRY_VERIFY_WITH_TIMEOUT(shutdownDone, 5000);
    }

    void exitingAppSendsCloseReportsForEveryMember()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s);
        fixture.addMember(u"member-b"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s}));

        MemberLiveSessions sessions(fixture.store, fixture.keyStorage, server.baseUrl(),
                                    u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s);
        sessions.setWebSocketUrl(server.webSocketUrl());
        sessions.start();
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 2, 5000);
        MemberLiveSession *a = sessions.session(u"member-a"_s);
        MemberLiveSession *b = sessions.session(u"member-b"_s);
        QTRY_VERIFY_WITH_TIMEOUT(a->isRegistered() && b->isRegistered(), 5000);

        server.setPlaying(u"member-a"_s, song(u"song00000000000000001"_s), 11.0);
        server.setPlaying(u"member-b"_s, song(u"song00000000000000002"_s), 22.0);
        QTRY_VERIFY_WITH_TIMEOUT(a->endpoint()->snapshot().value(u"revision"_s).toInt() > 0
                                 && b->endpoint()->snapshot().value(u"revision"_s).toInt() > 0, 5000);
        const QString aIncarnation = a->endpoint()->endpoint().incarnationId;
        const QString bIncarnation = b->endpoint()->endpoint().incarnationId;
        const QString aCapability = a->endpoint()->endpoint().capability;
        const QString bCapability = b->endpoint()->endpoint().capability;
        const int registrationCount = server.registrations.size();

        bool shutdownDone = false;
        bool shutdownOk = false;
        QString shutdownError;
        sessions.shutdown([&](bool ok, const QString &error) {
            shutdownDone = true;
            shutdownOk = ok;
            shutdownError = error;
        });
        QTRY_VERIFY_WITH_TIMEOUT(shutdownDone, 5000);
        QVERIFY2(shutdownOk, qPrintable(shutdownError));

        QCOMPARE(server.closeReports.size(), 2);
        QHash<QString, FakeSessionServer::CloseRecord> byMember;
        for (const auto &report : server.closeReports) byMember.insert(report.memberId, report);
        QVERIFY(byMember.contains(u"member-a"_s));
        QVERIFY(byMember.contains(u"member-b"_s));
        QCOMPARE(byMember.value(u"member-a"_s).body.value(u"incarnationId"_s).toString(), aIncarnation);
        QCOMPARE(byMember.value(u"member-a"_s).capability, aCapability);
        QCOMPARE(byMember.value(u"member-a"_s).body.value(u"checkpoint"_s).toObject().value(u"position"_s).toDouble(), 11.0);
        QCOMPARE(byMember.value(u"member-b"_s).body.value(u"incarnationId"_s).toString(), bIncarnation);
        QCOMPARE(byMember.value(u"member-b"_s).capability, bCapability);
        QCOMPARE(byMember.value(u"member-b"_s).body.value(u"checkpoint"_s).toObject().value(u"position"_s).toDouble(), 22.0);
        QCOMPARE(server.registrations.size(), registrationCount);
        QVERIFY(!a->isConnected());
        QVERIFY(!b->isConnected());
    }
};

QTEST_GUILESS_MAIN(LivePlaybackTest)
#include "tst_live_playback.moc"
