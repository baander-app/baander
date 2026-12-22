#include "core/api_client.h"
#include "core/device_flow.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/qr_code.h"
#include "core/tpm_key_store.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QDir>
#include <QFileInfo>
#include <QJsonDocument>
#include <QJsonObject>
#include <QNetworkAccessManager>
#include <QSignalSpy>
#include <QTcpServer>
#include <QTemporaryDir>
#include <QTest>

#include <memory>
#include <sys/stat.h>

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

QJsonObject deviceAuthorization(const QString &deviceCode, const QString &userCode, int expiresIn, int interval)
{
    return QJsonObject{
        {u"device_code"_s, deviceCode},
        {u"user_code"_s, userCode},
        {u"verification_uri"_s, u"https://baander.app/device"_s},
        {u"verification_uri_complete"_s, u"https://baander.app/device?user_code="_s + userCode},
        {u"expires_in"_s, expiresIn},
        {u"interval"_s, interval},
    };
}

QJsonObject tokenResponse(const QString &access, const QString &refresh)
{
    return QJsonObject{
        {u"access_token"_s, access},
        {u"token_type"_s, u"DPoP"_s},
        {u"expires_in"_s, 3600},
        {u"refresh_token"_s, refresh},
        {u"scope"_s, u"profile library playlist preferences live"_s},
    };
}

QJsonObject profile(const QString &subject, const QString &name)
{
    return QJsonObject{
        {u"data"_s, QJsonObject{{u"publicId"_s, subject}, {u"name"_s, name}}},
    };
}

struct CoreFixture {
    QTemporaryDir directory;
    FileKeyStore fileStore;
    TpmKeyStore tpmStore;
    KeyStorage keyStorage;
    MemberStore memberStore;

    explicit CoreFixture()
        : fileStore(QDir(directory.path()).filePath(u"keys"_s))
        , tpmStore(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileStore, tpmStore, [] { return TpmProbeResult::missing(); })
        , memberStore(QDir(directory.path()).filePath(u"members"_s))
    {
    }

    int fileKeyCount() const
    {
        return QDir(fileStore.directory()).entryList({u"*.key"_s}, QDir::Files).size();
    }
};

/** Counts token polls as the client sends them, so a poll on its way to the server is already counted. */
class PollCountingManager : public QNetworkAccessManager
{
public:
    int polls = 0;

protected:
    QNetworkReply *createRequest(Operation operation, const QNetworkRequest &request, QIODevice *body) override
    {
        if (request.url().path() == u"/api/oauth/token"_s) ++polls;
        return QNetworkAccessManager::createRequest(operation, request, body);
    }
};

} // namespace

class DeviceFlowTest : public QObject
{
    Q_OBJECT

private slots:
    void pendingThenApprovedAddsMemberAndQrEncodesVerificationUriComplete()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());

        LocalHttpServer server;
        auto authorizeCount = std::make_shared<int>(0);
        auto tokenCount = std::make_shared<int>(0);
        auto meCount = std::make_shared<int>(0);
        auto authorizeBody = std::make_shared<QByteArray>();
        auto tokenBodies = std::make_shared<QList<QByteArray>>();
        auto meAuthorization = std::make_shared<QByteArray>();
        auto authorizeDpop = std::make_shared<QByteArray>();
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                ++*authorizeCount;
                *authorizeBody = request.body;
                *authorizeDpop = request.headers.value("dpop");
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"BCDF-GHJK"_s, 900, 5));
            }
            if (request.path == "/api/oauth/token") {
                ++*tokenCount;
                tokenBodies->append(request.body);
                if (*tokenCount == 1) {
                    return jsonResponse(400, QJsonObject{
                        {u"error"_s, u"authorization_pending"_s},
                        {u"error_description"_s, u"The user has not approved yet."_s},
                    });
                }
                return jsonResponse(200, tokenResponse(u"access-alex"_s, u"refresh-alex"_s));
            }
            if (request.path == "/api/auth/me") {
                ++*meCount;
                *meAuthorization = request.headers.value("authorization");
                return jsonResponse(200, profile(u"member_alex_00000001"_s, u"Alex"_s));
            }
            return jsonResponse(404, QJsonObject{{u"error"_s, u"not_found"_s}});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.005);
        QSignalSpy signedInSpy(&flow, &DeviceFlow::memberSignedIn);

        flow.startNewMemberSignIn(u"Living Room TV"_s);
        QTRY_VERIFY_WITH_TIMEOUT(flow.state() == DeviceFlow::State::WaitingForApproval, 2000);

        QCOMPARE(flow.userCode(), u"BCDF-GHJK"_s);
        QCOMPARE(flow.verificationUri(), u"https://baander.app/device"_s);
        QCOMPARE(flow.verificationUriComplete(), u"https://baander.app/device?user_code=BCDF-GHJK"_s);
        QCOMPARE(flow.intervalSeconds(), 5);
        QCOMPARE(flow.serverBaseUrl(), server.baseUrl().toString());
        const QrCode expectedQr = QrCode::encodeText(flow.verificationUriComplete());
        QVERIFY(expectedQr.isValid());
        QCOMPARE(flow.qrMatrix(), expectedQr.toVariantList());

        QTRY_VERIFY_WITH_TIMEOUT(flow.state() == DeviceFlow::State::Completed, 5000);
        QCOMPARE(signedInSpy.count(), 1);
        QCOMPARE(fixture.memberStore.count(), 1);
        const Member member = fixture.memberStore.members().first();
        QCOMPARE(signedInSpy.at(0).at(0).toString(), member.id);
        QCOMPARE(member.subject, u"member_alex_00000001"_s);
        QCOMPARE(member.displayName, u"Alex"_s);
        QVERIFY(member.avatar.isEmpty());
        QVERIFY(member.keyBackend == KeyBackend::File);
        QVERIFY(!member.needsApproval);
        QVERIFY(fixture.fileStore.contains(member.keyId));

        const auto tokens = fixture.memberStore.loadTokens(member.id);
        QVERIFY(tokens.has_value());
        QCOMPARE(tokens->accessToken, u"access-alex"_s);
        QCOMPARE(tokens->refreshToken, u"refresh-alex"_s);
        QCOMPARE(tokens->scope, u"profile library playlist preferences live"_s);
        QVERIFY(tokens->expiresAt > QDateTime::currentDateTimeUtc().addSecs(3000));
        struct stat tokenStat {};
        const QString tokenPath = fixture.memberStore.tokenFilePath(member.id);
        QCOMPARE(::stat(QFile::encodeName(tokenPath).constData(), &tokenStat), 0);
        QCOMPARE(tokenStat.st_mode & 07777, 0600);

        QCOMPARE(*authorizeCount, 1);
        QCOMPARE(*tokenCount, 2);
        QCOMPARE(*meCount, 1);
        const QJsonObject authorizeJson = QJsonDocument::fromJson(*authorizeBody).object();
        QCOMPARE(authorizeJson.value(u"client_id"_s).toString(), u"baander_tv_device_001"_s);
        QCOMPARE(authorizeJson.value(u"scope"_s).toString(), u"profile library playlist preferences live"_s);
        QCOMPARE(authorizeJson.value(u"device_name"_s).toString(), u"Living Room TV"_s);
        QVERIFY(!authorizeDpop->isEmpty());
        for (const QByteArray &body : *tokenBodies) {
            const QJsonObject tokenJson = QJsonDocument::fromJson(body).object();
            QCOMPARE(tokenJson.value(u"grant_type"_s).toString(), u"urn:ietf:params:oauth:grant-type:device_code"_s);
            QCOMPARE(tokenJson.value(u"client_id"_s).toString(), u"baander_tv_device_001"_s);
            QCOMPARE(tokenJson.value(u"device_code"_s).toString(), u"device-code-1"_s);
        }
        QCOMPARE(QString::fromUtf8(*meAuthorization), u"DPoP access-alex"_s);
    }

    void slowDownRaisesPollingIntervalByFiveSecondsAndCancelRemovesPendingKey()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());

        LocalHttpServer server;
        auto tokenCount = std::make_shared<int>(0);
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"SLOW-CODE"_s, 900, 1));
            }
            if (request.path == "/api/oauth/token") {
                ++*tokenCount;
                if (*tokenCount == 1) {
                    return jsonResponse(400, QJsonObject{
                        {u"error"_s, u"slow_down"_s},
                        {u"error_description"_s, u"Polling too fast."_s},
                    });
                }
                return jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
            }
            return jsonResponse(404, QJsonObject{});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.002);
        flow.startNewMemberSignIn();
        QTRY_VERIFY_WITH_TIMEOUT(flow.intervalSeconds() == 6, 3000);
        QTRY_VERIFY_WITH_TIMEOUT(*tokenCount >= 2, 3000);
        QCOMPARE(flow.intervalSeconds(), 6);
        QCOMPARE(fixture.fileKeyCount(), 1);
        QCOMPARE(fixture.memberStore.count(), 0);

        flow.cancel();
        QVERIFY(flow.state() == DeviceFlow::State::Idle);
        QCOMPARE(fixture.fileKeyCount(), 0);
        QVERIFY(flow.userCode().isEmpty());
        QVERIFY(flow.qrMatrix().isEmpty());
    }

    void expiredCodeIsReplacedWithoutUserAction()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());

        LocalHttpServer server;
        auto authorizeCount = std::make_shared<int>(0);
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                ++*authorizeCount;
                if (*authorizeCount == 1) {
                    return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"AAAA-AAAA"_s, 2, 5));
                }
                return jsonResponse(200, deviceAuthorization(u"device-code-2"_s, u"BBBB-BBBB"_s, 900, 5));
            }
            if (request.path == "/api/oauth/token") {
                return jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
            }
            return jsonResponse(404, QJsonObject{});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.1);
        QSignalSpy codeSpy(&flow, &DeviceFlow::codeChanged);
        flow.startNewMemberSignIn();
        QTRY_VERIFY_WITH_TIMEOUT(flow.userCode() == u"AAAA-AAAA"_s, 2000);
        const QVariantList firstMatrix = flow.qrMatrix();

        QTRY_VERIFY_WITH_TIMEOUT(flow.userCode() == u"BBBB-BBBB"_s, 3000);
        QVERIFY(flow.state() == DeviceFlow::State::WaitingForApproval);
        QCOMPARE(*authorizeCount, 2);
        QVERIFY(flow.qrMatrix() != firstMatrix);
        QVERIFY(codeSpy.count() >= 2);
        QCOMPARE(flow.qrMatrix(), QrCode::encodeText(u"https://baander.app/device?user_code=BBBB-BBBB"_s).toVariantList());
        flow.cancel();
    }

    void deniedCodeShowsNoticeAndRequestsANewCode()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());

        LocalHttpServer server;
        auto authorizeCount = std::make_shared<int>(0);
        auto tokenCount = std::make_shared<int>(0);
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                ++*authorizeCount;
                if (*authorizeCount == 1) {
                    return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"DENY-ONE"_s, 900, 1));
                }
                return jsonResponse(200, deviceAuthorization(u"device-code-2"_s, u"DENY-TWO"_s, 900, 1));
            }
            if (request.path == "/api/oauth/token") {
                ++*tokenCount;
                if (*tokenCount == 1) {
                    return jsonResponse(400, QJsonObject{
                        {u"error"_s, u"access_denied"_s},
                        {u"error_description"_s, u"The user denied the request."_s},
                    });
                }
                return jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
            }
            return jsonResponse(404, QJsonObject{});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.005);
        QSignalSpy deniedSpy(&flow, &DeviceFlow::codeDenied);
        // The first code lasts a few milliseconds, less than a busy machine needs between two polls.
        QStringList codes;
        connect(&flow, &DeviceFlow::codeChanged, &flow, [&] {
            if (!flow.userCode().isEmpty() && !codes.contains(flow.userCode())) codes.append(flow.userCode());
        });
        flow.startNewMemberSignIn();
        QTRY_VERIFY_WITH_TIMEOUT(flow.userCode() == u"DENY-TWO"_s, 5000);
        QCOMPARE(codes, (QStringList{u"DENY-ONE"_s, u"DENY-TWO"_s}));

        QCOMPARE(deniedSpy.count(), 1);
        QCOMPARE(*authorizeCount, 2);
        QVERIFY(flow.state() == DeviceFlow::State::WaitingForApproval);
        QVERIFY(!flow.notice().isEmpty());
        QVERIFY(flow.notice().contains(u"denied"_s, Qt::CaseInsensitive));
        flow.cancel();
    }

    void reapprovalApprovedByADifferentAccountIsRefusedAndOffersToAddIt()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());
        const auto key = fixture.fileStore.create(u"a-key"_s);
        QVERIFY(key != nullptr);
        Member alice;
        alice.id = u"member-a"_s;
        alice.subject = u"subject-alice"_s;
        alice.displayName = u"Alice"_s;
        alice.keyId = u"a-key"_s;
        alice.keyBackend = KeyBackend::File;
        QVERIFY(fixture.memberStore.add(alice));
        TokenPair oldTokens;
        oldTokens.accessToken = u"old-access"_s;
        oldTokens.refreshToken = u"old-refresh"_s;
        oldTokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        oldTokens.scope = u"library"_s;
        QVERIFY(fixture.memberStore.saveTokens(alice.id, oldTokens));

        LocalHttpServer server;
        auto revokeBody = std::make_shared<QByteArray>();
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"MISM-ONE"_s, 900, 1));
            }
            if (request.path == "/api/oauth/token") {
                return jsonResponse(200, tokenResponse(u"ben-access"_s, u"ben-refresh"_s));
            }
            if (request.path == "/api/auth/me") {
                return jsonResponse(200, profile(u"subject-ben"_s, u"Ben"_s));
            }
            if (request.path == "/api/oauth/revoke") {
                *revokeBody = request.body;
                return jsonResponse(200, QJsonObject{});
            }
            return jsonResponse(404, QJsonObject{});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.005);
        QSignalSpy mismatchSpy(&flow, &DeviceFlow::subjectMismatch);
        flow.startReapproval(alice.id, u"Living room"_s);
        QTRY_VERIFY_WITH_TIMEOUT(flow.state() == DeviceFlow::State::SubjectMismatch, 5000);

        QCOMPARE(mismatchSpy.count(), 1);
        QCOMPARE(mismatchSpy.at(0).at(0).toString(), u"member-a"_s);
        QCOMPARE(mismatchSpy.at(0).at(1).toString(), u"subject-ben"_s);
        QCOMPARE(mismatchSpy.at(0).at(2).toString(), u"Ben"_s);
        QVERIFY(flow.offerAddMember());
        QCOMPARE(flow.mismatchDisplayName(), u"Ben"_s);
        QVERIFY(flow.errorMessage().isEmpty());

        QTRY_VERIFY_WITH_TIMEOUT(!revokeBody->isEmpty(), 2000);
        QCOMPARE(QJsonDocument::fromJson(*revokeBody).object().value(u"token"_s).toString(), u"ben-refresh"_s);

        QCOMPARE(fixture.memberStore.count(), 1);
        const Member stored = fixture.memberStore.members().first();
        QCOMPARE(stored.id, u"member-a"_s);
        QCOMPARE(stored.subject, u"subject-alice"_s);
        QCOMPARE(stored.displayName, u"Alice"_s);
        QCOMPARE(stored.keyId, u"a-key"_s);
        QVERIFY(!stored.needsApproval);
        const auto tokens = fixture.memberStore.loadTokens(alice.id);
        QVERIFY(tokens.has_value());
        QCOMPARE(tokens->refreshToken, u"old-refresh"_s);
        QCOMPARE(tokens->accessToken, u"old-access"_s);
        QVERIFY(fixture.fileStore.contains(u"a-key"_s));
    }

    void reapprovalOfTheSameAccountClearsItsApprovalMarkAndUpdatesTokens()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());
        const auto key = fixture.fileStore.create(u"a-key"_s);
        QVERIFY(key != nullptr);
        Member alice;
        alice.id = u"member-a"_s;
        alice.subject = u"subject-alice"_s;
        alice.displayName = u"Alice"_s;
        alice.keyId = u"a-key"_s;
        alice.keyBackend = KeyBackend::File;
        alice.needsApproval = true;
        QVERIFY(fixture.memberStore.add(alice));
        TokenPair oldTokens;
        oldTokens.accessToken = u"old-access"_s;
        oldTokens.refreshToken = u"old-refresh"_s;
        oldTokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(-10);
        QVERIFY(fixture.memberStore.saveTokens(alice.id, oldTokens));

        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"SAME-ONE"_s, 900, 1));
            }
            if (request.path == "/api/oauth/token") {
                return jsonResponse(200, tokenResponse(u"new-access"_s, u"new-refresh"_s));
            }
            if (request.path == "/api/auth/me") {
                return jsonResponse(200, profile(u"subject-alice"_s, u"Alice Cooper"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.005);
        QSignalSpy signedInSpy(&flow, &DeviceFlow::memberSignedIn);
        flow.startReapproval(alice.id);
        QTRY_VERIFY_WITH_TIMEOUT(flow.state() == DeviceFlow::State::Completed, 5000);

        QCOMPARE(signedInSpy.count(), 1);
        QCOMPARE(fixture.memberStore.count(), 1);
        const Member stored = fixture.memberStore.members().first();
        QCOMPARE(stored.id, u"member-a"_s);
        QVERIFY(!stored.needsApproval);
        QCOMPARE(stored.displayName, u"Alice Cooper"_s);
        QCOMPARE(stored.keyId, u"a-key"_s);
        const auto tokens = fixture.memberStore.loadTokens(alice.id);
        QVERIFY(tokens.has_value());
        QCOMPARE(tokens->accessToken, u"new-access"_s);
        QCOMPARE(tokens->refreshToken, u"new-refresh"_s);
    }

    void unreachableServerShowsConfiguredUrlErrorAndRecoversAutomatically()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());

        quint16 port = 0;
        {
            QTcpServer probe;
            QVERIFY(probe.listen(QHostAddress::LocalHost, 0));
            port = probe.serverPort();
        }
        const QUrl baseUrl(QStringLiteral("http://127.0.0.1:%1").arg(port));

        ApiClient api;
        api.setBaseUrl(baseUrl);
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.01);
        QSignalSpy unreachableSpy(&flow, &DeviceFlow::serverUnreachable);
        flow.startNewMemberSignIn(u"Hall"_s);
        QTRY_VERIFY_WITH_TIMEOUT(unreachableSpy.count() >= 1, 3000);
        QCOMPARE(flow.serverBaseUrl(), baseUrl.toString());
        QCOMPARE(unreachableSpy.at(0).at(0).toString(), baseUrl.toString());
        QVERIFY(unreachableSpy.at(0).at(1).toString().contains(u"cannot be reached"_s));

        LocalHttpServer server(port);
        auto authorizeSeen = std::make_shared<int>(0);
        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                ++*authorizeSeen;
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"BACK-ONE"_s, 900, 1));
            }
            if (request.path == "/api/oauth/token") {
                return jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
            }
            return jsonResponse(404, QJsonObject{});
        });

        QTRY_VERIFY_WITH_TIMEOUT(flow.state() == DeviceFlow::State::WaitingForApproval, 3000);
        QCOMPARE(flow.userCode(), u"BACK-ONE"_s);
        QVERIFY(*authorizeSeen >= 1);
        QVERIFY(flow.errorMessage().isEmpty());
        flow.cancel();
    }

    void pollingStopsWhileInactiveAndResumesWhenActive()
    {
        CoreFixture fixture;
        QVERIFY(fixture.directory.isValid());

        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"IDLE-ONE"_s, 900, 1));
            }
            if (request.path == "/api/oauth/token") {
                return jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
            }
            return jsonResponse(404, QJsonObject{});
        });

        PollCountingManager manager;
        ApiClient api(&manager);
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.01);
        flow.startNewMemberSignIn();
        QTRY_VERIFY_WITH_TIMEOUT(flow.state() == DeviceFlow::State::WaitingForApproval, 2000);
        QTRY_VERIFY_WITH_TIMEOUT(manager.polls >= 1, 2000);

        flow.setActive(false);
        const int pausedCount = manager.polls;
        QTest::qWait(150);
        QCOMPARE(manager.polls, pausedCount);

        flow.setActive(true);
        QTRY_VERIFY_WITH_TIMEOUT(manager.polls > pausedCount, 2000);
        flow.cancel();
    }
};

QTEST_GUILESS_MAIN(DeviceFlowTest)
#include "tst_device_flow.moc"
