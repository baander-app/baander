#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_error.h"
#include "desktop/desktop_server_config.h"

#include "desktop_test_helpers.h"

#include <QDateTime>
#include <QFile>
#include <QFileInfo>
#include <QJSEngine>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSettings>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUrl>
#include <QUrlQuery>

#include <algorithm>
#include <sys/stat.h>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::desktop;
using namespace desktop_test;

namespace {

bool waitOperation(QSignalSpy &spy, int start, const QString &operation, bool *ok = nullptr,
                   QString *message = nullptr)
{
    if (!waitUntil([&] {
            for (int i = start; i < spy.count(); ++i) {
                if (spy.at(i).at(0).toString() == operation) return true;
            }
            return false;
        }, 5000)) {
        return false;
    }
    for (int i = start; i < spy.count(); ++i) {
        if (spy.at(i).at(0).toString() != operation) continue;
        if (ok != nullptr) *ok = spy.at(i).at(1).toBool();
        if (message != nullptr) *message = spy.at(i).at(2).toString();
        return true;
    }
    return false;
}

/** The newest request to a path; a default Request, without a method, when there is none. */
LocalHttpServer::Request lastRequestTo(const LocalHttpServer &server, const QByteArray &path)
{
    const QList<LocalHttpServer::Request> &requests = server.requests();
    const auto found = std::find_if(requests.crbegin(), requests.crend(),
                                    [&](const LocalHttpServer::Request &request) { return request.path == path; });
    return found == requests.crend() ? LocalHttpServer::Request{} : *found;
}

mode_t fileMode(const QString &path)
{
    struct stat st {};
    if (::stat(QFile::encodeName(path).constData(), &st) != 0) return 0;
    return st.st_mode & 07777;
}

QJsonObject bodyOf(const LocalHttpServer::Request &request)
{
    return QJsonDocument::fromJson(request.body).object();
}

QString lastHeader(const QList<QPair<QByteArray, QByteArray>> &headers, const QByteArray &name)
{
    for (const auto &header : headers) {
        if (header.first.compare(name, Qt::CaseInsensitive) == 0) return QString::fromUtf8(header.second);
    }
    return {};
}

} // namespace

class DesktopAuthTest : public QObject
{
    Q_OBJECT

private slots:
    void passwordLoginUsesDpopNonceAndPersistsThenRestoresSession()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());

        const QJsonObject user = profileJson(
            u"user_00000000000000001"_s, u"Alice"_s, u"alice@baander.test"_s,
            {u"ROLE_USER"_s, u"ROLE_ADMIN"_s}, false, false, false, true);
        const QJsonObject verifiedUser = profileJson(
            u"user_00000000000000001"_s, u"Alice"_s, u"alice@baander.test"_s,
            {u"ROLE_USER"_s, u"ROLE_ADMIN"_s}, true, false, false, true);

        server.setHandler([&server, user, verifiedUser](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                if (server.requests().size() == 1) return dpopNonceChallenge("login-nonce-1");
                return jsonResponse(200, authResponse(u"access-login"_s, u"refresh-login"_s, user, 3600),
                                    {{"DPoP-Nonce", "login-nonce-2"}});
            }
            if (request.path == "/api/auth/me") {
                return jsonResponse(200, QJsonObject{{u"data"_s, verifiedUser}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QVERIFY(!controller->isAuthenticated());
        QVERIFY(controller->errorMessage().isEmpty());
        QSignalSpy operations(controller.get(), &DesktopAuthController::operationFinished);

        controller->login(u"alice@baander.test"_s, u"secret123"_s);
        bool ok = false;
        QString message;
        QVERIFY(waitOperation(operations, 0, u"login"_s, &ok, &message));
        QVERIFY2(ok, qPrintable(message));
        QVERIFY(controller->isAuthenticated());
        QCOMPARE(controller->publicId(), u"user_00000000000000001"_s);
        QCOMPARE(controller->name(), u"Alice"_s);
        QCOMPARE(controller->email(), u"alice@baander.test"_s);
        QCOMPARE(controller->roles(), QStringList({u"ROLE_USER"_s, u"ROLE_ADMIN"_s}));
        QVERIFY(!controller->isGuest());
        QVERIFY(controller->hasPassword());
        QVERIFY(!controller->emailVerified());
        QVERIFY(controller->isAdmin());
        QVERIFY(!controller->isSuperAdmin());
        QVERIFY(controller->hasRole(u"ROLE_ADMIN"_s));
        QVERIFY(!controller->hasRole(u"ROLE_SUPER_ADMIN"_s));
        QVERIFY(!controller->totpRequired());
        QVERIFY(controller->errorMessage().isEmpty());

        QCOMPARE(server.requests().size(), 2);
        const auto &first = server.requests().at(0);
        const auto &second = server.requests().at(1);
        QCOMPARE(first.method, QByteArrayLiteral("POST"));
        QCOMPARE(second.method, QByteArrayLiteral("POST"));
        QCOMPARE(QString::fromUtf8(first.path), u"/api/auth/login"_s);
        QVERIFY(!first.headers.contains("authorization"));
        QVERIFY(!second.headers.contains("authorization"));
        const QJsonObject firstClaims = proofClaims(first);
        const QJsonObject secondClaims = proofClaims(second);
        QVERIFY(!firstClaims.contains(u"nonce"_s));
        QVERIFY(!firstClaims.contains(u"ath"_s));
        QCOMPARE(secondClaims.value(u"nonce"_s).toString(), u"login-nonce-1"_s);
        QVERIFY(!secondClaims.contains(u"ath"_s));
        QCOMPARE(secondClaims.value(u"htm"_s).toString(), u"POST"_s);
        QCOMPARE(secondClaims.value(u"htu"_s).toString(), server.baseUrl().toString() + u"/api/auth/login"_s);
        QCOMPARE(proofHeader(second).value(u"alg"_s).toString(), u"EdDSA"_s);
        QCOMPARE(proofHeader(second).value(u"typ"_s).toString(), u"dpop+jwt"_s);
        const QJsonObject loginBody = bodyOf(second);
        QCOMPARE(loginBody.value(u"email"_s).toString(), u"alice@baander.test"_s);
        QCOMPARE(loginBody.value(u"password"_s).toString(), u"secret123"_s);
        QVERIFY(!loginBody.contains(u"totpCode"_s));
        QVERIFY(!loginBody.contains(u"username"_s));

        DesktopPersistedSession saved;
        QString storeError;
        QVERIFY2(controller->authStore().load(saved, &storeError), qPrintable(storeError));
        QCOMPARE(saved.tokens.accessToken, u"access-login"_s);
        QCOMPARE(saved.tokens.refreshToken, u"refresh-login"_s);
        QVERIFY(saved.tokens.expiresAt > QDateTime::currentDateTimeUtc().addSecs(3000));
        QCOMPARE(saved.profile.value(u"publicId"_s).toString(), u"user_00000000000000001"_s);
        QCOMPARE(saved.nonce, u"login-nonce-2"_s);
        QVERIFY(saved.keyBackend == KeyBackend::File);
        QCOMPARE(controller->keyStorageBackend(), u"file"_s);
        QVERIFY(controller->keyStorageSummary().contains(u"Files"_s));
        QCOMPARE(fixture.fileKeyCount(), 1);
        QCOMPARE(fileMode(controller->authStore().sessionFilePath()), mode_t(0600));
        const QString keyFile = QDir(QDir(fixture.dataDirectory).filePath(u"keys"_s))
                                    .entryList({u"*.key"_s}, QDir::Files)
                                    .value(0);
        QVERIFY(!keyFile.isEmpty());
        QCOMPARE(fileMode(QDir(QDir(fixture.dataDirectory).filePath(u"keys"_s)).filePath(keyFile)), mode_t(0600));

        // Reloading from the saved session adopts the stored tokens and refreshes /api/auth/me
        // with the saved DPoP nonce before completing initialization.
        auto restored = fixture.controller();
        QVERIFY(restored->isAuthenticated());
        QVERIFY(restored->isInitializing());
        QTRY_VERIFY_WITH_TIMEOUT(!restored->isInitializing(), 5000);
        QVERIFY(restored->isAuthenticated());
        QCOMPARE(restored->name(), u"Alice"_s);
        QVERIFY(restored->emailVerified());
        QCOMPARE(fixture.fileKeyCount(), 1);
        QCOMPARE(server.requests().size(), 3);
        const auto &me = server.requests().at(2);
        QCOMPARE(QString::fromUtf8(me.path), u"/api/auth/me"_s);
        QCOMPARE(QString::fromUtf8(me.headers.value("authorization")), u"DPoP access-login"_s);
        const QJsonObject meClaims = proofClaims(me);
        QCOMPARE(meClaims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-login"_s));
        QCOMPARE(meClaims.value(u"nonce"_s).toString(), u"login-nonce-2"_s);
    }

    void totpHoneypotAndWrongCodeKeepSignedOut()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();

        server.setHandler([user](const LocalHttpServer::Request &request) {
            if (request.path != "/api/auth/login") return apiError(404, u"404"_s, u"Not found."_s);
            const QJsonObject body = bodyOf(request);
            if (!body.value(u"username"_s).toString().isEmpty()) {
                return apiError(401, u"AUTH_INVALID_CREDENTIALS"_s, u"Invalid credentials."_s);
            }
            const QString code = body.value(u"totpCode"_s).toString();
            if (code.isEmpty()) {
                return apiError(401, u"AUTH_TOTP_REQUIRED"_s, u"Authentication code required."_s,
                                {{u"totp_required"_s, true}});
            }
            if (code != u"123456"_s) {
                return apiError(401, u"AUTH_INVALID_CREDENTIALS"_s, u"Invalid credentials."_s);
            }
            return jsonResponse(200, authResponse(u"access-totp"_s, u"refresh-totp"_s, user, 3600),
                                {{"DPoP-Nonce", "totp-nonce"}});
        });

        auto controller = fixture.controller();
        QSignalSpy operations(controller.get(), &DesktopAuthController::operationFinished);

        controller->login(u"alice@baander.test"_s, u"secret123"_s);
        bool ok = true;
        QString message;
        QVERIFY(waitOperation(operations, 0, u"login"_s, &ok, &message));
        QVERIFY(!ok);
        QVERIFY(!controller->isAuthenticated());
        QVERIFY(controller->totpRequired());
        QCOMPARE(controller->errorCode(), u"AUTH_TOTP_REQUIRED"_s);
        QVERIFY(message.contains(u"Authentication code"_s, Qt::CaseInsensitive));
        QCOMPARE(fixture.fileKeyCount(), 0);
        QVERIFY(!fixture.sessionFileExists());

        // Honeypot input is sent as `username` and leaves the user signed out.
        int start = operations.count();
        controller->login(u"alice@baander.test"_s, u"secret123"_s, u""_s, u"automated-bot"_s);
        QVERIFY(waitOperation(operations, start, u"login"_s, &ok, &message));
        QVERIFY(!ok);
        QVERIFY(controller->totpRequired());
        QVERIFY(bodyOf(server.requests().last()).value(u"username"_s).toString() == u"automated-bot"_s);
        QCOMPARE(fixture.fileKeyCount(), 0);

        // A wrong code shows the code-specific message and keeps the code field available.
        start = operations.count();
        controller->login(u"alice@baander.test"_s, u"secret123"_s, u"000000"_s);
        QVERIFY(waitOperation(operations, start, u"login"_s, &ok, &message));
        QVERIFY(!ok);
        QVERIFY(controller->totpRequired());
        QVERIFY(message.contains(u"That code was not accepted"_s));
        QCOMPARE(fixture.fileKeyCount(), 0);

        start = operations.count();
        controller->login(u"alice@baander.test"_s, u"secret123"_s, u"123456"_s);
        QVERIFY(waitOperation(operations, start, u"login"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(controller->isAuthenticated());
        QVERIFY(!controller->totpRequired());
        QCOMPARE(controller->errorMessage(), QString());
        QCOMPARE(fixture.fileKeyCount(), 1);
        QVERIFY(fixture.sessionFileExists());
        const auto &last = server.requests().last();
        const QJsonObject lastBody = bodyOf(last);
        QCOMPARE(lastBody.value(u"totpCode"_s).toString(), u"123456"_s);
        QVERIFY(!proofClaims(last).contains(u"nonce"_s));
        DesktopPersistedSession savedTotp;
        QVERIFY(controller->authStore().load(savedTotp));
        QCOMPARE(savedTotp.nonce, u"totp-nonce"_s);

        // Super-admin helper.
        auto adminFixture = Fixture{};
        LocalHttpServer adminServer;
        adminFixture.setServerUrl(adminServer.baseUrl().toString());
        adminServer.setHandler([=](const LocalHttpServer::Request &) {
            return jsonResponse(200, authResponse(u"a"_s, u"r"_s,
                                                  profileJson(u"user_admin"_s, u"Root"_s, u"root@baander.test"_s,
                                                              {u"ROLE_USER"_s, u"ROLE_SUPER_ADMIN"_s})));
        });
        auto admin = adminFixture.controller();
        QSignalSpy adminOps(admin.get(), &DesktopAuthController::operationFinished);
        admin->login(u"root@baander.test"_s, u"secret123"_s);
        QVERIFY(waitOperation(adminOps, 0, u"login"_s, &ok));
        QVERIFY(ok);
        QVERIFY(admin->isAdmin());
        QVERIFY(admin->isSuperAdmin());
    }

    void expiredSessionRefreshesThroughAuthRefreshAndPersistsRotation()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        auto mode = std::make_shared<int>(0);
        auto refreshCalls = std::make_shared<int>(0);
        const QJsonObject user = profileJson();

        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-original"_s, u"refresh-original"_s, user),
                                    {{"DPoP-Nonce", "initial-nonce"}});
            }
            if (request.path == "/api/auth/refresh") {
                const int call = ++(*refreshCalls);
                if (call == 1) return dpopNonceChallenge("refresh-nonce-1");
                return jsonResponse(200, QJsonObject{{u"data"_s, tokenObject(u"access-new"_s, u"refresh-new"_s)}},
                                    {{"DPoP-Nonce", "refresh-nonce-2"}});
            }
            if (request.path == "/api/auth/me") {
                return jsonResponse(200, QJsonObject{{u"data"_s, user}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        {
            auto controller = fixture.controller();
            QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
            controller->login(u"alice@baander.test"_s, u"secret123"_s);
            QVERIFY(waitOperation(ops, 0, u"login"_s));
            QVERIFY(controller->isAuthenticated());
            DesktopPersistedSession saved;
            QVERIFY(controller->authStore().load(saved));
            saved.tokens.accessToken = u"access-old"_s;
            saved.tokens.refreshToken = u"refresh-old"_s;
            saved.tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(-120);
            saved.nonce = u"old-nonce"_s;
            QString saveError;
            QVERIFY2(controller->authStore().save(saved, &saveError), qPrintable(saveError));
        }

        *mode = 1;
        auto restored = fixture.controller();
        QVERIFY(restored->isAuthenticated());
        QVERIFY(restored->isInitializing());
        QTRY_VERIFY_WITH_TIMEOUT(!restored->isInitializing(), 5000);
        QVERIFY(restored->isAuthenticated());
        QCOMPARE(restored->name(), u"Alice"_s);

        QList<LocalHttpServer::Request> refreshRequests;
        QList<LocalHttpServer::Request> meRequests;
        for (const auto &request : server.requests()) {
            if (request.path == "/api/auth/refresh") refreshRequests.append(request);
            if (request.path == "/api/auth/me") meRequests.append(request);
        }
        QCOMPARE(refreshRequests.size(), 2);
        QCOMPARE(*refreshCalls, 2);
        QCOMPARE(meRequests.size(), 1);
        QCOMPARE(server.requests().last().path, QByteArrayLiteral("/api/auth/me"));

        for (int i = 0; i < 2; ++i) {
            const auto &refresh = refreshRequests.at(i);
            QCOMPARE(refresh.method, QByteArrayLiteral("POST"));
            QVERIFY(!refresh.headers.contains("authorization"));
            const QJsonObject body = bodyOf(refresh);
            QCOMPARE(body.value(u"refreshToken"_s).toString(), u"refresh-old"_s);
            QVERIFY(!body.contains(u"grant_type"_s));
            QVERIFY(!body.contains(u"client_id"_s));
            const QJsonObject claims = proofClaims(refresh);
            QVERIFY(!claims.contains(u"ath"_s));
            QCOMPARE(claims.value(u"htm"_s).toString(), u"POST"_s);
            QCOMPARE(claims.value(u"htu"_s).toString(), server.baseUrl().toString() + u"/api/auth/refresh"_s);
        }
        QCOMPARE(proofClaims(refreshRequests.at(0)).value(u"nonce"_s).toString(), u"old-nonce"_s);
        QCOMPARE(proofClaims(refreshRequests.at(1)).value(u"nonce"_s).toString(), u"refresh-nonce-1"_s);

        const auto &me = meRequests.first();
        QCOMPARE(QString::fromUtf8(me.headers.value("authorization")), u"DPoP access-new"_s);
        const QJsonObject meClaims = proofClaims(me);
        QCOMPARE(meClaims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-new"_s));
        QCOMPARE(meClaims.value(u"nonce"_s).toString(), u"refresh-nonce-2"_s);

        DesktopPersistedSession saved;
        QVERIFY(restored->authStore().load(saved));
        QCOMPARE(saved.tokens.accessToken, u"access-new"_s);
        QCOMPARE(saved.tokens.refreshToken, u"refresh-new"_s);
        QCOMPARE(saved.nonce, u"refresh-nonce-2"_s);
        QVERIFY(saved.tokens.expiresAt > QDateTime::currentDateTimeUtc().addSecs(3000));
        QCOMPARE(fixture.fileKeyCount(), 1);
    }

    void resource401RefreshesOnceAndPersistsNewTokens()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();
        auto refreshCalls = std::make_shared<int>(0);
        auto resourceCalls = std::make_shared<int>(0);

        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-stale"_s, u"refresh-old"_s, user),
                                    {{"DPoP-Nonce", "stale-nonce"}});
            }
            if (request.path == "/api/auth/refresh") {
                ++(*refreshCalls);
                return jsonResponse(200, QJsonObject{{u"data"_s, tokenObject(u"access-fresh"_s, u"refresh-fresh"_s)}},
                                    {{"DPoP-Nonce", "resource-nonce"}});
            }
            if (request.path == "/api/auth/me") {
                return jsonResponse(200, QJsonObject{{u"data"_s, user}});
            }
            if (request.path == "/api/resource") {
                ++(*resourceCalls);
                if (QString::fromUtf8(request.headers.value("authorization")) == u"DPoP access-stale"_s) {
                    return apiError(401, u"401"_s, u"The access token expired."_s);
                }
                return jsonResponse(200, QJsonObject{{u"ok"_s, true}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        {
            auto controller = fixture.controller();
            QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
            controller->login(u"alice@baander.test"_s, u"secret123"_s);
            QVERIFY(waitOperation(ops, 0, u"login"_s));
        }
        auto restored = fixture.controller();
        QTRY_VERIFY_WITH_TIMEOUT(!restored->isInitializing(), 5000);
        QVERIFY(restored->isAuthenticated());

        bool done = false;
        ApiResponse result;
        restored->apiClient()->get(u"/api/resource"_s, [&](const ApiResponse &response) {
            result = response;
            done = true;
        });
        QTRY_VERIFY_WITH_TIMEOUT(done, 5000);
        QVERIFY(result.ok);
        QCOMPARE(result.status, 200);
        QCOMPARE(*refreshCalls, 1);
        QCOMPARE(*resourceCalls, 2);

        LocalHttpServer::Request refresh;
        bool foundRefresh = false;
        for (const auto &request : server.requests()) {
            if (request.path == "/api/auth/refresh") {
                refresh = request;
                foundRefresh = true;
            }
        }
        QVERIFY(foundRefresh);
        QCOMPARE(QString::fromUtf8(refresh.path), u"/api/auth/refresh"_s);
        QCOMPARE(bodyOf(refresh).value(u"refreshToken"_s).toString(), u"refresh-old"_s);
        QVERIFY(!refresh.headers.contains("authorization"));
        QCOMPARE(proofClaims(refresh).value(u"nonce"_s).toString(), u"stale-nonce"_s);
        QVERIFY(!proofClaims(refresh).contains(u"ath"_s));

        const auto &retried = server.requests().last();
        QCOMPARE(QString::fromUtf8(retried.path), u"/api/resource"_s);
        QCOMPARE(QString::fromUtf8(retried.headers.value("authorization")), u"DPoP access-fresh"_s);
        const QJsonObject retriedClaims = proofClaims(retried);
        QCOMPARE(retriedClaims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-fresh"_s));
        QCOMPARE(retriedClaims.value(u"nonce"_s).toString(), u"resource-nonce"_s);

        DesktopPersistedSession saved;
        QVERIFY(restored->authStore().load(saved));
        QCOMPARE(saved.tokens.accessToken, u"access-fresh"_s);
        QCOMPARE(saved.tokens.refreshToken, u"refresh-fresh"_s);
        QCOMPARE(saved.nonce, u"resource-nonce"_s);
    }

    void rejectedRefreshClearsSavedSessionAndKey()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        auto reject = std::make_shared<bool>(false);
        const QJsonObject user = profileJson();

        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-original"_s, u"refresh-original"_s, user),
                                    {{"DPoP-Nonce", "initial-nonce"}});
            }
            if (request.path == "/api/auth/refresh" && *reject) {
                return apiError(401, u"401"_s, u"The refresh token was rejected."_s);
            }
            if (request.path == "/api/auth/me") return jsonResponse(200, QJsonObject{{u"data"_s, user}});
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        {
            auto controller = fixture.controller();
            QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
            controller->login(u"alice@baander.test"_s, u"secret123"_s);
            QVERIFY(waitOperation(ops, 0, u"login"_s));
            DesktopPersistedSession saved;
            QVERIFY(controller->authStore().load(saved));
            saved.tokens.accessToken = u"access-old"_s;
            saved.tokens.refreshToken = u"refresh-rejected"_s;
            saved.tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(-120);
            saved.nonce = u"old-nonce"_s;
            QVERIFY(controller->authStore().save(saved));
        }
        *reject = true;
        auto restored = fixture.controller();
        QVERIFY(restored->isAuthenticated());
        QVERIFY(restored->isInitializing());
        QTRY_VERIFY_WITH_TIMEOUT(!restored->isInitializing(), 5000);
        QVERIFY(!restored->isAuthenticated());
        QVERIFY(!fixture.sessionFileExists());
        QCOMPARE(fixture.fileKeyCount(), 0);
        QVERIFY(restored->notice().contains(u"expired"_s, Qt::CaseInsensitive)
                || restored->errorMessage().contains(u"expired"_s, Qt::CaseInsensitive));
        QVERIFY(restored->profile().isEmpty());
    }

    void aSessionOfAnotherServerWaitsForItsAddress()
    {
        Fixture fixture;
        LocalHttpServer first;
        LocalHttpServer second;
        const QJsonObject user = profileJson();
        for (LocalHttpServer *server : {&first, &second}) {
            const QString name = server == &first ? u"first"_s : u"second"_s;
            server->setHandler([user, name](const LocalHttpServer::Request &request) {
                if (request.path == "/api/auth/login") {
                    return jsonResponse(200, authResponse(u"access-"_s + name, u"refresh-"_s + name, user));
                }
                if (request.path == "/api/auth/me") return jsonResponse(200, QJsonObject{{u"data"_s, user}});
                if (request.path == "/api/auth/logout") return jsonResponse(200, QJsonObject{});
                return apiError(404, u"404"_s, u"Not found."_s);
            });
        }
        fixture.setServerUrl(first.baseUrl().toString());
        {
            auto controller = fixture.controller();
            QVERIFY(login(*controller));
        }

        fixture.setServerUrl(second.baseUrl().toString());
        auto controller = fixture.controller();
        QVERIFY(!controller->isAuthenticated());
        QCOMPARE(controller->errorMessage(), QString());
        QVERIFY(controller->setServerUrl(first.baseUrl().toString()));
        QVERIFY(controller->isAuthenticated());
        QTRY_VERIFY(!controller->isInitializing());
        QCOMPARE(lastRequestTo(first, "/api/auth/me").headers.value("authorization"), QByteArray("DPoP access-first"));

        // Leaving a server that way does not end the session there, a sign-in at another one does.
        QVERIFY(controller->setServerUrl(second.baseUrl().toString()));
        QVERIFY(!controller->isAuthenticated());
        controller->logout();
        QVERIFY(fixture.sessionFileExists());
        QCOMPARE(fixture.fileKeyCount(), 1);
        QVERIFY(second.requests().isEmpty());
        QVERIFY(login(*controller));
        QTRY_COMPARE(fixture.fileKeyCount(), 1);
        QCOMPARE(lastRequestTo(first, "/api/auth/logout").headers.value("authorization"), QByteArray("DPoP access-first"));
        DesktopPersistedSession saved;
        QVERIFY(controller->authStore().load(saved));
        QCOMPARE(saved.server, second.baseUrl().toString());
    }

    void aSessionThatCannotBeReadStaysStored()
    {
        Fixture fixture;
        LocalHttpServer server;
        server.setHandler([](const LocalHttpServer::Request &) {
            return jsonResponse(200, authResponse(u"access"_s, u"refresh"_s, profileJson()));
        });
        fixture.setServerUrl(server.baseUrl().toString());
        QString path;
        {
            auto controller = fixture.controller();
            QVERIFY(login(*controller));
            path = controller->authStore().sessionFilePath();
        }
        QFile file(path);
        const auto permissions = file.permissions();
        QVERIFY(file.setPermissions(permissions | QFileDevice::ReadGroup));
        {
            auto controller = fixture.controller();
            QVERIFY(!controller->isAuthenticated());
            QVERIFY(controller->errorMessage().contains(u"0600"_s));
        }
        QVERIFY(file.setPermissions(permissions));
        QVERIFY(fixture.controller()->isAuthenticated());
    }

    void logoutEndsTheLocalSessionBeforeTheServerAnswers()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();
        server.setHandler([user](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-login"_s, u"refresh-login"_s, user));
            }
            if (request.path == "/api/auth/logout") {
                if (proofClaims(request).value(u"nonce"_s).toString() != u"logout-nonce"_s) {
                    return dpopNonceChallenge("logout-nonce");
                }
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"Token revoked."_s}}}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QVERIFY(login(*controller));
        QCOMPARE(fixture.fileKeyCount(), 1);

        // A profile read under way must not hold the logout back.
        controller->refreshProfile();
        QVERIFY(controller->isLoading());
        // Whoever still reports something for this session can do so before it is revoked.
        QString tokenWhileSigningOut;
        connect(controller.get(), &DesktopAuthController::signingOut, controller.get(), [&] {
            tokenWhileSigningOut = controller->apiClient()->tokens().accessToken;
        }, Qt::SingleShotConnection);
        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
        controller->logout();
        QCOMPARE(ops.count(), 1);
        QCOMPARE(ops.first().at(0).toString(), u"logout"_s);
        QVERIFY(ops.first().at(1).toBool());
        QVERIFY(!controller->isAuthenticated());
        QVERIFY(!controller->isLoading());
        QVERIFY(!fixture.sessionFileExists());
        QCOMPARE(controller->errorMessage(), QString());
        QCOMPARE(controller->notice(), QString());
        QCOMPARE(tokenWhileSigningOut, u"access-login"_s);

        // The key signs the server's logout and goes afterwards.
        QCOMPARE(fixture.fileKeyCount(), 1);
        QTRY_COMPARE(fixture.fileKeyCount(), 0);
        const auto &logoutRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(logoutRequest.path), u"/api/auth/logout"_s);
        QCOMPARE(QString::fromUtf8(logoutRequest.headers.value("authorization")), u"DPoP access-login"_s);
        QCOMPARE(proofClaims(logoutRequest).value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-login"_s));

        QVERIFY(login(*controller));
        QCOMPARE(fixture.fileKeyCount(), 1);
    }

    void anAccountAwaitsVerificationUntilARereadShowsItVerified()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        bool verified = false;
        server.setHandler([&verified](const LocalHttpServer::Request &request) {
            const QJsonObject user = profileJson(u"user_00000000000000001"_s, u"Alice"_s, u"alice@baander.app"_s,
                                                 {u"ROLE_USER"_s}, verified);
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-login"_s, u"refresh-login"_s, user));
            }
            if (request.path == "/api/auth/me") return jsonResponse(200, QJsonObject{{u"data"_s, user}});
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QVERIFY(!controller->awaitsVerification());
        QVERIFY(login(*controller));
        QVERIFY(controller->awaitsVerification());

        QSignalSpy profiles(controller.get(), &DesktopAuthController::profileChanged);
        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
        controller->refreshProfileSilently();
        QVERIFY(!controller->isLoading());
        QTRY_COMPARE(profiles.size(), 1);
        QVERIFY(controller->awaitsVerification());

        verified = true;
        controller->refreshProfileSilently();
        QTRY_VERIFY(!controller->awaitsVerification());
        QVERIFY(ops.isEmpty());

        controller->logout();
        QVERIFY(!controller->awaitsVerification());
    }

    void aSilentProfileReadTellsItsCallerHowItEndedAndNobodyElse()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        bool available = true;
        server.setHandler([&available](const LocalHttpServer::Request &request) {
            const QJsonObject user = profileJson(u"user_00000000000000001"_s, available ? u"Alice"_s : u"Bob"_s,
                                                 u"alice@baander.app"_s, {u"ROLE_USER"_s});
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-login"_s, u"refresh-login"_s, user));
            }
            if (!available) return apiError(503, u"503"_s, u"Not now."_s);
            return jsonResponse(200, QJsonObject{{u"data"_s, user}});
        });

        QJSEngine engine;
        engine.evaluate(u"var answers = []"_s);
        const QJSValue done = engine.evaluate(u"(ok => answers.push(ok))"_s);
        const auto answers = [&engine] { return engine.evaluate(u"answers.join()"_s).toString(); };

        auto controller = fixture.controller();
        controller->refreshProfileSilently(done);
        QCOMPARE(answers(), u"false"_s);

        QVERIFY(login(*controller));
        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
        controller->refreshProfileSilently(done);
        QTRY_COMPARE(answers(), u"false,true"_s);

        available = false;
        controller->refreshProfileSilently(done);
        QTRY_COMPARE(answers(), u"false,true,false"_s);
        QCOMPARE(controller->errorMessage(), QString());
        QCOMPARE(controller->name(), u"Alice"_s);
        QVERIFY(ops.isEmpty());
    }

    void registerResetVerifyAndResendFlowsMatchEndpoints()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        QList<QByteArray> registerBodies;
        QList<QByteArray> resetBodies;
        bool emailVerified = false;

        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/registration") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"open"_s, false}}}});
            }
            if (request.path == "/api/auth/register") {
                registerBodies.append(request.body);
                if (bodyOf(request).value(u"email"_s).toString() == u"closed@baander.test"_s) {
                    return apiError(403, u"403"_s, u"Self-registration is closed."_s,
                                    {{u"reason"_s, u"registration_closed"_s}});
                }
                return jsonResponse(202, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"Registration received. Check your email for the next step."_s}}}});
            }
            if (request.path == "/api/auth/password/reset-request") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"If the email exists, a password reset link has been sent."_s}}}});
            }
            if (request.path == "/api/auth/password/reset") {
                resetBodies.append(request.body);
                if (bodyOf(request).value(u"token"_s).toString() == u"bad-token"_s) {
                    return apiError(400, u"400"_s, u"Invalid or expired token."_s);
                }
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"Your password has been reset."_s}}}});
            }
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-verify"_s, u"refresh-verify"_s, profileJson(), 3600),
                                    {{"DPoP-Nonce", "verify-nonce"}});
            }
            if (request.path == "/api/auth/email/verify") {
                const QString token = bodyOf(request).value(u"token"_s).toString();
                if (token == u"bad-token"_s) return apiError(400, u"400"_s, u"Invalid token."_s);
                if (token == u"other-token"_s) {
                    return apiError(403, u"403"_s, u"The link was sent for another account."_s,
                                    {{u"reason"_s, u"verification_link_other_account"_s}});
                }
                emailVerified = true;
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"message"_s, u"Email verified."_s}, {u"emailChanged"_s, true}}}});
            }
            if (request.path == "/api/auth/me/email/verification") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"If your email address still needs verification, a new link has been sent."_s}}}});
            }
            if (request.path == "/api/auth/me") {
                const QString email = emailVerified ? u"new@baander.test"_s : u"alice@baander.test"_s;
                return jsonResponse(200, QJsonObject{{u"data"_s,
                    profileJson(u"user_00000000000000001"_s, u"Alice"_s, email,
                                {u"ROLE_USER"_s}, true, false, false, true)}});
            }
            if (request.path == "/api/auth/logout") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"Token revoked."_s}}}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);

        controller->checkRegistrationOpen();
        QTRY_VERIFY_WITH_TIMEOUT(controller->isRegistrationChecked(), 5000);
        QVERIFY(!controller->isRegistrationOpen());
        const auto &registrationRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(registrationRequest.method), u"GET"_s);
        QCOMPARE(QString::fromUtf8(registrationRequest.path), u"/api/auth/registration"_s);
        QVERIFY(!registrationRequest.headers.contains("dpop"));
        QVERIFY(!registrationRequest.headers.contains("authorization"));

        controller->registerUser(u"Closed"_s, u"closed@baander.test"_s, u"password123"_s);
        bool ok = true;
        QString message;
        QVERIFY(waitOperation(ops, 0, u"register"_s, &ok, &message));
        QVERIFY(!ok);
        QCOMPARE(controller->errorReason(), u"registration_closed"_s);
        QVERIFY(message.contains(u"closed"_s, Qt::CaseInsensitive));
        QVERIFY(!controller->isRegistrationOpen());
        QCOMPARE(bodyOf(server.requests().last()).value(u"name"_s).toString(), u"Closed"_s);
        QVERIFY(!server.requests().last().headers.contains("dpop"));

        int start = ops.count();
        controller->registerUser(u"Alice"_s, u"alice@baander.test"_s, u"password123"_s);
        QVERIFY(waitOperation(ops, start, u"register"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(message.contains(u"Registration received"_s));
        QVERIFY(controller->notice().contains(u"Registration received"_s));
        const QJsonObject registerBody = bodyOf(server.requests().last());
        QCOMPARE(registerBody.value(u"name"_s).toString(), u"Alice"_s);
        QCOMPARE(registerBody.value(u"email"_s).toString(), u"alice@baander.test"_s);
        QCOMPARE(registerBody.value(u"password"_s).toString(), u"password123"_s);
        QVERIFY(!server.requests().last().headers.contains("authorization"));
        QVERIFY(!server.requests().last().headers.contains("dpop"));

        start = ops.count();
        controller->requestPasswordReset(u"alice@baander.test"_s);
        QVERIFY(waitOperation(ops, start, u"requestPasswordReset"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(controller->notice().contains(u"password reset link"_s));
        const auto &resetRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(resetRequest.path), u"/api/auth/password/reset-request"_s);
        QCOMPARE(bodyOf(resetRequest).value(u"email"_s).toString(), u"alice@baander.test"_s);
        QVERIFY(!resetRequest.headers.contains("dpop"));

        start = ops.count();
        controller->resetPassword(u"bad-token"_s, u"newpassword123"_s);
        QVERIFY(waitOperation(ops, start, u"resetPassword"_s, &ok, &message));
        QVERIFY(!ok);
        QVERIFY(message.contains(u"invalid or has expired"_s, Qt::CaseInsensitive));
        QCOMPARE(bodyOf(server.requests().last()).value(u"token"_s).toString(), u"bad-token"_s);
        QCOMPARE(bodyOf(server.requests().last()).value(u"password"_s).toString(), u"newpassword123"_s);

        start = ops.count();
        controller->resetPassword(u"good-token"_s, u"newpassword123"_s);
        QVERIFY(waitOperation(ops, start, u"resetPassword"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(controller->notice().contains(u"has been reset"_s));

        // Email verification needs a signed-in session first.
        start = ops.count();
        controller->verifyEmail(u"good-token"_s);
        QVERIFY(waitOperation(ops, start, u"verifyEmail"_s, &ok, &message));
        QVERIFY(!ok);
        QCOMPARE(controller->errorCode(), u"signInRequired"_s);
        QVERIFY(message.contains(u"Sign in"_s));

        start = ops.count();
        controller->login(u"alice@baander.test"_s, u"secret123"_s);
        QVERIFY(waitOperation(ops, start, u"login"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(controller->isAuthenticated());
        const int loginCount = server.requests().size();

        start = ops.count();
        controller->verifyEmail(u"bad-token"_s);
        QVERIFY(waitOperation(ops, start, u"verifyEmail"_s, &ok, &message));
        QVERIFY(!ok);
        QVERIFY(message.contains(u"invalid or has expired"_s, Qt::CaseInsensitive));

        start = ops.count();
        controller->verifyEmail(u"other-token"_s);
        QVERIFY(waitOperation(ops, start, u"verifyEmail"_s, &ok, &message));
        QVERIFY(!ok);
        QCOMPARE(controller->errorReason(), u"verification_link_other_account"_s);
        QVERIFY(message.contains(u"another account"_s, Qt::CaseInsensitive));

        start = ops.count();
        controller->verifyEmail(u"verify-ok"_s);
        QVERIFY(waitOperation(ops, start, u"verifyEmail"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(controller->emailChanged());
        QVERIFY(message.contains(u"other sessions were signed out"_s));
        // The profile refresh starts as the operation finishes, so it can already be the last request.
        const auto verifyRequest = lastRequestTo(server, "/api/auth/email/verify");
        QCOMPARE(QString::fromUtf8(verifyRequest.headers.value("authorization")), u"DPoP access-verify"_s);
        QCOMPARE(proofClaims(verifyRequest).value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-verify"_s));
        QCOMPARE(bodyOf(verifyRequest).value(u"token"_s).toString(), u"verify-ok"_s);

        start = ops.count();
        controller->resendVerificationEmail();
        QVERIFY(waitOperation(ops, start, u"resendVerificationEmail"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(message.contains(u"new link"_s));
        const auto resendRequest = lastRequestTo(server, "/api/auth/me/email/verification");
        QCOMPARE(QString::fromUtf8(resendRequest.headers.value("authorization")), u"DPoP access-verify"_s);
        QCOMPARE(resendRequest.body.size(), 0);
        // The profile refresh after verification reads the updated address.
        QTRY_VERIFY_WITH_TIMEOUT(controller->email() == u"new@baander.test"_s, 5000);
        QVERIFY(controller->emailVerified());
        QVERIFY(server.requests().size() >= loginCount + 3);

        // A successful password reset signs out the current session too.
        start = ops.count();
        controller->resetPassword(u"good-token"_s, u"newpassword123"_s);
        QVERIFY(waitOperation(ops, start, u"resetPassword"_s, &ok, &message));
        QVERIFY(ok);
        QVERIFY(!controller->isAuthenticated());
        QVERIFY(!fixture.sessionFileExists());
        QCOMPARE(fixture.fileKeyCount(), 0);
    }

    void guestSetupInspectPasswordChallengesAndRefusals()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        auto passwordCalls = std::make_shared<int>(0);
        const QJsonObject guestUser = profileJson(
            u"guest_0000000000000001"_s, u"Guest Person"_s, u"guest@baander.test"_s,
            {u"ROLE_USER"_s}, false, true, false, true);

        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/guest-setup/inspect") {
                const QString token = bodyOf(request).value(u"token"_s).toString();
                if (token == u"valid-token"_s) {
                    return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                        {u"name"_s, u"Guest Person"_s}, {u"expiresAt"_s, u"2026-12-31T00:00:00+00:00"_s}}}});
                }
                const QString reason = token == u"used-token"_s ? u"used"_s
                                       : token == u"expired-token"_s ? u"expired"_s : u"invalid"_s;
                return apiError(410, u"410"_s, u"The setup link is no longer valid."_s,
                                {{u"reason"_s, reason}});
            }
            if (request.path == "/api/auth/guest-setup/password") {
                const QString token = bodyOf(request).value(u"token"_s).toString();
                if (token == u"refused-token"_s) {
                    return apiError(410, u"410"_s, u"This setup link has already been used."_s,
                                    {{u"reason"_s, u"used"_s}});
                }
                const int call = ++(*passwordCalls);
                if (call == 1) return dpopNonceChallenge("guest-nonce-1");
                return jsonResponse(200, authResponse(u"access-guest"_s, u"refresh-guest"_s, guestUser, 3600),
                                    {{"DPoP-Nonce", "guest-nonce-2"}});
            }
            if (request.path == "/api/auth/logout") {
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"Token revoked."_s}}}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);

        controller->guestSetupInspect(u"valid-token"_s);
        bool ok = true;
        QString message;
        QVERIFY(waitOperation(ops, 0, u"guestSetupInspect"_s, &ok, &message));
        QVERIFY(ok);
        QCOMPARE(controller->guestSetupStatus(), u"ready"_s);
        QCOMPARE(controller->guestSetupName(), u"Guest Person"_s);
        QCOMPARE(controller->guestSetupExpiresAt(), u"2026-12-31T00:00:00+00:00"_s);
        const auto &inspectRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(inspectRequest.path), u"/api/auth/guest-setup/inspect"_s);
        QCOMPARE(bodyOf(inspectRequest).value(u"token"_s).toString(), u"valid-token"_s);
        QVERIFY(!inspectRequest.headers.contains("dpop"));
        QVERIFY(!inspectRequest.headers.contains("authorization"));

        for (const auto &[token, reason] : QList<QPair<QString, QString>>{
                 {u"used-token"_s, u"used"_s}, {u"expired-token"_s, u"expired"_s}, {u"unknown"_s, u"invalid"_s}}) {
            int start = ops.count();
            controller->guestSetupInspect(token);
            QVERIFY(waitOperation(ops, start, u"guestSetupInspect"_s, &ok, &message));
            QVERIFY(!ok);
            QCOMPARE(controller->guestSetupStatus(), u"refused"_s);
            QCOMPARE(controller->guestSetupRefusal(), reason);
        }

        int readyInspectStart = ops.count();
        controller->guestSetupInspect(u"valid-token"_s);
        QVERIFY(waitOperation(ops, readyInspectStart, u"guestSetupInspect"_s));
        QCOMPARE(controller->guestSetupStatus(), u"ready"_s);

        int start = ops.count();
        controller->guestSetupPassword(u"valid-token"_s, u"guest@baander.test"_s, u"guestpass123"_s);
        QVERIFY(waitOperation(ops, start, u"guestSetupPassword"_s, &ok, &message));
        QVERIFY2(ok, qPrintable(message));
        QVERIFY(controller->isAuthenticated());
        QVERIFY(controller->isGuest());
        QCOMPARE(controller->name(), u"Guest Person"_s);
        QCOMPARE(controller->email(), u"guest@baander.test"_s);
        QCOMPARE(controller->roles(), QStringList({u"ROLE_USER"_s}));
        QCOMPARE(*passwordCalls, 2);
        QCOMPARE(fixture.fileKeyCount(), 1);
        QVERIFY(fixture.sessionFileExists());
        const auto &guestRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(guestRequest.path), u"/api/auth/guest-setup/password"_s);
        const QJsonObject guestBody = bodyOf(guestRequest);
        QCOMPARE(guestBody.value(u"token"_s).toString(), u"valid-token"_s);
        QCOMPARE(guestBody.value(u"email"_s).toString(), u"guest@baander.test"_s);
        QCOMPARE(guestBody.value(u"password"_s).toString(), u"guestpass123"_s);
        QVERIFY(!guestRequest.headers.contains("authorization"));
        const QJsonObject guestClaims = proofClaims(guestRequest);
        QVERIFY(!guestClaims.contains(u"ath"_s));
        QCOMPARE(guestClaims.value(u"nonce"_s).toString(), u"guest-nonce-1"_s);
        QCOMPARE(guestClaims.value(u"htu"_s).toString(),
                 server.baseUrl().toString() + u"/api/auth/guest-setup/password"_s);

        // The setup cannot replace a signed-in session.
        start = ops.count();
        controller->guestSetupPassword(u"valid-token"_s, u"guest@baander.test"_s, u"guestpass123"_s);
        QVERIFY(waitOperation(ops, start, u"guestSetupPassword"_s, &ok, &message));
        QVERIFY(!ok);
        QCOMPARE(controller->errorCode(), u"signedIn"_s);
        QVERIFY(controller->isAuthenticated());

        start = ops.count();
        controller->logout();
        QVERIFY(waitOperation(ops, start, u"logout"_s));
        QVERIFY(!controller->isAuthenticated());
        QTRY_COMPARE(fixture.fileKeyCount(), 0);

        start = ops.count();
        controller->guestSetupPassword(u"refused-token"_s, u"guest@baander.test"_s, u"guestpass123"_s);
        QVERIFY(waitOperation(ops, start, u"guestSetupPassword"_s, &ok, &message));
        QVERIFY(!ok);
        QCOMPARE(controller->guestSetupStatus(), u"refused"_s);
        QCOMPARE(controller->guestSetupRefusal(), u"used"_s);
        QVERIFY(!controller->isAuthenticated());
        QCOMPARE(fixture.fileKeyCount(), 0);
    }

    void deviceAndOAuthConsentEndpoints()
    {
        Fixture fixture;
        QVERIFY(fixture.directory.isValid());
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject user = profileJson();
        auto approveDecision = std::make_shared<QString>();

        server.setHandler([=](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-oauth"_s, u"refresh-oauth"_s, user),
                                    {{"DPoP-Nonce", "oauth-nonce"}});
            }
            if (request.path == "/api/oauth/device/verify") {
                const QUrl url(QStringLiteral("http://local") + QString::fromUtf8(request.target));
                const QString code = QUrlQuery(url).queryItemValue(u"user_code"_s);
                if (code != u"BCDFGHJK"_s) {
                    return apiError(400, u"400"_s, u"Unknown user code."_s,
                                    {{u"reason"_s, u"invalid_user_code"_s}});
                }
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"userCode"_s, u"BCDF-GHJK"_s},
                    {u"clientId"_s, u"tv-client"_s},
                    {u"clientName"_s, u"Living room TV"_s},
                    {u"scopes"_s, QJsonArray{u"profile"_s, u"library"_s}},
                    {u"expiresAt"_s, u"2026-12-19T12:00:00+00:00"_s}}}});
            }
            if (request.path == "/api/oauth/device/approve") {
                *approveDecision = bodyOf(request).value(u"decision"_s).toString();
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                    {u"decision"_s, *approveDecision == u"deny"_s ? u"denied"_s : u"approved"_s},
                    {u"message"_s, *approveDecision == u"deny"_s ? u"Device denied."_s : u"Device approved successfully."_s}}}});
            }
            if (request.path == "/api/oauth/authorize" && request.method == "GET") {
                const QUrl url(QStringLiteral("http://local") + QString::fromUtf8(request.target));
                const QUrlQuery query(url);
                if (query.queryItemValue(u"client_id"_s, QUrl::FullyDecoded) != u"client-1"_s
                    || query.queryItemValue(u"request_uri"_s, QUrl::FullyDecoded)
                           != u"urn:ietf:params:oauth:request_uri:abc123"_s) {
                    return jsonResponse(400, QJsonObject{{u"error"_s, u"invalid_request_uri"_s},
                                                         {u"error_description"_s, u"Unknown pushed request."_s}});
                }
                return jsonResponse(200, QJsonObject{
                    {u"client_id"_s, u"client-1"_s},
                    {u"client_name"_s, u"Baander Player"_s},
                    {u"client_type"_s, u"public"_s},
                    {u"scopes"_s, QJsonArray{u"profile"_s, u"library"_s}},
                    {u"redirect_uri"_s, u"http://127.0.0.1:9999/callback"_s},
                });
            }
            if (request.path == "/api/oauth/authorize" && request.method == "POST") {
                const QJsonObject body = bodyOf(request);
                if (body.value(u"decision"_s).toString() == u"approve"_s) {
                    return jsonResponse(200, QJsonObject{
                        {u"redirect_uri"_s, u"http://127.0.0.1:9999/callback?code=code-1&state=xyz"_s}});
                }
                return jsonResponse(200, QJsonObject{
                    {u"redirect_uri"_s, u"http://127.0.0.1:9999/callback?error=access_denied&state=xyz"_s}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });

        auto controller = fixture.controller();
        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
        controller->login(u"alice@baander.test"_s, u"secret123"_s);
        QVERIFY(waitOperation(ops, 0, u"login"_s));
        QVERIFY(controller->isAuthenticated());

        // Device flow: enter a code, look up the client and approve it.
        controller->verifyDeviceCode(u"short"_s);
        QVERIFY(controller->deviceError().contains(u"8-character"_s));

        int start = ops.count();
        controller->verifyDeviceCode(u"BCDF-GHJK"_s);
        bool ok = false;
        QString message;
        QVERIFY(waitOperation(ops, start, u"verifyDeviceCode"_s, &ok, &message));
        QVERIFY2(ok, qPrintable(message));
        QCOMPARE(controller->deviceState(), u"confirm"_s);
        QCOMPARE(controller->deviceRequest().value(u"clientName"_s).toString(), u"Living room TV"_s);
        QCOMPARE(controller->deviceRequest().value(u"scopes"_s).toList().size(), 2);
        const auto &verifyRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(verifyRequest.headers.value("authorization")), u"DPoP access-oauth"_s);
        QCOMPARE(proofClaims(verifyRequest).value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-oauth"_s));
        QCOMPARE(proofClaims(verifyRequest).value(u"htu"_s).toString(),
                 server.baseUrl().toString() + u"/api/oauth/device/verify"_s);

        start = ops.count();
        controller->decideDeviceAuthorization(u"BCDF-GHJK"_s, u"approve"_s);
        QVERIFY(waitOperation(ops, start, u"decideDeviceAuthorization"_s, &ok, &message));
        QVERIFY(ok);
        QCOMPARE(controller->deviceState(), u"approved"_s);
        QCOMPARE(*approveDecision, u"approve"_s);
        const QJsonObject approveBody = bodyOf(server.requests().last());
        QCOMPARE(approveBody.value(u"userCode"_s).toString(), u"BCDFGHJK"_s);
        QCOMPARE(approveBody.value(u"decision"_s).toString(), u"approve"_s);

        start = ops.count();
        controller->verifyDeviceCode(u"ZZZZ-ZZZZ"_s);
        QVERIFY(waitOperation(ops, start, u"verifyDeviceCode"_s, &ok, &message));
        QVERIFY(!ok);
        QCOMPARE(controller->deviceState(), u"idle"_s);
        QCOMPARE(controller->deviceErrorReason(), u"invalid_user_code"_s);

        // OAuth consent: a pushed request is looked up and approved with its two query params.
        start = ops.count();
        controller->lookupAuthorization(u"client-1"_s, u"urn:ietf:params:oauth:request_uri:abc123"_s);
        QVERIFY(waitOperation(ops, start, u"lookupAuthorization"_s, &ok, &message));
        QVERIFY2(ok, qPrintable(message));
        QCOMPARE(controller->authorizationState(), u"consent"_s);
        QCOMPARE(controller->authorizationRequest().value(u"clientName"_s).toString(), u"Baander Player"_s);
        QCOMPARE(controller->authorizationRequest().value(u"clientType"_s).toString(), u"public"_s);
        QCOMPARE(controller->authorizationRequest().value(u"scopes"_s).toList().size(), 2);
        QCOMPARE(controller->authorizationRequest().value(u"redirectUri"_s).toString(),
                 u"http://127.0.0.1:9999/callback"_s);
        const auto &lookupRequest = server.requests().last();
        QCOMPARE(QString::fromUtf8(lookupRequest.headers.value("authorization")), u"DPoP access-oauth"_s);
        QCOMPARE(proofClaims(lookupRequest).value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-oauth"_s));

        QSignalSpy redirectSpy(controller.get(), &DesktopAuthController::authorizationRedirectRequested);
        start = ops.count();
        controller->decideAuthorization(u"client-1"_s, u"urn:ietf:params:oauth:request_uri:abc123"_s, u"approve"_s);
        QVERIFY(waitOperation(ops, start, u"decideAuthorization"_s, &ok, &message));
        QVERIFY(ok);
        QCOMPARE(controller->authorizationState(), u"leaving"_s);
        QCOMPARE(controller->authorizationRedirectUri(),
                 u"http://127.0.0.1:9999/callback?code=code-1&state=xyz"_s);
        QCOMPARE(redirectSpy.count(), 1);
        const QJsonObject decisionBody = bodyOf(server.requests().last());
        QCOMPARE(decisionBody.value(u"client_id"_s).toString(), u"client-1"_s);
        QCOMPARE(decisionBody.value(u"request_uri"_s).toString(),
                 u"urn:ietf:params:oauth:request_uri:abc123"_s);
        QCOMPARE(decisionBody.value(u"decision"_s).toString(), u"approve"_s);

        start = ops.count();
        controller->lookupAuthorization(u"client-1"_s, u"urn:wrong"_s);
        QVERIFY(waitOperation(ops, start, u"lookupAuthorization"_s, &ok, &message));
        QVERIFY(!ok);
        QCOMPARE(controller->authorizationState(), u"rejected"_s);
        QCOMPARE(controller->authorizationErrorCode(), u"invalid_request_uri"_s);
    }
};

QTEST_MAIN(DesktopAuthTest)
#include "tst_desktop_auth.moc"
