#pragma once

#include <QJsonObject>
#include <QObject>
#include <QString>
#include <QTimer>
#include <QUrl>

class QWebSocket;

namespace baander::core {

class ApiClient;

/** The serialized http(s) origin of a server base URL, as the WebSocket tickets and handshakes send it. */
QString serializedOrigin(const QUrl &baseUrl);

/** Builds the ws(s) `/api/ws?ticket=...` URL for a server base URL. */
QUrl webSocketEndpoint(const QUrl &baseUrl);

/**
 * One member's live socket. It requests a single-use ticket from `POST /api/ws/tickets` with the
 * member's DPoP-bound API client, sends the server origin as `Origin` and reconnects with backoff.
 */
class LiveSocket : public QObject
{
    Q_OBJECT

public:
    explicit LiveSocket(ApiClient *api, QObject *parent = nullptr);
    ~LiveSocket() override;

    void setWebSocketUrl(const QUrl &url);
    QUrl webSocketUrl() const;
    void setReconnectPolicy(int initialDelayMs, int maxDelayMs);
    void setKeepaliveInterval(int milliseconds);

    void start();
    void stop();
    /** Replaces the socket with one on a new ticket; an open socket reports `disconnected()` first. */
    void reconnectNow();
    bool isRunning() const { return running_; }
    bool isConnected() const;
    bool send(const QJsonObject &message);
    QString origin() const;
    QString lastError() const { return lastError_; }

signals:
    void connected();
    void disconnected();
    void messageReceived(const QJsonObject &message);
    void errorOccurred(const QString &message);

private:
    void connectNow();
    void requestTicket();
    void handleSocketConnected();
    void handleSocketDisconnected();
    void handleSocketError();
    void openSocket(const QString &ticket);
    void scheduleReconnect();
    void clearSocket();

    ApiClient *api_ = nullptr;
    QWebSocket *socket_ = nullptr;
    QTimer reconnectTimer_;
    QTimer keepaliveTimer_;
    QUrl webSocketUrlOverride_;
    QString lastError_;
    int initialDelayMs_ = 1000;
    int maxDelayMs_ = 30000;
    int nextDelayMs_ = 1000;
    int keepaliveMs_ = 30000;
    int generation_ = 0;
    bool running_ = false;
    bool ticketPending_ = false;
};

} // namespace baander::core
