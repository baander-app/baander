#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/key_storage.h"
#include "core/member_api.h"
#include "core/member_store.h"
#include "core/tpm_key_store.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

#include <optional>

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

struct Fixture {
    QTemporaryDir directory;
    FileKeyStore fileKeys;
    TpmKeyStore tpmKeys;
    KeyStorage keyStorage;
    MemberStore store;

    explicit Fixture()
        : fileKeys(QDir(directory.path()).filePath(u"keys"_s))
        , tpmKeys(QDir(directory.path()).filePath(u"tpm"_s))
        , keyStorage(fileKeys, tpmKeys, [] { return TpmProbeResult::missing(); })
        , store(QDir(directory.path()).filePath(u"members"_s))
    {
    }

    Member addMember(const QString &id = u"member-a"_s, bool expired = false)
    {
        Member member;
        member.id = id;
        member.subject = u"subject-"_s + id;
        member.displayName = u"Alex"_s;
        member.keyId = u"key-"_s + id;
        member.keyBackend = KeyBackend::File;
        if (!fileKeys.create(member.keyId)) return {};
        if (!store.add(member)) return {};
        TokenPair tokens;
        tokens.accessToken = u"access-"_s + id;
        tokens.refreshToken = u"refresh-"_s + id;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(expired ? -60 : 3600);
        tokens.scope = u"profile library playlist preferences live"_s;
        if (!store.saveTokens(id, tokens)) return {};
        return member;
    }
};

} // namespace

class MemberApiTest : public QObject
{
    Q_OBJECT

private slots:
    void loadsStoredTokensAndPersistsRefresh()
    {
        Fixture fixture;
        const Member member = fixture.addMember(u"member-b"_s, true);
        LocalHttpServer server;
        auto tokenRequests = std::make_shared<int>(0);
        auto refreshBody = std::make_shared<QByteArray>();
        auto authorization = std::make_shared<QByteArray>();
        server.setHandler([tokenRequests, refreshBody, authorization](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/token") {
                ++*tokenRequests;
                *refreshBody = request.body;
                return jsonResponse(200, QJsonObject{
                    {u"access_token"_s, u"access-new"_s},
                    {u"token_type"_s, u"DPoP"_s},
                    {u"expires_in"_s, 3600},
                    {u"refresh_token"_s, u"refresh-new"_s},
                    {u"scope"_s, u"profile library playlist preferences live"_s},
                });
            }
            *authorization = request.headers.value("authorization");
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{}}});
        });

        MemberApi memberApi(fixture.store, fixture.keyStorage, server.baseUrl(), member.id);
        QVERIFY2(memberApi.isReady(), qPrintable(memberApi.error()));
        std::optional<bool> answered;
        memberApi.client()->get(u"/api/albums/"_s, [&answered](const ApiResponse &response) { answered = response.ok; });
        QTRY_COMPARE_WITH_TIMEOUT(answered, std::optional(true), 5000);
        QCOMPARE(*tokenRequests, 1);
        const QJsonObject body = QJsonDocument::fromJson(*refreshBody).object();
        QCOMPARE(body.value(u"grant_type"_s).toString(), u"refresh_token"_s);
        QCOMPARE(body.value(u"refresh_token"_s).toString(), u"refresh-member-b"_s);
        QCOMPARE(body.value(u"client_id"_s).toString(), u"baander_tv_device_001"_s);
        QCOMPARE(QString::fromUtf8(*authorization), u"DPoP access-new"_s);
        const auto tokens = fixture.store.loadTokens(member.id);
        QVERIFY(tokens.has_value());
        QCOMPARE(tokens->accessToken, u"access-new"_s);
        QCOMPARE(tokens->refreshToken, u"refresh-new"_s);

        MemberApi missingApi(fixture.store, fixture.keyStorage, server.baseUrl(), u"missing"_s);
        QVERIFY(!missingApi.isReady());
        QVERIFY(!missingApi.error().isEmpty());
    }
};

QTEST_GUILESS_MAIN(MemberApiTest)
#include "tst_member_api.moc"
