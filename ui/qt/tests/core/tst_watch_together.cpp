#include "core/active_member.h"
#include "core/api_client.h"
#include "core/device_flow.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_live_session.h"
#include "core/member_live_sessions.h"
#include "core/member_store.h"
#include "core/pin_store.h"
#include "core/playback_adapter.h"
#include "core/send_arbitrator.h"
#include "core/tpm_key_store.h"
#include "core/watch_together.h"
#include "core/watch_together_access.h"
#include "core/watch_together_reporter.h"

#include "fake_session_server.h"
#include "local_http_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUrl>
#include <QVariantMap>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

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

    void configureApi(ApiClient &api, const QUrl &baseUrl, const QString &memberId)
    {
        const auto member = store.find(memberId);
        Q_ASSERT(member.has_value());
        const auto key = keyStorage.loadKey(member->keyId, member->keyBackend);
        Q_ASSERT(key != nullptr);
        api.setBaseUrl(baseUrl);
        api.setClientId(QString::fromLatin1(kTvDeviceClientId));
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-"_s + memberId;
        tokens.refreshToken = u"refresh-"_s + memberId;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        tokens.scope = u"profile library playlist preferences live"_s;
        api.setTokens(tokens);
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
    int stopCalls = 0;

    void prepare(const PlaybackCommand &, PlaybackAdapterCallback done) override
    {
        PlaybackAdapterResult result;
        result.ok = true;
        result.observation = observation;
        done(result);
    }

    void execute(const PlaybackCommand &command, PlaybackAdapterCallback done) override
    {
        PlaybackAdapterResult result;
        result.observation = observation;
        if (command.type == QStringLiteral("stop") || command.type == QStringLiteral("pause")) {
            result.observation.observedState = QStringLiteral("stopped");
            observation = result.observation;
        } else if (command.type == QStringLiteral("play") || command.type == QStringLiteral("start")) {
            result.observation.observedState = QStringLiteral("playing");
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

QJsonObject movie(const QString &id)
{
    return QJsonObject{
        {u"kind"_s, u"video"_s},
        {u"publicId"_s, id},
        {u"viewing"_s, QJsonObject{{u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movieTitle0000000001"_s}}},
    };
}

QString headerText(const LocalHttpServer::Request &request, const QByteArray &name)
{
    return QString::fromUtf8(request.headers.value(name));
}

bool hasPrepareAck(const FakeSessionServer &server, const QString &memberId, const QString &outcome)
{
    for (const FakeSessionServer::AckRecord &ack : server.acks) {
        if (ack.memberId != memberId || ack.type != u"prepare"_s) continue;
        if (ack.ack.value(u"outcome"_s).toString() == outcome) return true;
    }
    return false;
}

} // namespace

class WatchTogetherTest : public QObject
{
    Q_OBJECT

private slots:
    void groupStartStarterCreditsMusicOnlyStarterAndStarterCannotLeaveWhilePlaying()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        fixture.addMember(u"member-c"_s, u"Cara"_s);
        WatchTogether group(fixture.store);

        QVERIFY(!group.start({u"member-a"_s}));
        QVERIFY(!group.isWatchingTogether());

        QVERIFY(group.start({u"member-b"_s, u"member-a"_s, u"member-c"_s}));
        QVERIFY(group.isWatchingTogether());
        QCOMPARE(group.memberIds(), QStringList({u"member-b"_s, u"member-a"_s, u"member-c"_s}));
        QCOMPARE(group.starterId(), u"member-b"_s);
        QCOMPARE(group.creditedMemberIds(u"movie"_s),
                 QStringList({u"member-b"_s, u"member-a"_s, u"member-c"_s}));
        QCOMPARE(group.creditedMemberIds(u"episode"_s),
                 QStringList({u"member-b"_s, u"member-a"_s, u"member-c"_s}));
        QCOMPARE(group.creditedMemberIds(u"song"_s), QStringList({u"member-b"_s}));

        group.setStarter(u"member-c"_s);
        QCOMPARE(group.starterId(), u"member-c"_s);
        QCOMPARE(group.creditedMemberIds(u"song"_s), QStringList({u"member-c"_s}));

        group.setPlaybackActive(true);
        QVERIFY(!group.memberCanLeave(u"member-c"_s));
        QSignalSpy rejectedSpy(&group, &WatchTogether::leaveRejected);
        QVERIFY(!group.leaveMember(u"member-c"_s));
        QCOMPARE(rejectedSpy.count(), 1);
        QVERIFY(group.lastError().contains(u"cannot leave"_s, Qt::CaseInsensitive));
        QVERIFY(group.isWatchingTogether());
        QCOMPARE(group.starterId(), u"member-c"_s);
        QVERIFY(group.leaveMember(u"member-a"_s));
        QCOMPARE(group.memberIds(), QStringList({u"member-b"_s, u"member-c"_s}));
        QVERIFY(group.isWatchingTogether());

        group.setPlaying(false);
        QVERIFY(group.start({u"member-a"_s, u"member-b"_s, u"member-c"_s}));
        QCOMPARE(group.starterId(), u"member-a"_s);
        QVERIFY(group.leaveMember(u"member-a"_s));
        QCOMPARE(group.starterId(), u"member-b"_s);
        QCOMPARE(group.memberIds(), QStringList({u"member-b"_s, u"member-c"_s}));
        QVERIFY(group.isWatchingTogether());

        group.setPlaybackActive(true);
        group.endWatchingTogether();
        QVERIFY(!group.isWatchingTogether());
        QVERIFY(group.memberIds().isEmpty());
        QVERIFY(group.starterId().isEmpty());
        QVERIFY(!group.playbackActive());
    }

    void groupSendReleasesPreviousStarterKeepsMemberAndAcceptedOutsideSendEndsGroup()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        fixture.addMember(u"member-c"_s, u"Cara"_s);
        FakeSessionServer server(fixture.tokens({u"member-a"_s, u"member-b"_s, u"member-c"_s}));
        MemberLiveSessions sessions(fixture.store, fixture.keyStorage, server.baseUrl(),
                                    u"11111111-1111-4111-8111-111111111111"_s, u"Living room TV"_s);
        ActiveMember active(fixture.store, &sessions);
        SendArbitrator arbitrator(fixture.store, active, &sessions, fixture.pins);
        WatchTogether group(fixture.store);
        QVERIFY(group.start({u"member-a"_s, u"member-b"_s}));
        arbitrator.setGroupState(&group);
        sessions.setWebSocketUrl(server.webSocketUrl());
        sessions.start();
        QTRY_VERIFY_WITH_TIMEOUT(server.registrations.size() == 3, 5000);
        MemberLiveSession *boxA = sessions.session(u"member-a"_s);
        MemberLiveSession *boxB = sessions.session(u"member-b"_s);
        MemberLiveSession *boxC = sessions.session(u"member-c"_s);
        QVERIFY(boxA != nullptr && boxB != nullptr && boxC != nullptr);
        QTRY_VERIFY_WITH_TIMEOUT(boxA->isRegistered() && boxB->isRegistered() && boxC->isRegistered(), 5000);
        TestAdapter adapterA;
        adapterA.observation = PlaybackObservation{u"playing"_s, 30.0, std::nullopt};
        boxA->setAdapter(&adapterA);
        TestAdapter adapterB;
        boxB->setAdapter(&adapterB);
        TestAdapter adapterC;
        boxC->setAdapter(&adapterC);
        active.switchTo(u"member-a"_s);
        server.setPlaying(u"member-a"_s, movie(u"video0000000000000001"_s), 30.0);
        QTRY_VERIFY_WITH_TIMEOUT(
            boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).toString()
                == boxA->endpoint()->endpoint().incarnationId,
            5000);

        QSignalSpy startedSpy(&arbitrator, &SendArbitrator::sendStarted);
        server.sendTransferPrepare(u"member-b"_s, movie(u"video0000000000000002"_s));
        QTRY_VERIFY_WITH_TIMEOUT(hasPrepareAck(server, u"member-b"_s, u"prepared"_s), 5000);
        QVERIFY(!arbitrator.promptOpen());
        QCOMPARE(group.starterId(), u"member-b"_s);
        QVERIFY(group.isWatchingTogether());
        QVERIFY(group.memberIds().contains(u"member-a"_s));
        QVERIFY(group.memberIds().contains(u"member-b"_s));
        QTRY_VERIFY_WITH_TIMEOUT(active.memberId() == u"member-b"_s, 5000);
        QCOMPARE(server.closeReports.first().memberId, u"member-a"_s);
        QVERIFY(server.controls.size() >= 1);
        QCOMPARE(server.controls.first().memberId, u"member-a"_s);
        QCOMPARE(server.controls.first().action, u"stop"_s);
        QVERIFY(adapterA.stopCalls >= 1);
        QVERIFY(boxA->isRegistered());
        QCOMPARE(server.member(u"member-a"_s).desiredState, u"paused"_s);
        QVERIFY(server.member(u"member-a"_s).activeIncarnationId.isEmpty());
        QVERIFY(boxA->endpoint()->snapshot().value(u"activeIncarnationId"_s).isNull());
        QCOMPARE(startedSpy.count(), 1);
        QCOMPARE(startedSpy.first().at(0).toString(), u"member-b"_s);

        server.sendTransferPrepare(u"member-c"_s, movie(u"video0000000000000003"_s));
        QTRY_VERIFY_WITH_TIMEOUT(arbitrator.promptOpen(), 5000);
        QCOMPARE(arbitrator.promptSenderId(), u"member-c"_s);
        QVERIFY(arbitrator.acceptPrompt());
        QTRY_VERIFY_WITH_TIMEOUT(hasPrepareAck(server, u"member-c"_s, u"prepared"_s), 5000);
        QTRY_VERIFY_WITH_TIMEOUT(active.memberId() == u"member-c"_s, 5000);
        QVERIFY(!group.isWatchingTogether());
        QVERIFY(group.memberIds().isEmpty());
        QVERIFY(group.starterId().isEmpty());

        bool shutdownDone = false;
        sessions.shutdown([&](bool, const QString &) { shutdownDone = true; });
        QTRY_VERIFY_WITH_TIMEOUT(shutdownDone, 5000);
    }

    void accessCheckNamesMembersWithoutTitleAccess()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            const QString authorization = headerText(request, QByteArrayLiteral("authorization"));
            if (request.path == "/api/movies/movie-arrival-00001") {
                return authorization.contains(u"access-member-a"_s)
                    ? jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{}}})
                    : jsonResponse(404, QJsonObject{});
            }
            if (request.path == "/api/tv/episodes/episode-arrival01") {
                return authorization.contains(u"access-member-b"_s)
                    ? jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{}}})
                    : jsonResponse(404, QJsonObject{});
            }
            return jsonResponse(404, QJsonObject{});
        });
        ApiClient apiA;
        ApiClient apiB;
        fixture.configureApi(apiA, server.baseUrl(), u"member-a"_s);
        fixture.configureApi(apiB, server.baseUrl(), u"member-b"_s);
        WatchTogetherAccess access(fixture.store, [&](const QString &memberId) -> ApiClient * {
            if (memberId == u"member-a"_s) return &apiA;
            if (memberId == u"member-b"_s) return &apiB;
            return nullptr;
        });

        WatchTogetherAccess::Result movieResult;
        bool done = false;
        access.checkAccess(u"movie"_s, u"movie-arrival-00001"_s, {u"member-a"_s, u"member-b"_s},
                           [&](const WatchTogetherAccess::Result &result) {
            movieResult = result;
            done = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);
        QCOMPARE(movieResult.allowedIds, QStringList({u"member-a"_s}));
        QCOMPARE(movieResult.deniedIds, QStringList({u"member-b"_s}));
        QVERIFY(movieResult.warningText().contains(u"Ben"_s));
        QVERIFY(movieResult.warningText().contains(u"no credit"_s));
        QCOMPARE(movieResult.excludedMembers().size(), 1);
        const QVariantMap excluded = movieResult.excludedMembers().first().toMap();
        QCOMPARE(excluded.value(u"id"_s).toString(), u"member-b"_s);
        QCOMPARE(excluded.value(u"displayName"_s).toString(), u"Ben"_s);

        WatchTogetherAccess::Result episodeResult;
        done = false;
        access.checkAccess(u"episode"_s, u"episode-arrival01"_s, {u"member-a"_s, u"member-b"_s},
                           [&](const WatchTogetherAccess::Result &result) {
            episodeResult = result;
            done = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);
        QCOMPARE(episodeResult.allowedIds, QStringList({u"member-b"_s}));
        QCOMPARE(episodeResult.deniedIds, QStringList({u"member-a"_s}));
        QVERIFY(episodeResult.warningText().contains(u"Alice"_s));
    }

    void reporterMirrorsProgressAndCreditsOnlyToCreditedMembersWithAccess()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        fixture.addMember(u"member-a"_s, u"Alice"_s);
        fixture.addMember(u"member-b"_s, u"Ben"_s);
        fixture.addMember(u"member-c"_s, u"Cara"_s);
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/movies/movie-arrival-00001") {
                const QString authorization = headerText(request, QByteArrayLiteral("authorization"));
                return authorization.contains(u"access-member-c"_s)
                    ? jsonResponse(404, QJsonObject{})
                    : jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{}}});
            }
            if (request.path.endsWith(QByteArrayLiteral("/credits"))) {
                return LocalHttpServer::Response{204, {}, QByteArray()};
            }
            if (request.path.endsWith(QByteArrayLiteral("/progress"))) {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"recorded"_s, true}}}});
            }
            return jsonResponse(404, QJsonObject{});
        });
        ApiClient apiA;
        ApiClient apiB;
        ApiClient apiC;
        fixture.configureApi(apiA, server.baseUrl(), u"member-a"_s);
        fixture.configureApi(apiB, server.baseUrl(), u"member-b"_s);
        fixture.configureApi(apiC, server.baseUrl(), u"member-c"_s);
        auto apiFor = [&](const QString &memberId) -> ApiClient * {
            if (memberId == u"member-a"_s) return &apiA;
            if (memberId == u"member-b"_s) return &apiB;
            if (memberId == u"member-c"_s) return &apiC;
            return nullptr;
        };
        WatchTogether group(fixture.store);
        QVERIFY(group.start({u"member-a"_s, u"member-b"_s, u"member-c"_s}));
        WatchTogetherAccess access(fixture.store, apiFor);
        QStringList excluded;
        bool accessDone = false;
        access.checkAccess(u"movie"_s, u"movie-arrival-00001"_s,
                           {u"member-a"_s, u"member-b"_s, u"member-c"_s},
                           [&](const WatchTogetherAccess::Result &result) {
            excluded = result.deniedIds;
            accessDone = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(accessDone, 5000);
        QCOMPARE(excluded, QStringList({u"member-c"_s}));
        const int requestsBeforeReports = server.requests().size();

        WatchTogetherReporter reporter(&group);
        reporter.setApiResolver(apiFor);
        reporter.setExcludedMemberIds(excluded);
        reporter.beginTitle(u"video-arrival"_s, u"episode"_s, u"episode-arrival01"_s,
                            u"episode-arrival01"_s);
        QCOMPARE(reporter.progressRecipients(), QStringList({u"member-b"_s}));
        QCOMPARE(reporter.creditsRecipients(), QStringList({u"member-b"_s}));

        const QJsonObject starterProgress{
            {u"titleKind"_s, u"episode"_s},
            {u"titleId"_s, u"episode-arrival01"_s},
            {u"positionSeconds"_s, 30.0},
            {u"action"_s, u"progress"_s},
            {u"sourceGeneration"_s, u"generation-1"_s},
            {u"reportedAt"_s, u"2026-12-18T12:00:30.000Z"_s},
        };
        reporter.mirrorProgress(starterProgress);
        reporter.mirrorProgress(starterProgress, u"song"_s);
        reporter.setClock([] { return QDateTime::fromString(u"2026-12-18T12:05:00.000Z"_s, Qt::ISODateWithMs); });
        reporter.reportCredits(110.0);
        reporter.reportCredits(110.0);

        QTRY_VERIFY_WITH_TIMEOUT(server.requests().size() >= requestsBeforeReports + 2, 5000);
        QTest::qWait(100);
        QList<LocalHttpServer::Request> reportRequests;
        for (int i = requestsBeforeReports; i < server.requests().size(); ++i) {
            reportRequests.append(server.requests().at(i));
        }
        QCOMPARE(reportRequests.size(), 2);
        const LocalHttpServer::Request progressRequest = reportRequests.at(0);
        QCOMPARE(progressRequest.path, QByteArrayLiteral("/api/activity/videos/video-arrival/progress"));
        QVERIFY(headerText(progressRequest, QByteArrayLiteral("authorization")).contains(u"access-member-b"_s));
        const QJsonObject progressBody = QJsonDocument::fromJson(progressRequest.body).object();
        QCOMPARE(progressBody.value(u"action"_s).toString(), u"progress"_s);
        QCOMPARE(progressBody.value(u"positionSeconds"_s).toDouble(), 30.0);
        QVERIFY(!progressBody.contains(u"sourceGeneration"_s));

        const LocalHttpServer::Request creditsRequest = reportRequests.at(1);
        QCOMPARE(creditsRequest.path, QByteArrayLiteral("/api/activity/videos/video-arrival/credits"));
        QVERIFY(headerText(creditsRequest, QByteArrayLiteral("authorization")).contains(u"access-member-b"_s));
        const QJsonObject creditsBody = QJsonDocument::fromJson(creditsRequest.body).object();
        QCOMPARE(creditsBody.value(u"episodeId"_s).toString(), u"episode-arrival01"_s);
        QCOMPARE(creditsBody.value(u"positionSeconds"_s).toDouble(), 110.0);
        QVERIFY(creditsBody.value(u"reportedAt"_s).toString().startsWith(u"2026-12-18T12:05:00"_s));
        for (const auto &request : reportRequests) {
            QVERIFY(!headerText(request, QByteArrayLiteral("authorization")).contains(u"access-member-c"_s));
            QVERIFY(!headerText(request, QByteArrayLiteral("authorization")).contains(u"access-member-a"_s));
        }
    }
};

QTEST_GUILESS_MAIN(WatchTogetherTest)
#include "tst_watch_together.moc"
