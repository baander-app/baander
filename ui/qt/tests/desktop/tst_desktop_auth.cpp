#include "desktop/desktop_auth_controller.h"
#include "desktop/desktop_client.h"
#include "desktop/desktop_downloads.h"
#include "desktop/desktop_live.h"

#include "desktop_test_helpers.h"

#include <QFile>
#include <QJSEngine>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTest>
#include <QUrl>

#include <algorithm>
#include <functional>
#include <sys/stat.h>
#include <utility>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::desktop;
using namespace desktop_test;

namespace {

bool reported(const QSignalSpy &operations, const QString &operation)
{
    return std::any_of(operations.begin(), operations.end(),
                       [&](const QVariantList &arguments) { return arguments.first().toString() == operation; });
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

} // namespace

/** The rules of signing in are tested in the client core; here are Qt's names, types, files and sockets. */
class DesktopAuthTest : public QObject
{
    Q_OBJECT

private slots:
    void aLoginIsKeptInPrivateFilesAndRestored()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        QJsonObject user = profileJson(u"user_1"_s, u"Alice"_s, u"alice@baander.app"_s, {u"ROLE_USER"_s, u"ROLE_ADMIN"_s},
                                       true, true, true, true);
        user.insert(u"pendingEmail"_s, u"new@baander.app"_s);
        user.insert(u"guestExpiresAt"_s, u"2026-12-31T00:00:00+00:00"_s);
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/me") return jsonResponse(200, QJsonObject{{u"data"_s, user}});
            if (server.requests().size() == 1) return dpopNonceChallenge("login-nonce-1");
            return jsonResponse(200, authResponse(u"access-login"_s, u"refresh-login"_s, user), {{"DPoP-Nonce", "login-nonce-2"}});
        });

        {
            auto controller = fixture.controller();
            QVERIFY(controller->isInitialized());
            QVERIFY(controller->user().isEmpty());
            QVERIFY(login(*controller));
            QCOMPARE(server.requests().size(), 2);
            QCOMPARE(proofHeader(server.requests().at(1)).value(u"alg"_s).toString(), u"EdDSA"_s);
            QCOMPARE(proofClaims(server.requests().at(1)).value(u"nonce"_s).toString(), u"login-nonce-1"_s);
            QCOMPARE(controller->publicId(), u"user_1"_s);
            QCOMPARE(controller->name(), u"Alice"_s);
            QCOMPARE(controller->email(), u"alice@baander.app"_s);
            QCOMPARE(controller->roles(), QStringList({u"ROLE_USER"_s, u"ROLE_ADMIN"_s}));
            QVERIFY(controller->isGuest());
            QVERIFY(controller->hasPassword());
            QVERIFY(controller->totpEnabled());
            QVERIFY(controller->emailVerified());
            QCOMPARE(controller->emailVerifiedAt(), u"2026-12-19T10:00:00+00:00"_s);
            QCOMPARE(controller->pendingEmail(), u"new@baander.app"_s);
            QCOMPARE(controller->guestExpiresAt(), u"2026-12-31T00:00:00+00:00"_s);
            QVERIFY(controller->isAdmin());
            QVERIFY(!controller->isSuperAdmin());
            QCOMPARE(controller->profile(), user.toVariantMap());
            QCOMPARE(controller->keyStorageBackend(), u"file"_s);
            QVERIFY(controller->keyStorageSummary().contains(u"Files"_s));
        }
        QCOMPARE(fileMode(fixture.sessionFile()), mode_t(0600));
        QCOMPARE(fixture.fileKeyCount(), 1);
        const QDir keys(QDir(fixture.dataDirectory).filePath(u"keys"_s));
        QCOMPARE(fileMode(keys.filePath(keys.entryList({u"*.key"_s}, QDir::Files).first())), mode_t(0600));

        user.insert(u"name"_s, u"Alice Cooper"_s);
        auto restored = fixture.controller();
        QVERIFY(restored->isAuthenticated());
        QVERIFY(restored->isInitializing());
        QCOMPARE(restored->name(), u"Alice"_s);
        QTRY_VERIFY(!restored->isInitializing());
        QCOMPARE(restored->name(), u"Alice Cooper"_s);
        QCOMPARE(server.requests().last().headers.value("authorization"), QByteArray("DPoP access-login"));
        QCOMPARE(proofClaims(server.requests().last()).value(u"nonce"_s).toString(), u"login-nonce-2"_s);
    }

    void anotherAccountSeesNoneOfTheSettingsBefore()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/user/audio-preferences/") {
                const int gain = request.headers.value("authorization") == "DPoP access-alice" ? 4 : -3;
                const QJsonObject payload{{u"schemaVersion"_s, 1}, {u"masterGain"_s, gain}};
                return jsonResponse(200, {{u"data"_s, QJsonObject{{u"payload"_s, payload}, {u"version"_s, 3}}}});
            }
            if (request.path != "/api/auth/login") return apiError(404, u"404"_s, u"Not found."_s);
            const QString name = bodyOf(request).value(u"email"_s).toString().section(u'@', 0, 0);
            return jsonResponse(200, authResponse(u"access-"_s + name, u"refresh-"_s + name, profileJson(u"user_"_s + name, name)));
        });
        const auto controller = fixture.controller();
        DesktopLive live(controller.get());
        DesktopDownloads downloads(controller.get(), {.defaultFolder = fixture.directory.filePath(u"Videos"_s)});
        const DesktopClient names(controller.get(), &live, &downloads, nullptr);
        baander::client::Json state;
        const auto watching = names.registry().watch("settings.audio", {}, [&state](const baander::client::NamedOutcome &outcome) {
            if (outcome) state = outcome->value;
        });

        controller->login(u"alice@baander.app"_s, u"secret123"_s);
        QTRY_COMPARE(state["payload"]["masterGain"].integer(), 4);
        controller->logout();
        QTRY_VERIFY(!controller->isAuthenticated());
        QVERIFY(!state["loaded"].boolean());
        QCOMPARE(state["payload"]["masterGain"].integer(), 0);
        controller->login(u"bob@baander.app"_s, u"secret123"_s);
        QTRY_COMPARE(state["payload"]["masterGain"].integer(), -3);
    }

    void aRefusalShowsItsCodeReasonAndDelay()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        LocalHttpServer::Response answer = apiError(401, u"AUTH_TOTP_REQUIRED"_s, u"Authentication code required."_s);
        server.setHandler([&](const LocalHttpServer::Request &) { return answer; });
        auto controller = fixture.controller();
        QVERIFY(!login(*controller));
        QVERIFY(controller->totpRequired());
        QCOMPARE(controller->errorCode(), u"AUTH_TOTP_REQUIRED"_s);
        QCOMPARE(controller->errorMessage(), u"Authentication code required."_s);

        answer = apiError(429, u"429"_s, u"Slow down."_s, {{u"reason"_s, u"rate_limited"_s}});
        answer.headers.emplaceBack("Retry-After", "7");
        QVERIFY(!login(*controller));
        QCOMPARE(controller->errorReason(), u"rate_limited"_s);
        QCOMPARE(controller->retryAfterSeconds(), 7);
        controller->clearError();
        QCOMPARE(controller->errorMessage(), QString());
        QCOMPARE(controller->retryAfterSeconds(), 0);
    }

    void everyCommandReportsUnderItsOwnName()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") return jsonResponse(200, authResponse(u"access"_s, u"refresh"_s, profileJson()));
            if (request.path == "/api/auth/me") return jsonResponse(200, QJsonObject{{u"data"_s, profileJson()}});
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"open"_s, false}, {u"emailChanged"_s, true}}}});
        });
        auto controller = fixture.controller();
        QVERIFY(!controller->isRegistrationChecked());
        controller->checkRegistrationOpen();
        QTRY_VERIFY(controller->isRegistrationChecked());
        QVERIFY(!controller->isRegistrationOpen());

        QSignalSpy operations(controller.get(), &DesktopAuthController::operationFinished);
        const std::pair<QString, std::function<void()>> commands[] = {
            {u"register"_s, [&] { controller->registerUser(u"Alice"_s, u"alice@baander.app"_s, u"password123"_s); }},
            {u"requestPasswordReset"_s, [&] { controller->requestPasswordReset(u"alice@baander.app"_s); }},
            {u"resetPassword"_s, [&] { controller->resetPassword(u"token"_s, u"password123"_s); }},
            {u"guestSetupInspect"_s, [&] { controller->guestSetupInspect(u"token"_s); }},
            {u"login"_s, [&] { controller->login(u"alice@baander.app"_s, u"secret123"_s); }},
            {u"guestSetupPassword"_s, [&] { controller->guestSetupPassword(u"token"_s, u"alice@baander.app"_s, u"password123"_s); }},
            {u"resendVerificationEmail"_s, [&] { controller->resendVerificationEmail(); }},
            {u"verifyEmail"_s, [&] { controller->verifyEmail(u"token"_s); }},
            {u"refreshProfile"_s, [&] { controller->refreshProfile(); }},
            {u"verifyDeviceCode"_s, [&] { controller->verifyDeviceCode(u"BCDF-GHJK"_s); }},
            {u"decideDeviceAuthorization"_s, [&] { controller->decideDeviceAuthorization(u"BCDF-GHJK"_s, u"deny"_s); }},
            {u"lookupAuthorization"_s, [&] { controller->lookupAuthorization(u"client-1"_s, u"urn:request"_s); }},
            {u"decideAuthorization"_s, [&] { controller->decideAuthorization(u"client-1"_s, u"urn:request"_s, u"deny"_s); }},
            {u"setServerUrl"_s, [&] { controller->setServerUrl(server.baseUrl().toString()); }},
            {u"logout"_s, [&] { controller->logout(); }},
        };
        for (const auto &[name, run] : commands) {
            operations.clear();
            run();
            QTRY_VERIFY2(reported(operations, name), qPrintable(name));
            if (name == u"verifyEmail"_s) QVERIFY(controller->emailChanged());
        }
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

    void theServerIsProbedWithoutAnAccount()
    {
        Fixture fixture;
        auto server = std::make_unique<LocalHttpServer>();
        server->setHandler([](const LocalHttpServer::Request &) {
            return jsonResponse(200, QJsonObject{{u"status"_s, u"ok"_s}});
        });
        fixture.setServerUrl(server->baseUrl().toString());
        auto controller = fixture.controller();
        QJSEngine engine;
        engine.evaluate(u"var answers = []"_s);
        const QJSValue done = engine.evaluate(u"(live => answers.push(live))"_s);
        const auto answers = [&engine] { return engine.evaluate(u"answers.join()"_s).toString(); };

        controller->probeServer(done);
        QTRY_COMPARE(answers(), u"true"_s);
        QCOMPARE(server->requests().size(), 1);
        QCOMPARE(server->requests().first().path, "/live");
        server.reset();
        controller->probeServer(done);
        QTRY_COMPARE(answers(), u"true,false"_s);
    }

    void aGuestLinkHasTheStateNamesOfItsScreen()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        LocalHttpServer::Response answer = jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"name"_s, u"Guest Person"_s}, {u"expiresAt"_s, u"2026-12-31T00:00:00+00:00"_s}}}});
        server.setHandler([&](const LocalHttpServer::Request &) { return answer; });
        auto controller = fixture.controller();
        QCOMPARE(controller->guestSetupStatus(), u"idle"_s);
        controller->guestSetupInspect(u"token"_s);
        QCOMPARE(controller->guestSetupStatus(), u"checking"_s);
        QTRY_COMPARE(controller->guestSetupStatus(), u"ready"_s);
        QCOMPARE(controller->guestSetupName(), u"Guest Person"_s);
        QCOMPARE(controller->guestSetupExpiresAt(), u"2026-12-31T00:00:00+00:00"_s);

        answer = apiError(410, u"410"_s, u"The setup link is no longer valid."_s, {{u"reason"_s, u"used"_s}});
        controller->guestSetupInspect(u"token"_s);
        QTRY_COMPARE(controller->guestSetupStatus(), u"refused"_s);
        QCOMPARE(controller->guestSetupRefusal(), u"used"_s);
        answer = apiError(503, u"503"_s, u"Not now."_s);
        controller->guestSetupInspect(u"token"_s);
        QTRY_COMPARE(controller->guestSetupStatus(), u"unreadable"_s);
    }

    void aDeviceHasTheStateNamesOfItsScreen()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject device{{u"userCode"_s, u"BCDF-GHJK"_s}, {u"clientId"_s, u"tv-client"_s}, {u"clientName"_s, u"Living room TV"_s},
                                 {u"scopes"_s, QJsonArray{u"profile"_s, u"library"_s}}, {u"expiresAt"_s, u"2026-12-19T12:00:00+00:00"_s}, {u"readsAllLibraries"_s, true}};
        QStringList decisions;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") return jsonResponse(200, authResponse(u"access"_s, u"refresh"_s, profileJson()));
            if (request.path == "/api/oauth/device/verify" && !request.target.contains("BCDF")) {
                return apiError(400, u"400"_s, u"Unknown user code."_s, {{u"reason"_s, u"invalid_user_code"_s}});
            }
            if (request.path == "/api/oauth/device/verify") return jsonResponse(200, QJsonObject{{u"data"_s, device}});
            decisions.append(bodyOf(request).value(u"decision"_s).toString());
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                {u"decision"_s, decisions.last() == u"deny"_s ? u"denied"_s : u"approved"_s}}}});
        });
        auto controller = fixture.controller();
        QVERIFY(login(*controller));
        QCOMPARE(controller->deviceState(), u"idle"_s);
        QVERIFY(controller->deviceRequest().isEmpty());
        for (const auto &[decision, state] : {std::pair{u"approve"_s, u"approved"_s}, std::pair{u"deny"_s, u"denied"_s}}) {
            controller->verifyDeviceCode(u"BCDF-GHJK"_s);
            QCOMPARE(controller->deviceState(), u"lookingUp"_s);
            QTRY_COMPARE(controller->deviceState(), u"confirm"_s);
            QVariantMap shown = device.toVariantMap();
            shown.insert(u"scopes"_s, QStringList{u"profile"_s, u"library"_s});
            QCOMPARE(controller->deviceRequest(), shown);
            controller->decideDeviceAuthorization(u"BCDF-GHJK"_s, u"maybe"_s);
            controller->decideDeviceAuthorization(u"BCDF-GHJK"_s, decision);
            QTRY_COMPARE(controller->deviceState(), state);
        }
        QCOMPARE(decisions, QStringList({u"approve"_s, u"deny"_s}));

        controller->verifyDeviceCode(u"ZZZZ-ZZZZ"_s);
        QTRY_COMPARE(controller->deviceErrorReason(), u"invalid_user_code"_s);
        QCOMPARE(controller->deviceError(), u"Unknown user code."_s);
    }

    void anotherAppHasTheStateNamesOfItsScreen()
    {
        Fixture fixture;
        LocalHttpServer server;
        fixture.setServerUrl(server.baseUrl().toString());
        const QJsonObject app{{u"client_id"_s, u"client-1"_s}, {u"client_name"_s, u"Player"_s}, {u"client_type"_s, u"public"_s},
                              {u"scopes"_s, QJsonArray{u"profile"_s}}, {u"redirect_uri"_s, u"http://127.0.0.1:9999/callback"_s}};
        QString returned = u"https://other.baander.app/callback?code=1"_s;
        bool known = true;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") return jsonResponse(200, authResponse(u"access"_s, u"refresh"_s, profileJson()));
            if (request.method == "POST") return jsonResponse(200, QJsonObject{{u"redirect_uri"_s, returned}});
            return known ? jsonResponse(200, app)
                         : jsonResponse(400, QJsonObject{{u"error"_s, u"invalid_request_uri"_s}, {u"error_description"_s, u"Unknown request."_s}});
        });
        auto controller = fixture.controller();
        controller->lookupAuthorization(u"client-1"_s, u"urn:request"_s);
        QCOMPARE(controller->authorizationState(), u"failed"_s);
        controller->resetAuthorization();
        QCOMPARE(controller->authorizationState(), u"idle"_s);

        QVERIFY(login(*controller));
        QSignalSpy redirects(controller.get(), &DesktopAuthController::authorizationRedirectRequested);
        controller->lookupAuthorization(u"client-1"_s, u"urn:request"_s);
        QCOMPARE(controller->authorizationState(), u"loading"_s);
        QTRY_COMPARE(controller->authorizationState(), u"consent"_s);
        QCOMPARE(controller->authorizationRequest(),
                 (QVariantMap{{u"clientId"_s, u"client-1"_s}, {u"clientName"_s, u"Player"_s}, {u"clientType"_s, u"public"_s},
                              {u"scopes"_s, QStringList{u"profile"_s}}, {u"redirectUri"_s, u"http://127.0.0.1:9999/callback"_s}}));
        controller->decideAuthorization(u"client-1"_s, u"urn:request"_s, u"approve"_s);
        QTRY_COMPARE(controller->authorizationState(), u"unsafeRedirect"_s);
        QVERIFY(redirects.isEmpty());

        returned = u"http://127.0.0.1:9999/callback?code=code-1&state=xyz"_s;
        controller->decideAuthorization(u"client-1"_s, u"urn:request"_s, u"approve"_s);
        QTRY_COMPARE(controller->authorizationState(), u"leaving"_s);
        QCOMPARE(controller->authorizationRedirectUri(), returned);
        QCOMPARE(redirects.size(), 1);
        QCOMPARE(redirects.first().first().toString(), returned);

        known = false;
        controller->lookupAuthorization(u"client-1"_s, u"urn:wrong"_s);
        QTRY_COMPARE(controller->authorizationState(), u"rejected"_s);
        QCOMPARE(controller->authorizationErrorCode(), u"invalid_request_uri"_s);
        QCOMPARE(controller->authorizationError(), u"Unknown request."_s);
    }

    void aServerAddressIsCheckedBeforeItIsUsed()
    {
        Fixture fixture;
        fixture.setServerUrl(u"https://music.baander.app"_s);
        auto controller = fixture.controller();
        QSignalSpy ops(controller.get(), &DesktopAuthController::operationFinished);
        QSignalSpy moved(controller.get(), &DesktopAuthController::serverUrlChanged);
        QVERIFY(!controller->setServerUrl(u"ftp://music.baander.app"_s));
        QCOMPARE(controller->errorMessage(), u"The server address must use http or https."_s);
        QCOMPARE(controller->serverUrl(), u"https://music.baander.app"_s);
        QVERIFY(controller->setServerUrl(u"https://music.baander.app/"_s));
        QVERIFY(moved.isEmpty());
        QCOMPARE(controller->errorMessage(), QString());
        QVERIFY(controller->setServerUrl(u" HTTPS://Other.baander.app:443/ "_s));
        QCOMPARE(moved.size(), 1);
        QCOMPARE(controller->notice(), u"Server address saved."_s);
        QCOMPARE(controller->apiClient()->baseUrl().host(), u"other.baander.app"_s);
        QCOMPARE(ops.size(), 3);
        QCOMPARE(ops.last(), (QVariantList{u"setServerUrl"_s, true, u"Server address saved."_s}));
    }
};

QTEST_MAIN(DesktopAuthTest)
#include "tst_desktop_auth.moc"
