#include "core/api_client.h"
#include "core/file_key_store.h"

#include "local_http_server.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTcpServer>
#include <QTcpSocket>
#include <QTest>

using namespace Qt::StringLiterals;
using namespace baander::core;

namespace {

QByteArray decoded(const QString &part)
{
    return QByteArray::fromBase64(part.toLatin1(), QByteArray::Base64UrlEncoding);
}

QJsonObject proofClaims(const LocalHttpServer::Request &request)
{
    const QString proof = QString::fromUtf8(request.headers.value("dpop"));
    const QStringList parts = proof.split(u'.');
    if (parts.size() != 3) return {};
    return QJsonDocument::fromJson(decoded(parts.at(1))).object();
}

} // namespace

class ApiClientTest : public QObject
{
    Q_OBJECT

private slots:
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

    void onlyAServerThatTakesRequestsIsLive()
    {
        auto server = std::make_unique<LocalHttpServer>();
        bool draining = false;
        int status = 200;
        server->setHandler([&](const LocalHttpServer::Request &) {
            return LocalHttpServer::Response{status, {{"Content-Type", "application/json"}},
                                             draining ? "{\"status\":\"ok\",\"draining\":true}" : "{\"status\":\"ok\"}"};
        });
        // Nobody is signed in and there is no key to prove anything with.
        ApiClient client;
        client.setBaseUrl(server->baseUrl());
        QList<bool> answers;
        const auto check = [&] { client.checkLive([&](bool live) { answers.append(live); }); };

        check();
        QTRY_COMPARE(answers, QList<bool>{true});
        QCOMPARE(server->requests().first().path, "/live");
        QVERIFY(!server->requests().first().headers.contains("authorization"));
        QVERIFY(!server->requests().first().headers.contains("dpop"));
        draining = true;
        check();
        QTRY_COMPARE(answers, (QList<bool>{true, false}));
        draining = false;
        status = 503;
        check();
        QTRY_COMPARE(answers, (QList<bool>{true, false, false}));
        server.reset();
        check();
        QTRY_COMPARE(answers, (QList<bool>{true, false, false, false}));
    }

    void streamsOnlyTheBodyOfASuccessfulAnswer()
    {
        QTemporaryDir directory;
        FileKeyStore store(directory.path());
        LocalHttpServer server;
        const QByteArray track(300'000, 't');
        server.setHandler([&server, &track](const LocalHttpServer::Request &) {
            if (server.requests().size() == 1) {
                return LocalHttpServer::Response{
                    400, {{"DPoP-Nonce", "nonce-1"}, {"Content-Type", "application/json"}}, "{\"error\":\"use_dpop_nonce\"}"};
            }
            return LocalHttpServer::Response{200, {{"Content-Type", "audio/ogg"}}, track};
        });
        ApiClient client;
        client.setBaseUrl(server.baseUrl());
        client.setDpopKey(store.create(u"member-e"_s));
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        client.setTokens(tokens);

        QByteArray received;
        QList<ApiResponse> answers;
        const auto stream = client.stream(u"/api/stream/track?id=song-1"_s);
        connect(stream.get(), &ApiStream::received, this, [&](const QByteArray &bytes) { received += bytes; });
        connect(stream.get(), &ApiStream::finished, this, [&](const ApiResponse &response) { answers.append(response); });
        QTRY_COMPARE(answers.size(), 1);
        QVERIFY(answers.first().ok);
        QVERIFY(answers.first().body.isEmpty());
        QCOMPARE(received, track);
        QCOMPARE(server.requests().size(), 2);
        QVERIFY(server.requests().at(0).headers.value("dpop") != server.requests().at(1).headers.value("dpop"));
        QCOMPARE(server.requests().at(1).headers.value("accept"), QByteArrayLiteral("*/*"));
    }

    void aRefusedStreamArrivesWholeAndADestroyedOneNotAtAll()
    {
        QTemporaryDir directory;
        FileKeyStore store(directory.path());
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) {
            return LocalHttpServer::Response{503, {{"Retry-After", "7"}, {"Content-Type", "application/json"}},
                                             "{\"error\":\"busy\"}"};
        });
        ApiClient client;
        client.setBaseUrl(server.baseUrl());
        client.setDpopKey(store.create(u"member-f"_s));
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        client.setTokens(tokens);

        int parts = 0;
        QList<ApiResponse> answers;
        const auto listen = [&](const ApiStream &stream) {
            connect(&stream, &ApiStream::received, this, [&] { ++parts; });
            connect(&stream, &ApiStream::finished, this, [&](const ApiResponse &response) { answers.append(response); });
        };
        const auto stream = client.stream(u"/api/stream/track?id=song-1"_s);
        listen(*stream);
        auto dropped = client.stream(u"/api/stream/track?id=song-2"_s);
        listen(*dropped);
        dropped.reset();
        QTRY_COMPARE(answers.size(), 1);
        QTest::qWait(50);
        QCOMPARE(answers.size(), 1);
        QCOMPARE(parts, 0);
        QCOMPARE(answers.first().status, 503);
        QCOMPARE(answers.first().oauthError(), u"busy"_s);
        QCOMPARE(server.requests().size(), 1);
    }

    void aStreamDroppedInsideItsBodyClosesTheConnection()
    {
        QTcpServer server;
        QVERIFY(server.listen(QHostAddress::LocalHost));
        bool closed = false;
        connect(&server, &QTcpServer::newConnection, this, [&] {
            QTcpSocket *socket = server.nextPendingConnection();
            connect(socket, &QTcpSocket::readyRead, socket, [socket] {
                if (!socket->readAll().contains("\r\n\r\n")) return;
                socket->write("HTTP/1.1 200 OK\r\nContent-Length: 1000\r\n\r\npart");
            });
            connect(socket, &QTcpSocket::disconnected, this, [&closed] { closed = true; });
        });
        QTemporaryDir directory;
        FileKeyStore store(directory.path());
        ApiClient client;
        client.setBaseUrl(QUrl(u"http://127.0.0.1:%1"_s.arg(server.serverPort())));
        client.setDpopKey(store.create(u"member-g"_s));
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        client.setTokens(tokens);

        QByteArray received;
        int answers = 0;
        auto stream = client.stream(u"/api/stream/track?id=song-1"_s);
        connect(stream.get(), &ApiStream::received, this, [&](const QByteArray &bytes) {
            received += bytes;
            stream.reset();
        });
        connect(stream.get(), &ApiStream::finished, this, [&] { ++answers; });
        QTRY_VERIFY(closed);
        QCOMPARE(received, "part");
        QCOMPARE(answers, 0);
    }

    void aRefusalCarriesTheServersReason()
    {
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) {
            return LocalHttpServer::Response{429, {{"Retry-After", "7"}, {"Content-Type", "application/json"}},
                                             "{\"error\":{\"code\":\"busy\",\"message\":\"Too many requests.\"}}"};
        });
        ApiClient client;
        client.setBaseUrl(server.baseUrl());
        ApiRequest request;
        request.path = u"/api/a"_s;
        request.authenticated = request.dpop = false;
        QList<ApiResponse> answers;
        const auto collect = [&](const ApiResponse &response) { answers.append(response); };
        client.send(request, collect);
        QTRY_COMPARE(answers.size(), 1);
        QCOMPARE(answers.first().error, u"Too many requests."_s);
        QCOMPARE(answers.first().failure.code, "busy");
        QCOMPARE(answers.first().failure.retryAfter, std::chrono::seconds(7));

        // Without an answer the text is the system's, which callers put behind a sentence of their own.
        client.setBaseUrl(QUrl(u"http://127.0.0.1:1"_s));
        client.send(request, collect);
        QTRY_COMPARE(answers.size(), 2);
        QCOMPARE(answers.last().status, 0);
        QCOMPARE(answers.last().error, u"Connection refused"_s);
        QCOMPARE(answers.last().failure.message, "The server cannot be reached: Connection refused");
    }
};

QTEST_GUILESS_MAIN(ApiClientTest)
#include "tst_api_client.moc"
