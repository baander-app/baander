#include "core/api_client.h"
#include "core/base64url.h"
#include "core/file_key_store.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

QJsonObject proofClaims(const LocalHttpServer::Request &request)
{
    const QString proof = QString::fromUtf8(request.headers.value("dpop"));
    const QStringList parts = proof.split(u'.');
    if (parts.size() != 3) return {};
    return QJsonDocument::fromJson(base64UrlDecode(parts.at(1))).object();
}

QJsonObject proofHeader(const LocalHttpServer::Request &request)
{
    const QString proof = QString::fromUtf8(request.headers.value("dpop"));
    const QStringList parts = proof.split(u'.');
    if (parts.size() != 3) return {};
    return QJsonDocument::fromJson(base64UrlDecode(parts.at(0))).object();
}

} // namespace

class ApiClientTest : public QObject
{
    Q_OBJECT

private slots:
    void nonceChallengeRetriesOnceWithNewNonce()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        const auto key = store.create(u"member-a"_s);
        QVERIFY(key != nullptr);

        LocalHttpServer server;
        auto calls = std::make_shared<int>(0);
        server.setHandler([calls](const LocalHttpServer::Request &) {
            ++(*calls);
            if (*calls == 1) {
                return LocalHttpServer::Response{
                    400,
                    {{"DPoP-Nonce", "nonce-1"}, {"Content-Type", "application/json"}},
                    "{\"error\":\"use_dpop_nonce\",\"error_description\":\"Authorization server requires nonce in DPoP proof.\"}",
                };
            }
            return LocalHttpServer::Response{200, {{"Content-Type", "application/json"}}, "{\"answer\":42}"};
        });

        ApiClient client;
        client.setBaseUrl(server.baseUrl());
        client.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-token"_s;
        tokens.refreshToken = u"refresh-token"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        client.setTokens(tokens);

        bool done = false;
        ApiResponse result;
        client.get(u"/api/example"_s, [&](const ApiResponse &response) {
            result = response;
            done = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);

        QVERIFY(result.ok);
        QCOMPARE(result.status, 200);
        QCOMPARE(result.json.object().value(u"answer"_s).toInt(), 42);
        QCOMPARE(client.dpopNonce(), u"nonce-1"_s);

        QCOMPARE(server.requests().size(), 2);
        const auto &first = server.requests().at(0);
        const auto &second = server.requests().at(1);
        QCOMPARE(first.method, QByteArrayLiteral("GET"));
        QCOMPARE(second.method, QByteArrayLiteral("GET"));
        QCOMPARE(QString::fromUtf8(first.path), u"/api/example"_s);
        QCOMPARE(QString::fromUtf8(second.path), u"/api/example"_s);
        QCOMPARE(QString::fromUtf8(first.headers.value("authorization")), u"DPoP access-token"_s);
        QCOMPARE(QString::fromUtf8(second.headers.value("authorization")), u"DPoP access-token"_s);

        const QJsonObject firstClaims = proofClaims(first);
        const QJsonObject secondClaims = proofClaims(second);
        QVERIFY(!firstClaims.contains(u"nonce"_s));
        QCOMPARE(secondClaims.value(u"nonce"_s).toString(), u"nonce-1"_s);
        QCOMPARE(firstClaims.value(u"htm"_s).toString(), u"GET"_s);
        QCOMPARE(secondClaims.value(u"htm"_s).toString(), u"GET"_s);
        const QString expectedHtu = server.baseUrl().toString() + u"/api/example"_s;
        QCOMPARE(firstClaims.value(u"htu"_s).toString(), expectedHtu);
        QCOMPARE(secondClaims.value(u"htu"_s).toString(), expectedHtu);
        QCOMPARE(firstClaims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-token"_s));
        QCOMPARE(secondClaims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-token"_s));
        QCOMPARE(proofHeader(first).value(u"typ"_s).toString(), u"dpop+jwt"_s);
        QCOMPARE(proofHeader(first).value(u"alg"_s).toString(), u"EdDSA"_s);
    }

    void nonceChallengeRetriesOnlyOnce()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        const auto key = store.create(u"member-b"_s);
        QVERIFY(key != nullptr);

        LocalHttpServer server;
        auto calls = std::make_shared<int>(0);
        server.setHandler([calls](const LocalHttpServer::Request &) {
            ++(*calls);
            const QByteArray nonce = QByteArray("nonce-") + QByteArray::number(*calls);
            return LocalHttpServer::Response{
                400,
                {{"DPoP-Nonce", nonce}, {"Content-Type", "application/json"}},
                "{\"error\":\"use_dpop_nonce\",\"error_description\":\"Authorization server requires nonce in DPoP proof.\"}",
            };
        });

        ApiClient client;
        client.setBaseUrl(server.baseUrl());
        client.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-token"_s;
        tokens.refreshToken = u"refresh-token"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        client.setTokens(tokens);

        bool done = false;
        ApiResponse result;
        client.get(u"/api/example"_s, [&](const ApiResponse &response) {
            result = response;
            done = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);

        QVERIFY(!result.ok);
        QCOMPARE(result.status, 400);
        QCOMPARE(server.requests().size(), 2);
        QCOMPARE(client.dpopNonce(), u"nonce-2"_s);
        QCOMPARE(proofClaims(server.requests().at(1)).value(u"nonce"_s).toString(), u"nonce-1"_s);
    }

    void expiredAccessTokenRefreshesOnceAndConcurrentRequestsWait()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        const auto key = store.create(u"member-c"_s);
        QVERIFY(key != nullptr);

        LocalHttpServer server;
        auto tokenRequests = std::make_shared<int>(0);
        auto getRequests = std::make_shared<int>(0);
        server.setHandler([tokenRequests, getRequests](const LocalHttpServer::Request &request) {
            if (request.path == "/api/oauth/token") {
                ++(*tokenRequests);
                return LocalHttpServer::Response{
                    200,
                    {{"DPoP-Nonce", "token-nonce"}, {"Content-Type", "application/json"}},
                    "{\"access_token\":\"access-new\",\"token_type\":\"DPoP\",\"expires_in\":3600,\"refresh_token\":\"refresh-new\",\"scope\":\"library\"}",
                };
            }
            ++(*getRequests);
            return LocalHttpServer::Response{
                200,
                {{"Content-Type", "application/json"}},
                QByteArray("{\"path\":\"") + request.path + QByteArray("\"}"),
            };
        });

        ApiClient client;
        client.setBaseUrl(server.baseUrl());
        client.setClientId(u"tv-client"_s);
        client.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-old"_s;
        tokens.refreshToken = u"refresh-old"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(-60);
        client.setTokens(tokens);
        QSignalSpy tokensChangedSpy(&client, &ApiClient::tokensChanged);

        int doneCount = 0;
        QList<ApiResponse> responses;
        const auto collect = [&](const ApiResponse &response) {
            responses.append(response);
            ++doneCount;
        };
        client.get(u"/api/a"_s, collect);
        client.get(u"/api/b"_s, collect);
        QTRY_COMPARE_WITH_TIMEOUT(doneCount, 2, 5000);

        QCOMPARE(*tokenRequests, 1);
        QCOMPARE(*getRequests, 2);
        QCOMPARE(server.requests().size(), 3);
        QCOMPARE(QString::fromUtf8(server.requests().at(0).path), u"/api/oauth/token"_s);

        const auto &refreshRequest = server.requests().at(0);
        const QJsonObject refreshBody = QJsonDocument::fromJson(refreshRequest.body).object();
        QCOMPARE(refreshBody.value(u"grant_type"_s).toString(), u"refresh_token"_s);
        QCOMPARE(refreshBody.value(u"refresh_token"_s).toString(), u"refresh-old"_s);
        QCOMPARE(refreshBody.value(u"client_id"_s).toString(), u"tv-client"_s);
        QVERIFY(!refreshRequest.headers.contains("authorization"));
        const QJsonObject refreshClaims = proofClaims(refreshRequest);
        QVERIFY(!refreshClaims.contains(u"ath"_s));
        QVERIFY(!refreshClaims.contains(u"nonce"_s));

        for (int i = 1; i <= 2; ++i) {
            const auto &request = server.requests().at(i);
            QCOMPARE(QString::fromUtf8(request.headers.value("authorization")), u"DPoP access-new"_s);
            const QJsonObject claims = proofClaims(request);
            QCOMPARE(claims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-new"_s));
            QCOMPARE(claims.value(u"nonce"_s).toString(), u"token-nonce"_s);
        }

        QCOMPARE(tokensChangedSpy.count(), 1);
        QCOMPARE(client.tokens().accessToken, u"access-new"_s);
        QCOMPARE(client.tokens().refreshToken, u"refresh-new"_s);
        QCOMPARE(client.tokens().scope, u"library"_s);
        QVERIFY(client.tokens().expiresAt > QDateTime::currentDateTimeUtc().addSecs(3500));
        QCOMPARE(client.dpopNonce(), u"token-nonce"_s);

        QCOMPARE(responses.size(), 2);
        for (const ApiResponse &response : responses) {
            QVERIFY(response.ok);
            QCOMPARE(response.status, 200);
            QVERIFY(response.json.object().value(u"path"_s).toString().startsWith(u"/api/"_s));
        }
    }

    void validAccessTokenDoesNotRefresh()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore store(directory.path());
        const auto key = store.create(u"member-d"_s);
        QVERIFY(key != nullptr);

        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) {
            return LocalHttpServer::Response{200, {{"Content-Type", "application/json"}}, "{\"ok\":true}"};
        });

        ApiClient client;
        client.setBaseUrl(server.baseUrl());
        client.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-valid"_s;
        tokens.refreshToken = u"refresh-valid"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        client.setTokens(tokens);

        bool done = false;
        ApiResponse result;
        client.get(u"/api/example"_s, [&](const ApiResponse &response) {
            result = response;
            done = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);

        QVERIFY(result.ok);
        QCOMPARE(server.requests().size(), 1);
        QCOMPARE(QString::fromUtf8(server.requests().at(0).path), u"/api/example"_s);
        QCOMPARE(QString::fromUtf8(server.requests().at(0).headers.value("authorization")), u"DPoP access-valid"_s);
    }
};

QTEST_GUILESS_MAIN(ApiClientTest)
#include "tst_api_client.moc"
