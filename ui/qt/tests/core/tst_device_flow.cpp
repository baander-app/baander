#include "core/api_client.h"
#include "core/device_flow.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/tpm_key_store.h"

#include "local_http_server.h"

#include <QDir>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTcpServer>
#include <QTemporaryDir>
#include <QTest>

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
};

} // namespace

class DeviceFlowTest : public QObject
{
    Q_OBJECT

private slots:
    void aMemberSignsInAsTheBuiltInTvClient()
    {
        CoreFixture fixture;
        LocalHttpServer server;
        bool approved = false;
        QJsonObject asked;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                asked = QJsonDocument::fromJson(request.body).object();
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"BCDF-GHJK"_s, 900, 5));
            }
            if (request.path == "/api/oauth/token") {
                return approved ? jsonResponse(200, tokenResponse(u"access-alex"_s, u"refresh-alex"_s))
                                : jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
            }
            return jsonResponse(200, profile(u"member_alex_00000001"_s, u"Alex"_s));
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.005);
        QSignalSpy signedIn(&flow, &DeviceFlow::memberSignedIn);
        QCOMPARE(flow.stateName(), u"idle"_s);
        flow.startNewMemberSignIn(u"Living Room TV"_s);
        QCOMPARE(flow.stateName(), u"requesting"_s);
        QTRY_COMPARE(flow.stateName(), u"waiting"_s);
        QCOMPARE(asked.value(u"client_id"_s).toString(), u"baander_tv_device_001"_s);
        QCOMPARE(asked.value(u"scope"_s).toString(), u"profile library playlist preferences live"_s);
        QCOMPARE(asked.value(u"device_name"_s).toString(), u"Living Room TV"_s);
        QCOMPARE(flow.userCode(), u"BCDF-GHJK"_s);
        QCOMPARE(flow.verificationUri(), u"https://baander.app/device"_s);
        QCOMPARE(flow.verificationUriComplete(), u"https://baander.app/device?user_code=BCDF-GHJK"_s);
        QCOMPARE(flow.intervalSeconds(), 5);
        QCOMPARE(flow.serverBaseUrl(), server.baseUrl().toString());
        const auto code = baander::client::qrCode("https://baander.app/device?user_code=BCDF-GHJK");
        QVERIFY(code);
        QCOMPARE(flow.qrMatrix().size(), qsizetype(code->size()));
        QCOMPARE(flow.qrMatrix().at(4).toList().mid(3, 9),
                 (QVariantList{false, true, true, true, true, true, true, true, false}));

        approved = true;
        QTRY_COMPARE(flow.stateName(), u"completed"_s);
        QCOMPARE(signedIn.count(), 1);
        QCOMPARE(fixture.memberStore.count(), 1);
        const Member member = fixture.memberStore.members().first();
        QCOMPARE(signedIn.first().first().toString(), member.id);
        QCOMPARE(member.displayName, u"Alex"_s);
        QVERIFY(member.keyBackend == KeyBackend::File);
        QVERIFY(fixture.fileStore.contains(member.keyId));
        QCOMPARE(fixture.memberStore.loadTokens(member.id)->refreshToken, u"refresh-alex"_s);
        struct stat tokenStat {};
        QCOMPARE(::stat(QFile::encodeName(fixture.memberStore.tokenFilePath(member.id)).constData(), &tokenStat), 0);
        QCOMPARE(tokenStat.st_mode & 07777, 0600);
    }

    void theApprovalOfAnotherAccountIsNamed()
    {
        CoreFixture fixture;
        QVERIFY(fixture.fileStore.create(u"a-key"_s) != nullptr);
        QVERIFY(fixture.memberStore.add({.id = u"member-a"_s, .subject = u"subject-alice"_s, .displayName = u"Alice"_s,
                                         .avatar = {}, .keyId = u"a-key"_s}));
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"MISM-ONE"_s, 900, 1));
            }
            if (request.path == "/api/oauth/token") return jsonResponse(200, tokenResponse(u"ben-access"_s, u"ben-refresh"_s));
            if (request.path == "/api/auth/me") return jsonResponse(200, profile(u"subject-ben"_s, u"Ben"_s));
            return jsonResponse(200, QJsonObject{});
        });

        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        DeviceFlow flow(&api, fixture.keyStorage, fixture.memberStore);
        flow.setTimeScale(0.005);
        QSignalSpy mismatch(&flow, &DeviceFlow::subjectMismatch);
        flow.startReapproval(u"member-a"_s, u"Living room"_s);
        QTRY_COMPARE(flow.stateName(), u"mismatch"_s);
        QCOMPARE(mismatch.count(), 1);
        QCOMPARE(mismatch.first(), (QVariantList{u"member-a"_s, u"subject-ben"_s, u"Ben"_s}));
        QCOMPARE(flow.mismatchDisplayName(), u"Ben"_s);

        flow.cancel();
        QCOMPARE(flow.stateName(), u"idle"_s);
        QVERIFY(flow.userCode().isEmpty());
        QVERIFY(flow.qrMatrix().isEmpty());
        QVERIFY(flow.mismatchDisplayName().isEmpty());
    }

    void unreachableServerShowsConfiguredUrlErrorAndRecoversAutomatically()
    {
        CoreFixture fixture;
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
        flow.startNewMemberSignIn(u"Hall"_s);
        QTRY_COMPARE(flow.stateName(), u"serverUnreachable"_s);
        QCOMPARE(flow.serverBaseUrl(), baseUrl.toString());
        QVERIFY(flow.errorMessage().contains(u"cannot be reached"_s));

        LocalHttpServer server(port);
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/device/authorize") {
                return jsonResponse(200, deviceAuthorization(u"device-code-1"_s, u"BACK-ONE"_s, 900, 1));
            }
            return jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
        });
        QTRY_COMPARE(flow.stateName(), u"waiting"_s);
        QCOMPARE(flow.userCode(), u"BACK-ONE"_s);
        QVERIFY(flow.errorMessage().isEmpty());
    }
};

QTEST_GUILESS_MAIN(DeviceFlowTest)
#include "tst_device_flow.moc"
