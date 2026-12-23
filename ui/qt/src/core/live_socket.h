#pragma once

#include "core/bridge/qt_web_socket.h"

#include "baander/client/live/live_socket.h"

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QUrl>

#include <memory>

namespace baander::core {

class ApiClient;

/** Scheme, host and port of a server's http(s) address, as WebSocket tickets and handshakes send them. */
QString serializedOrigin(const QUrl &baseUrl);

/** The client core's LiveSocket for one signed-in member, in Qt's types and on the app's loop. */
class LiveSocket : public QObject
{
    Q_OBJECT

public:
    explicit LiveSocket(ApiClient *api, QObject *parent = nullptr);
    /** Shows a socket and its API client that another object of the core owns and that outlive this one. */
    LiveSocket(client::LiveSocket &socket, client::ApiClient &api, QObject *parent = nullptr);

    /** Connects to this address instead of the server's. */
    void setWebSocketUrl(const QUrl &url);
    void setReconnectPolicy(int initialDelayMs, int maxDelayMs);
    void setKeepaliveInterval(int milliseconds);

    void start() { socket_.start(); }
    void stop() { socket_.stop(); }
    /** Replaces the socket with one on a new ticket; an open socket reports `disconnected()` first. */
    void reconnectNow() { socket_.reconnectNow(); }
    bool isConnected() const { return socket_.isConnected(); }
    bool send(const QJsonObject &message);
    QString origin() const;

    client::LiveSocket &coreSocket() { return socket_; }

signals:
    void connected();
    void disconnected();
    void messageReceived(const QJsonObject &message);
    void errorOccurred(const QString &message);

private:
    void connectSignals();

    client::ApiClient &api_;
    QtWebSocket webSocket_;
    /** Only for a socket of its own. */
    std::unique_ptr<client::LiveSocket> own_;
    client::LiveSocket &socket_;
    client::Scope scope_;
};

} // namespace baander::core
