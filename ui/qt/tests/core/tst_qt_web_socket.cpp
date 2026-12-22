#include "core/bridge/convert.h"
#include "core/bridge/qt_web_socket.h"

#include <QTcpServer>
#include <QTcpSocket>
#include <QTest>
#include <QWebSocket>
#include <QWebSocketServer>

#include <functional>
#include <memory>

using namespace Qt::StringLiterals;
using namespace baander;
using namespace baander::core;

namespace {

/** Accepts sockets and keeps what they send. */
class Server : public QObject
{
public:
    Server()
        : listener(u"qt-web-socket"_s, QWebSocketServer::NonSecureMode)
    {
        if (!listener.listen(QHostAddress::LocalHost)) qFatal("Could not listen for WebSocket connections.");
        connect(&listener, &QWebSocketServer::newConnection, this, [this] {
            socket = listener.nextPendingConnection();
            connect(socket, &QWebSocket::textMessageReceived, this, [this](const QString &text) { received.append(text); });
            connect(socket, &QWebSocket::disconnected, this, [this] { closed = true; });
        });
    }

    QUrl url() const { return QUrl(u"ws://127.0.0.1:%1/api/ws?ticket=a%2Fb"_s.arg(listener.serverPort())); }

    QWebSocketServer listener;
    QWebSocket *socket = nullptr;
    QStringList received;
    bool closed = false;
};

/** One connection and what its handlers were told. */
struct Asked
{
    void open(QtWebSocket &sockets, const QUrl &url, std::size_t maximumMessage = 0)
    {
        opening = true;
        connection = sockets.open({.url = *urlToCore(url), .origin = "https://music.baander.app", .maximumMessage = maximumMessage}, {
            .opened = [this] {
                note(u"opened"_s);
                if (onOpened) onOpened();
            },
            .received = [this](std::string_view text) {
                note(toQt(text));
                if (onReceived) onReceived();
            },
            .ended = [this](const client::WebSocketEnd &how) {
                note(how.failed ? u"failed"_s : u"closed"_s);
                reason = toQt(how.reason);
                if (onEnded) onEnded();
            },
        });
        opening = false;
    }

    void note(const QString &event)
    {
        QVERIFY2(!opening, "A handler ran inside open().");
        events.append(event);
    }

    std::unique_ptr<client::WebSocketConnection> connection;
    std::function<void()> onOpened;
    std::function<void()> onReceived;
    std::function<void()> onEnded;
    bool opening = false;
    QStringList events;
    QString reason;
};

} // namespace

class QtWebSocketTest : public QObject
{
    Q_OBJECT

private slots:
    void textGoesBothWays()
    {
        Server server;
        Asked asked;
        asked.open(sockets_, server.url());
        QVERIFY(!asked.connection->send("early"));
        QTRY_COMPARE(asked.events, QStringList{u"opened"_s});
        QTRY_VERIFY(server.socket != nullptr);
        QCOMPARE(server.socket->origin(), u"https://music.baander.app"_s);
        QCOMPARE(server.socket->requestUrl().toString(QUrl::FullyEncoded), server.url().toString(QUrl::FullyEncoded));

        QVERIFY(asked.connection->send("Bånd 🎵"));
        QTRY_COMPARE(server.received, QStringList{u"Bånd 🎵"_s});
        server.socket->sendBinaryMessage("binary");
        server.socket->sendTextMessage(u"Får 🎵"_s);
        QTRY_COMPARE(asked.events, (QStringList{u"opened"_s, u"Får 🎵"_s}));
    }

    void theServerClosesTheConnection()
    {
        Server server;
        Asked asked;
        asked.open(sockets_, server.url());
        QTRY_VERIFY(server.socket != nullptr && !asked.events.isEmpty());
        server.socket->close(QWebSocketProtocol::CloseCodePolicyViolated, u"The account is gone."_s);
        QTRY_COMPARE(asked.events, (QStringList{u"opened"_s, u"closed"_s}));
        QCOMPARE(asked.reason, u"The account is gone."_s);
        QVERIFY(!asked.connection->send("late"));
    }

    void aBrokenConnectionFails()
    {
        Server server;
        Asked asked;
        asked.open(sockets_, server.url());
        QTRY_VERIFY(server.socket != nullptr && !asked.events.isEmpty());
        server.socket->abort();
        QTRY_COMPARE(asked.events, (QStringList{u"opened"_s, u"failed"_s}));
        QCOMPARE(asked.reason, u"The remote host closed the connection"_s);
        QTest::qWait(20);
        QCOMPARE(asked.events.size(), 2);
    }

    void aConnectionThatNeverOpensFailsOnce_data()
    {
        QTest::addColumn<QUrl>("url");
        QTest::addColumn<QString>("reason");
        QTest::newRow("nobody listens") << QUrl(u"ws://127.0.0.1:1/"_s) << u"Connection refused"_s;
        QTest::newRow("another protocol") << QUrl(u"http://127.0.0.1:1/"_s) << u"Unsupported WebSocket scheme: http"_s;
    }

    void aConnectionThatNeverOpensFailsOnce()
    {
        QFETCH(QUrl, url);
        QFETCH(QString, reason);
        Asked asked;
        asked.open(sockets_, url);
        QTRY_COMPARE(asked.events, QStringList{u"failed"_s});
        QCOMPARE(asked.reason, reason);
        QTest::qWait(20);
        QCOMPARE(asked.events.size(), 1);
    }

    void aRefusedHandshakeFails()
    {
        QTcpServer server;
        QVERIFY(server.listen(QHostAddress::LocalHost));
        connect(&server, &QTcpServer::newConnection, &server, [&server] {
            QTcpSocket *socket = server.nextPendingConnection();
            connect(socket, &QTcpSocket::readyRead, socket, [socket] {
                if (socket->readAll().contains("\r\n\r\n")) socket->write("HTTP/1.1 403 Forbidden\r\nContent-Length: 0\r\n\r\n");
            });
        });
        Asked asked;
        asked.open(sockets_, QUrl(u"ws://127.0.0.1:%1/"_s.arg(server.serverPort())));
        QTRY_COMPARE(asked.events, QStringList{u"failed"_s});
        QVERIFY2(asked.reason.contains(u"403"_s), qPrintable(asked.reason));
    }

    void aMessageOverTheLimitFailsTheConnection()
    {
        Server server;
        Asked asked;
        asked.open(sockets_, server.url(), 1000);
        QTRY_VERIFY(server.socket != nullptr && !asked.events.isEmpty());
        const QString fits(1000, u'a');
        server.socket->sendTextMessage(fits);
        server.socket->sendTextMessage(QString(1001, u'a'));
        QTRY_COMPARE(asked.events, (QStringList{u"opened"_s, fits, u"failed"_s}));
        QCOMPARE(asked.reason, u"Received message is too big."_s);
        QTRY_VERIFY(server.closed);
    }

    void aHandlerMayDestroyItsConnection()
    {
        Server first;
        Asked atOpening;
        atOpening.onOpened = [&] { atOpening.connection.reset(); };
        atOpening.open(sockets_, first.url());
        QTRY_VERIFY(first.closed);
        QCOMPARE(atOpening.events, QStringList{u"opened"_s});

        Server second;
        Asked atText;
        atText.onReceived = [&] { atText.connection.reset(); };
        atText.open(sockets_, second.url());
        QTRY_VERIFY(second.socket != nullptr);
        second.socket->sendTextMessage(u"one"_s);
        second.socket->sendTextMessage(u"two"_s);
        QTRY_VERIFY(second.closed);
        QCOMPARE(atText.events, (QStringList{u"opened"_s, u"one"_s}));

        Server third;
        Asked atEnd;
        atEnd.onEnded = [&] { atEnd.connection.reset(); };
        atEnd.open(sockets_, third.url());
        QTRY_VERIFY(third.socket != nullptr);
        third.socket->abort();
        QTRY_COMPARE(atEnd.events.size(), 2);
        QTest::qWait(20);
        QCOMPARE(atEnd.events, (QStringList{u"opened"_s, u"failed"_s}));
    }

    void aDestroyedConnectionIsClosedAndSilent()
    {
        Server server;
        Asked asked;
        asked.open(sockets_, server.url());
        QTRY_VERIFY(server.socket != nullptr && !asked.events.isEmpty());
        server.socket->sendTextMessage(u"late"_s);
        asked.connection.reset();
        QTRY_VERIFY(server.closed);
        QCOMPARE(asked.events, QStringList{u"opened"_s});

        // The end of this one is already waiting for the event loop when its handle goes.
        Asked unopened;
        unopened.open(sockets_, QUrl(u"http://127.0.0.1:1/"_s));
        unopened.connection.reset();
        QTest::qWait(20);
        QVERIFY(unopened.events.isEmpty());
    }

private:
    QtWebSocket sockets_;
};

QTEST_GUILESS_MAIN(QtWebSocketTest)
#include "tst_qt_web_socket.moc"
