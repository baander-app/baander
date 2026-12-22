#include "desktop/desktop_live.h"

#include "desktop_test_helpers.h"

#include <QCryptographicHash>
#include <QFile>
#include <QHostAddress>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QPointer>
#include <QQmlComponent>
#include <QQmlContext>
#include <QQmlEngine>
#include <QQmlEngineExtensionPlugin>
#include <QQuickWindow>
#include <QScopedPointer>
#include <QSignalSpy>
#include <QTest>
#include <QUrlQuery>
#include <QWebSocket>
#include <QWebSocketServer>

Q_IMPORT_QML_PLUGIN(Baander_DesktopThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::desktop;
using namespace desktop_test;

namespace {

const QStringList memberFamilies{u"playlists"_s, u"notifications"_s};

QJsonObject health(bool current)
{
    return QJsonObject{{u"state"_s, current ? u"current"_s : u"degraded"_s}, {u"oldestPendingAgeMs"_s, 0}};
}

/** The server's sign-in, ticket, recovery and WebSocket sides for the accounts alice and bob. */
class LiveServer : public QObject
{
public:
    LiveServer()
        : ws_(u"live-test"_s, QWebSocketServer::NonSecureMode)
    {
        if (!ws_.listen(QHostAddress::LocalHost, 0)) qFatal("Could not listen for WebSocket connections.");
        connect(&ws_, &QWebSocketServer::newConnection, this, [this] {
            while (QWebSocket *socket = ws_.nextPendingConnection()) accept(socket);
        });
        http.setHandler([this](const LocalHttpServer::Request &request) { return handle(request); });
    }

    ~LiveServer() override
    {
        for (QWebSocket *client : std::as_const(sockets_)) {
            client->disconnect(this);
            client->abort();
            client->deleteLater();
        }
    }

    QUrl webSocketUrl() const { return QUrl(u"ws://127.0.0.1:%1/api/ws"_s.arg(ws_.serverPort())); }
    bool open() const { return !sockets_.isEmpty(); }

    void send(const QString &type, const QStringList &named, int generation = 1, bool current = true)
    {
        sockets_.last()->sendTextMessage(QString::fromUtf8(QJsonDocument(QJsonObject{
            {u"version"_s, 1},
            {u"type"_s, type},
            {u"subscriptionId"_s, subscriptionId},
            {u"authorizationGeneration"_s, QString::number(generation)},
            {u"authorizationFingerprint"_s, fingerprint},
            {u"families"_s, QJsonArray::fromStringList(named)},
            {u"health"_s, health(current)},
        }).toJson(QJsonDocument::Compact)));
    }

    void sendRaw(const QJsonObject &message)
    {
        sockets_.last()->sendTextMessage(QString::fromUtf8(QJsonDocument(message).toJson(QJsonDocument::Compact)));
    }

    void drop() { sockets_.last()->close(QWebSocketProtocol::CloseCodeGoingAway); }
    /** Ends the connection without a WebSocket close, as a crashed server or a lost network does. */
    void abort() { sockets_.last()->abort(); }

    int requests(const QByteArray &path) const
    {
        return static_cast<int>(std::count_if(http.requests().begin(), http.requests().end(),
                                              [&path](const auto &request) { return request.path == path; }));
    }

    LocalHttpServer http;
    /** The accounts whose sockets opened, in order. */
    QStringList sessions;
    int subscriptions = 0;
    QList<QJsonObject> received;
    QString subscriptionId;
    QString fingerprint = u"bbbbbbbbbbbbbbbb"_s;
    QStringList families = memberFamilies;
    bool verified = true;
    bool answersSubscriptions = true;
    bool acceptsSockets = true;
    int recoveryStatus = 200;

private:
    LocalHttpServer::Response handle(const LocalHttpServer::Request &request)
    {
        if (request.path == "/api/auth/login") {
            const QString name = QJsonDocument::fromJson(request.body).object()
                                     .value(u"email"_s).toString().section(u'@', 0, 0);
            return jsonResponse(200, authResponse(u"access-"_s + name, u"refresh-"_s + name, profile(name)));
        }
        const QString account = QString::fromUtf8(request.headers.value("authorization")).section(u"access-"_s, 1);
        if (request.path == "/api/auth/me") return jsonResponse(200, QJsonObject{{u"data"_s, profile(account)}});
        if (request.path == "/api/ws/tickets") {
            if (!acceptsSockets) return apiError(503, u"503"_s, u"No tickets."_s);
            const QString ticket = QString::fromLatin1(
                QCryptographicHash::hash(QByteArray::number(++ticketSerial_), QCryptographicHash::Sha256).toHex());
            tickets_.insert(ticket, account);
            return jsonResponse(201, QJsonObject{{u"data"_s, QJsonObject{
                {u"ticket"_s, ticket},
                {u"expiresAt"_s, QDateTime::currentDateTimeUtc().addSecs(30).toString(Qt::ISODate)}}}});
        }
        if (request.path == "/api/live/recovery") {
            if (recoveryStatus != 200) return apiError(recoveryStatus, u"live"_s, u"No recovery."_s);
            return jsonResponse(200, QJsonObject{
                {u"version"_s, 1},
                {u"families"_s, QJsonArray::fromStringList(families)},
                {u"authorizationFingerprint"_s, fingerprint},
                {u"health"_s, health(true)},
            });
        }
        return apiError(404, u"404"_s, u"Not found."_s);
    }

    QJsonObject profile(const QString &name) const
    {
        return profileJson(u"user_"_s + name, name, name + u"@baander.app"_s, {u"ROLE_USER"_s}, verified);
    }

    void accept(QWebSocket *client)
    {
        sessions.append(tickets_.take(QUrlQuery(client->requestUrl()).queryItemValue(u"ticket"_s)));
        sockets_.append(client);
        connect(client, &QWebSocket::disconnected, this, [this, client] {
            sockets_.removeAll(client);
            client->deleteLater();
        });
        connect(client, &QWebSocket::textMessageReceived, this, [this](const QString &text) {
            const QJsonObject message = QJsonDocument::fromJson(text.toUtf8()).object();
            received.append(message);
            if (message != QJsonObject{{u"type"_s, u"live.subscribe"_s}, {u"version"_s, 1}}) return;
            subscriptionId = QString::number(++subscriptions).rightJustified(32, u'0');
            if (answersSubscriptions) send(u"live.ready"_s, families);
        });
    }

    QWebSocketServer ws_;
    QList<QWebSocket *> sockets_;
    QHash<QString, QString> tickets_;
    int ticketSerial_ = 0;
};

struct Session {
    LiveServer server;
    Fixture fixture;
    std::unique_ptr<DesktopAuthController> auth;
    std::unique_ptr<DesktopLive> live;
    std::unique_ptr<QSignalSpy> changes;

    explicit Session(const DesktopLiveTimings &timings = {})
    {
        fixture.setServerUrl(server.http.baseUrl().toString());
        auth = fixture.controller();
        live = std::make_unique<DesktopLive>(auth.get(), timings);
        live->socket()->setWebSocketUrl(server.webSocketUrl());
        live->socket()->setReconnectPolicy(20, 40);
        changes = std::make_unique<QSignalSpy>(live.get(), &DesktopLive::changed);
    }

    bool signIn(const QString &name = u"alice"_s) { return login(*auth, name + u"@baander.app"_s); }

    /** Signs alice in and forgets the announcement that a new subscription makes. */
    bool signInCurrent()
    {
        const bool current = signIn() && waitUntil([this] { return live->state() == u"current"_s; });
        changes->clear();
        return current;
    }

    QStringList lastChange() const { return changes->isEmpty() ? QStringList() : changes->last().first().toStringList(); }
};

} // namespace

class DesktopLiveTest : public QObject
{
    Q_OBJECT

private slots:
    void messagesFollowTheSharedProtocolFixture()
    {
        QFile file(QStringLiteral(BAANDER_LIVE_PROTOCOL_FIXTURE));
        QVERIFY(file.open(QIODevice::ReadOnly));
        const QJsonObject fixture = QJsonDocument::fromJson(file.readAll()).object();
        QCOMPARE(QJsonArray::fromStringList(liveFamilies()), fixture.value(u"families"_s).toArray());
        const QJsonArray valid = fixture.value(u"valid"_s).toArray();
        const QJsonArray invalid = fixture.value(u"invalid"_s).toArray();
        QVERIFY(!valid.isEmpty() && !invalid.isEmpty());
        for (const QJsonValue &message : valid) {
            QVERIFY2(parseLiveMessage(message.toObject()),
                     QJsonDocument(message.toObject()).toJson(QJsonDocument::Compact));
        }
        for (const QJsonValue &message : invalid) {
            QVERIFY2(!parseLiveMessage(message.toObject()),
                     QJsonDocument(message.toObject()).toJson(QJsonDocument::Compact));
        }
    }

    void familiesReachTheirDependents()
    {
        QCOMPARE(expandLiveFamilies({u"playlists"_s}), QStringList{u"playlists"_s});
        QCOMPARE(expandLiveFamilies({u"activity"_s}), (QStringList{u"activity"_s, u"recommendations"_s}));
        QCOMPARE(expandLiveFamilies({u"admin-alerts"_s}), (QStringList{u"notifications"_s, u"admin-alerts"_s}));
        QCOMPARE(expandLiveFamilies({u"libraries"_s}),
                 (QStringList{u"catalog"_s, u"activity"_s, u"playlists"_s, u"libraries"_s, u"lyrics"_s,
                              u"recommendations"_s}));
    }

    void signInSubscribesAndSignOutCloses()
    {
        Session session;
        QSignalSpy ended(session.live.get(), &DesktopLive::sessionEnded);
        QCOMPARE(session.live->state(), u"off"_s);

        QVERIFY(session.signIn());
        QTRY_COMPARE(session.live->state(), u"current"_s);
        QCOMPARE(session.server.sessions, QStringList{u"alice"_s});
        QCOMPARE(session.server.subscriptions, 1);
        QVERIFY(session.live->isConnected());
        QVERIFY(session.live->isReady());
        QCOMPARE(session.live->families(), memberFamilies);
        // A page that read before the subscription existed may have missed a change.
        QCOMPARE(session.changes->size(), 1);
        QVERIFY(session.lastChange().contains(u"playlists"_s));

        session.auth->logout();
        QTRY_COMPARE(session.live->state(), u"off"_s);
        QTRY_VERIFY(!session.server.open());
        QCOMPARE(ended.size(), 1);
        QVERIFY(session.live->families().isEmpty());
        QTest::qWait(150);
        QCOMPARE(session.server.sessions.size(), 1);
    }

    void anotherAccountOpensANewSession()
    {
        Session session;
        QVERIFY(session.signInCurrent());
        QSignalSpy ended(session.live.get(), &DesktopLive::sessionEnded);

        QVERIFY(session.signIn(u"bob"_s));
        QTRY_COMPARE(session.server.sessions, (QStringList{u"alice"_s, u"bob"_s}));
        QTRY_COMPARE(session.live->state(), u"current"_s);
        QCOMPARE(ended.size(), 1);
        QCOMPARE(session.server.subscriptions, 2);
    }

    void anotherServerOpensANewSession()
    {
        Session session;
        QVERIFY(session.signInCurrent());
        LiveServer other;
        QVERIFY(session.auth->setServerUrl(other.http.baseUrl().toString()));
        QCOMPARE(session.live->state(), u"off"_s);
        QTRY_VERIFY(!session.server.open());

        session.live->socket()->setWebSocketUrl(other.webSocketUrl());
        QVERIFY(session.signIn());
        QTRY_COMPARE(session.live->state(), u"current"_s);
        QCOMPARE(other.sessions, QStringList{u"alice"_s});
        QCOMPARE(session.server.sessions.size(), 1);
    }

    void anUnverifiedAccountGetsASessionOnceItsAddressIsVerified()
    {
        Session session;
        session.server.verified = false;
        QVERIFY(session.signIn());
        QTest::qWait(100);
        QCOMPARE(session.live->state(), u"off"_s);
        QCOMPARE(session.server.requests("/api/ws/tickets"), 0);

        session.server.verified = true;
        session.auth->refreshProfile();
        QTRY_COMPARE(session.live->state(), u"current"_s);
    }

    void aChangeNamesItsFamiliesAndTheirDependents()
    {
        Session session;
        QVERIFY(session.signInCurrent());
        session.server.send(u"live.changed"_s, {u"playlists"_s});
        QTRY_COMPARE(session.changes->size(), 1);
        QCOMPARE(session.lastChange(), QStringList{u"playlists"_s});
        session.server.send(u"live.changed"_s, {u"notifications"_s});
        QTRY_COMPARE(session.changes->size(), 2);
        QCOMPARE(session.lastChange(), (QStringList{u"notifications"_s, u"admin-alerts"_s}));

        // Health reports and messages of another subscription or generation announce nothing.
        session.server.send(u"live.health"_s, {});
        session.server.send(u"live.changed"_s, {u"playlists"_s}, 7);
        const QString own = std::exchange(session.server.subscriptionId, QString(32, u'f'));
        session.server.send(u"live.changed"_s, {u"playlists"_s});
        session.server.subscriptionId = own;
        session.server.send(u"live.changed"_s, {u"activity"_s});
        QTRY_COMPARE(session.lastChange(), (QStringList{u"activity"_s, u"recommendations"_s}));
        QCOMPARE(session.changes->size(), 3);
    }

    void aResetRecoversBeforeItAnnounces()
    {
        DesktopLiveTimings timings;
        timings.retryMs = 20;
        Session session(timings);
        session.server.families = {u"playlists"_s, u"admin-jobs"_s};
        QVERIFY(session.signInCurrent());

        session.server.recoveryStatus = 503;
        session.server.families = {u"playlists"_s};
        session.server.fingerprint = u"cccccccccccccccc"_s;
        session.server.send(u"live.reset"_s, {u"playlists"_s, u"admin-jobs"_s}, 2);
        QTRY_VERIFY(session.server.requests("/api/live/recovery") >= 2);
        QVERIFY(!session.live->isReady());
        QCOMPARE(session.live->state(), u"degraded"_s);
        // A change that arrives meanwhile waits for the recovery as well.
        session.server.send(u"live.changed"_s, {u"notifications"_s}, 2);
        QTest::qWait(60);
        QCOMPARE(session.changes->size(), 0);

        session.server.recoveryStatus = 200;
        QTRY_COMPARE(session.live->state(), u"current"_s);
        QCOMPARE(session.live->families(), QStringList{u"playlists"_s});
        QCOMPARE(session.changes->size(), 1);
        // A page of a family the account has lost reads again too, and the server refuses it.
        QCOMPARE(session.lastChange(),
                 (QStringList{u"playlists"_s, u"notifications"_s, u"admin-jobs"_s, u"admin-alerts"_s}));
        QCOMPARE(session.server.sessions.size(), 1);
    }

    void aLostSocketRecoversOverHttpAndSubscribesAgain()
    {
        Session session;
        QVERIFY(session.signInCurrent());
        QSignalSpy states(session.live.get(), &DesktopLive::stateChanged);
        session.server.acceptsSockets = false;
        session.server.drop();
        QTRY_COMPARE(session.changes->size(), 1);
        QCOMPARE(session.server.requests("/api/live/recovery"), 1);
        QVERIFY(session.live->isReady());
        QVERIFY(!session.live->isConnected());
        QCOMPARE(session.live->state(), u"degraded"_s);
        // Refused tickets do not make pages read again.
        QTRY_VERIFY(session.server.requests("/api/ws/tickets") >= 4);
        QCOMPARE(session.changes->size(), 1);

        session.server.acceptsSockets = true;
        QTRY_COMPARE(session.live->state(), u"current"_s);
        QCOMPARE(session.server.subscriptions, 2);
        QCOMPARE(session.changes->size(), 2);
        QVERIFY(session.lastChange().contains(u"playlists"_s));
    }

    void anAbortedSocketRecoversAndSharersHearOfTheLoss()
    {
        Session session;
        QVERIFY(session.signInCurrent());
        QSignalSpy lost(session.live->socket(), &LiveSocket::disconnected);
        session.server.abort();
        QTRY_COMPARE(session.server.subscriptions, 2);
        QTRY_COMPARE(session.live->state(), u"current"_s);
        QCOMPARE(lost.size(), 1);
        QVERIFY(session.lastChange().contains(u"playlists"_s));
    }

    void anUnansweredSubscriptionGetsANewSocket()
    {
        DesktopLiveTimings timings;
        timings.readyDeadlineMs = 60;
        Session session(timings);
        session.server.answersSubscriptions = false;
        QVERIFY(session.signIn());
        QTRY_VERIFY(session.server.sessions.size() >= 2);
        QCOMPARE(session.live->state(), u"degraded"_s);
        session.server.answersSubscriptions = true;
        QTRY_COMPARE(session.live->state(), u"current"_s);
    }

    void aSilentSubscriptionGetsANewSocketAndSharersHearOfTheLoss()
    {
        DesktopLiveTimings timings;
        timings.healthDeadlineMs = 1000;
        Session session(timings);
        QVERIFY(session.signInCurrent());
        QSignalSpy lost(session.live->socket(), &LiveSocket::disconnected);
        for (int i = 0; i < 4; ++i) {
            QTest::qWait(300);
            session.server.send(u"live.health"_s, {});
        }
        QCOMPARE(session.server.sessions.size(), 1);
        QCOMPARE(lost.size(), 0);
        QTRY_COMPARE(session.server.sessions.size(), 2);
        QCOMPARE(lost.size(), 1);
    }

    void aDegradedPublicationKeepsTheSocketAndReadsAgainRegularly()
    {
        DesktopLiveTimings timings;
        timings.fallbackMs = 100;
        Session session(timings);
        QVERIFY(session.signInCurrent());
        QTest::qWait(250);
        QCOMPARE(session.server.requests("/api/live/recovery"), 0);

        session.server.recoveryStatus = 503;
        session.server.send(u"live.health"_s, {}, 1, false);
        QTRY_COMPARE(session.live->state(), u"degraded"_s);
        QTRY_VERIFY(session.server.requests("/api/live/recovery") >= 1);
        QCOMPARE(session.changes->size(), 0);
        session.server.recoveryStatus = 200;
        QTRY_COMPARE(session.changes->size(), 1);
        QCOMPARE(session.live->state(), u"current"_s);
        QCOMPARE(session.server.sessions.size(), 1);
    }

    void otherClientsShareTheSocket()
    {
        Session session;
        QVERIFY(session.signInCurrent());
        QSignalSpy messages(session.live->socket(), &LiveSocket::messageReceived);
        const QJsonObject watch{{u"type"_s, u"disc_menu.watch"_s}, {u"sessionId"_s, u"menu-1"_s}};
        QVERIFY(session.live->socket()->send(watch));
        QTRY_VERIFY(session.server.received.contains(watch));
        const QJsonObject answer{{u"type"_s, u"disc_menu.session"_s}, {u"sessionId"_s, u"menu-1"_s}};
        session.server.sendRaw(answer);
        QTRY_COMPARE(messages.size(), 1);
        QCOMPARE(messages.first().first().toJsonObject(), answer);
        QCOMPARE(session.changes->size(), 0);
        QCOMPARE(session.live->state(), u"current"_s);
    }

    void aSessionCanEndWhileItsRequestsAreUnderWay()
    {
        Session session;
        QObject::connect(session.auth.get(), &DesktopAuthController::authenticatedChanged, session.auth.get(),
                         [&session] { QTimer::singleShot(0, session.auth.get(), [&session] { session.live.reset(); }); });
        QVERIFY(session.signIn());
        QTRY_COMPARE(session.server.requests("/api/ws/tickets"), 1);
        QVERIFY(session.live == nullptr);
        QTest::qWait(100);
        QVERIFY(session.server.sessions.isEmpty());
    }

    void aQmlPageReadsAgainWhenItsFamilyChanges()
    {
        Session session;
        QVERIFY(session.signInCurrent());
        QQmlEngine engine;
        engine.rootContext()->setContextProperty(u"desktopLive"_s, session.live.get());
        QQmlComponent component(&engine);
        component.setData(R"(
            import QtQuick
            import Baander.Desktop.Components
            Window {
                property int reads: 0
                visible: true
                width: 100
                height: 100
                DesktopLiveReload {
                    families: ["playlists"]
                    reload: function(done) { reads += 1; done(true) }
                }
            }
        )", QUrl(u"qrc:/live-page.qml"_s));
        QScopedPointer<QObject> window(component.create());
        QVERIFY2(window != nullptr, qPrintable(component.errorString()));
        session.server.send(u"live.changed"_s, {u"notifications"_s});
        session.server.send(u"live.changed"_s, {u"playlists"_s});
        QTRY_COMPARE(window->property("reads").toInt(), 1);
        QTest::qWait(700);
        QCOMPARE(window->property("reads").toInt(), 1);
    }
};

QTEST_MAIN(DesktopLiveTest)
#include "tst_desktop_live.moc"
