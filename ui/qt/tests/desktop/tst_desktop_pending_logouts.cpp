#include "desktop_test_helpers.h"

#include "core/dpop_proof.h"

#include <QFile>
#include <QSignalSpy>
#include <QTest>

#include <sys/stat.h>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::desktop;
using namespace desktop_test;

namespace {

/** Answers sign-in, refresh and logout; `logouts` holds the statuses of the next logouts, then 200. */
struct Server {
    LocalHttpServer http;
    int accessLifetime = 3600;
    int refreshStatus = 200;
    QList<int> logouts;
    std::function<void()> onLogout;

    explicit Server(quint16 port = 0)
        : http(port)
    {
        http.setHandler([this](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-login"_s, u"refresh-login"_s,
                                                      profileJson(u"user_00000000000000001"_s, u"Alice"_s,
                                                                  u"alice@baander.app"_s, {u"ROLE_USER"_s}, true),
                                                      accessLifetime));
            }
            if (request.path == "/api/auth/refresh") {
                if (refreshStatus != 200) return apiError(refreshStatus, u"refresh"_s, u"Refused."_s);
                return jsonResponse(200, QJsonObject{{u"data"_s, tokenObject(u"access-new"_s, u"refresh-new"_s)}});
            }
            if (request.path == "/api/auth/logout") {
                if (onLogout) onLogout();
                const int status = logouts.isEmpty() ? 200 : logouts.takeFirst();
                if (status != 200) return apiError(status, QString::number(status), u"Not now."_s);
                return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"message"_s, u"Token revoked."_s}}}});
            }
            return apiError(404, u"404"_s, u"Not found."_s);
        });
    }

    QList<LocalHttpServer::Request> sent(const QByteArray &path) const
    {
        QList<LocalHttpServer::Request> matching;
        for (const auto &request : http.requests()) {
            if (request.path == path) matching.append(request);
        }
        return matching;
    }

    QByteArrayList logoutTokens() const
    {
        QByteArrayList tokens;
        for (const auto &request : sent("/api/auth/logout")) tokens.append(request.headers.value("authorization"));
        return tokens;
    }
};

struct Device : Fixture {
    explicit Device(const QUrl &server) { setServerUrl(server.toString()); }

    QDir logoutDirectory() const { return QDir(QDir(dataDirectory).filePath(u"logouts"_s)); }

    QFileInfoList pending() const { return logoutDirectory().entryInfoList({u"*.json"_s}, QDir::Files); }

    QJsonObject onlyEntry() const
    {
        QFile file(pending().value(0).filePath());
        return file.open(QIODevice::ReadOnly) ? QJsonDocument::fromJson(file.readAll()).object() : QJsonObject();
    }

    bool settled() const { return pending().isEmpty() && fileKeyCount() == 0; }
};

mode_t fileMode(const QString &path)
{
    struct stat st {};
    return ::stat(QFile::encodeName(path).constData(), &st) == 0 ? st.st_mode & 07777 : 0;
}

} // namespace

class DesktopPendingLogoutsTest : public QObject
{
    Q_OBJECT

private slots:
    void aLogoutWithoutNetworkSignsOutAtOnceAndIsSentAtTheNextStart()
    {
        auto server = std::make_unique<Server>();
        const quint16 port = server->http.port();
        Device device(server->http.baseUrl());
        {
            auto auth = device.controller();
            QVERIFY(login(*auth));
            server.reset();

            QSignalSpy finished(auth.get(), &DesktopAuthController::operationFinished);
            auth->logout();
            QCOMPARE(finished.size(), 1);
            QCOMPARE(finished.first().at(0).toString(), u"logout"_s);
            QVERIFY(finished.first().at(1).toBool());
            QVERIFY(!auth->isAuthenticated());
            QVERIFY(!auth->isLoading());
            QCOMPARE(auth->notice(), QString());
            QVERIFY(auth->apiClient()->tokens().accessToken.isEmpty());
            QVERIFY(!device.sessionFileExists());
            QCOMPARE(device.pending().size(), 1);
            QCOMPARE(fileMode(device.pending().first().filePath()), mode_t(0600));
            QTest::qWait(100);
            QCOMPARE(device.pending().size(), 1);
            QCOMPARE(device.fileKeyCount(), 1);
        }

        server = std::make_unique<Server>(port);
        auto auth = device.controller();
        QVERIFY(!auth->isAuthenticated());
        QTRY_VERIFY(device.settled());
        QCOMPARE(server->logoutTokens(), QByteArrayList{"DPoP access-login"});
        const QJsonObject claims = proofClaims(server->sent("/api/auth/logout").first());
        QCOMPARE(claims.value(u"htm"_s).toString(), u"POST"_s);
        QCOMPARE(claims.value(u"htu"_s).toString(), server->http.baseUrl().toString() + u"/api/auth/logout"_s);
        QCOMPARE(claims.value(u"ath"_s).toString(), dpopAccessTokenHash(u"access-login"_s));
        QVERIFY(server->sent("/api/auth/refresh").isEmpty());
    }

    void anExpiredAccessTokenIsRefreshedAndSavedBeforeTheLogout()
    {
        Server server;
        server.accessLifetime = 1;
        Device device(server.http.baseUrl());
        QString savedRefreshToken;
        int keysAtLogout = 0;
        server.onLogout = [&] {
            savedRefreshToken = device.onlyEntry().value(u"tokens"_s).toObject().value(u"refreshToken"_s).toString();
            keysAtLogout = device.fileKeyCount();
        };
        auto auth = device.controller();
        QVERIFY(login(*auth));
        auth->logout();
        QTRY_VERIFY(device.settled());
        const auto refreshes = server.sent("/api/auth/refresh");
        QCOMPARE(refreshes.size(), 1);
        QVERIFY(refreshes.first().body.contains("refresh-login"));
        QCOMPARE(server.logoutTokens(), QByteArrayList{"DPoP access-new"});
        QCOMPARE(savedRefreshToken, u"refresh-new"_s);
        QCOMPARE(keysAtLogout, 1);
    }

    void aRefusedAccessTokenIsRefreshedOnce()
    {
        Server server;
        server.logouts = {401};
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        auth->logout();
        QTRY_VERIFY(device.settled());
        QCOMPARE(server.logoutTokens(), QByteArrayList({"DPoP access-login", "DPoP access-new"}));
        QCOMPARE(server.sent("/api/auth/refresh").size(), 1);
    }

    void aRefusedRefreshEndsTheEntry()
    {
        Server server;
        server.accessLifetime = 1;
        server.refreshStatus = 401;
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        auth->logout();
        QTRY_VERIFY(device.settled());
        QCOMPARE(server.sent("/api/auth/refresh").size(), 1);
        QVERIFY(server.logoutTokens().isEmpty());
        QCOMPARE(auth->errorMessage(), QString());
    }

    void anUnavailableServerKeepsTheEntryUntilALaterAttempt()
    {
        Server server;
        server.logouts = {503};
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        auth->logout();
        QTRY_COMPARE(server.logoutTokens().size(), 1);
        QTest::qWait(200);
        QCOMPARE(device.pending().size(), 1);
        QCOMPARE(device.fileKeyCount(), 1);
        QCOMPARE(server.logoutTokens().size(), 1);

        QTRY_VERIFY_WITH_TIMEOUT(device.settled(), 10000);
        QCOMPARE(server.logoutTokens().size(), 2);
    }

    void aStoredLogoutReachesOnlyItsOwnServer()
    {
        Server first;
        Server second;
        first.logouts = {503, 503, 503};
        Device device(first.http.baseUrl());
        {
            auto auth = device.controller();
            QVERIFY(login(*auth));
            auth->logout();
            QTRY_COMPARE(first.logoutTokens().size(), 1);
            QVERIFY(auth->setServerUrl(second.http.baseUrl().toString()));
            QVERIFY(login(*auth));
            QCOMPARE(device.fileKeyCount(), 2);
        }
        auto auth = device.controller();
        QVERIFY(auth->isAuthenticated());
        QTRY_COMPARE(first.logoutTokens().size(), 2);
        QTRY_COMPARE(second.sent("/api/auth/me").size(), 1);
        QTest::qWait(100);
        QVERIFY(second.logoutTokens().isEmpty());
        QVERIFY(second.sent("/api/auth/refresh").isEmpty());
        QCOMPARE(device.pending().size(), 1);
        QVERIFY(auth->isAuthenticated());
        QCOMPARE(first.sent("/api/auth/login").size(), 1);
    }

    void aRedirectIsNotFollowed()
    {
        Server target;
        LocalHttpServer server;
        const QByteArray location = target.http.baseUrl().toString().toUtf8() + "/api/auth/logout";
        int asked = 0;
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/auth/login") {
                return jsonResponse(200, authResponse(u"access-login"_s, u"refresh-login"_s, profileJson()));
            }
            ++asked;
            return LocalHttpServer::Response{307, {{"Location", location}}, {}};
        });
        Device device(server.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        auth->logout();
        QTRY_COMPARE(asked, 1);
        QTest::qWait(200);
        QVERIFY(target.http.requests().isEmpty());
        QCOMPARE(device.pending().size(), 1);
    }

    void anEntryWhoseKeyIsGoneIsRemovedUnsent()
    {
        auto server = std::make_unique<Server>();
        const quint16 port = server->http.port();
        Device device(server->http.baseUrl());
        {
            auto auth = device.controller();
            QVERIFY(login(*auth));
            server.reset();
            auth->logout();
        }
        QVERIFY(QDir(QDir(device.dataDirectory).filePath(u"keys"_s)).removeRecursively());
        server = std::make_unique<Server>(port);
        auto auth = device.controller();
        QTRY_VERIFY(device.pending().isEmpty());
        QTest::qWait(100);
        QVERIFY(server->http.requests().isEmpty());
    }

    void aLogoutThatCannotBeStoredIsSentOnce()
    {
        Server server;
        server.logouts = {503};
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        QVERIFY(login(*auth));
        QFile blocker(device.logoutDirectory().path());
        QVERIFY(blocker.open(QIODevice::WriteOnly));
        blocker.close();

        auth->logout();
        QVERIFY(!auth->isAuthenticated());
        QTRY_COMPARE(device.fileKeyCount(), 0);
        QCOMPARE(server.logoutTokens(), QByteArrayList{"DPoP access-login"});
    }

    void theOldestOfTooManyEntriesGetsOneLastAttempt()
    {
        Server server;
        server.logouts = QList<int>(1000, 503);
        Device device(server.http.baseUrl());
        auto auth = device.controller();
        for (int count = 1; count <= 21; ++count) {
            QVERIFY(login(*auth));
            auth->logout();
            QCOMPARE(device.pending().size(), count);
        }
        QTRY_COMPARE(device.pending().size(), 20);
        QTRY_COMPARE(device.fileKeyCount(), 20);
    }
};

QTEST_GUILESS_MAIN(DesktopPendingLogoutsTest)
#include "tst_desktop_pending_logouts.moc"
