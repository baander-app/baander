#include "core/live_socket.h"

#include "core/api_client.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QJsonParseError>
#include <QNetworkRequest>
#include <QPointer>
#include <QRegularExpression>
#include <QUrlQuery>
#include <QWebSocket>

#include <algorithm>

namespace baander::core {

QString serializedOrigin(const QUrl &baseUrl)
{
    const QString scheme = baseUrl.scheme().toLower();
    const QString host = baseUrl.host().toLower();
    if ((scheme != QStringLiteral("http") && scheme != QStringLiteral("https")) || host.isEmpty()) return {};
    QString origin = scheme + QStringLiteral("://") + host;
    const int port = baseUrl.port();
    if (port >= 0 && !((scheme == QStringLiteral("http") && port == 80)
                       || (scheme == QStringLiteral("https") && port == 443))) {
        origin += QStringLiteral(":") + QString::number(port);
    }
    return origin;
}

QUrl webSocketEndpoint(const QUrl &baseUrl)
{
    QUrl url = baseUrl;
    url.setScheme(baseUrl.scheme() == QStringLiteral("https") ? QStringLiteral("wss") : QStringLiteral("ws"));
    url.setPath(QStringLiteral("/api/ws"));
    url.setQuery(QString());
    url.setFragment(QString());
    return url;
}

LiveSocket::LiveSocket(ApiClient *api, QObject *parent)
    : QObject(parent)
    , api_(api)
{
    reconnectTimer_.setSingleShot(true);
    connect(&reconnectTimer_, &QTimer::timeout, this, &LiveSocket::connectNow);
    keepaliveTimer_.setInterval(keepaliveMs_);
    connect(&keepaliveTimer_, &QTimer::timeout, this, [this] {
        if (isConnected()) send(QJsonObject{{QStringLiteral("type"), QStringLiteral("ping")}});
    });
}

LiveSocket::~LiveSocket()
{
    running_ = false;
    ++generation_;
    reconnectTimer_.stop();
    keepaliveTimer_.stop();
    clearSocket();
}

void LiveSocket::setWebSocketUrl(const QUrl &url)
{
    webSocketUrlOverride_ = url;
}

QUrl LiveSocket::webSocketUrl() const
{
    return webSocketUrlOverride_.isValid() ? webSocketUrlOverride_ : (api_ ? webSocketEndpoint(api_->baseUrl()) : QUrl());
}

void LiveSocket::setReconnectPolicy(int initialDelayMs, int maxDelayMs)
{
    initialDelayMs_ = std::max(1, initialDelayMs);
    maxDelayMs_ = std::max(initialDelayMs_, maxDelayMs);
    nextDelayMs_ = initialDelayMs_;
}

void LiveSocket::setKeepaliveInterval(int milliseconds)
{
    keepaliveMs_ = std::max(1, milliseconds);
    keepaliveTimer_.setInterval(keepaliveMs_);
}

QString LiveSocket::origin() const
{
    return api_ ? serializedOrigin(api_->baseUrl()) : QString();
}

bool LiveSocket::isConnected() const
{
    return socket_ != nullptr && socket_->state() == QAbstractSocket::ConnectedState;
}

bool LiveSocket::send(const QJsonObject &message)
{
    if (!isConnected()) return false;
    const QByteArray payload = QJsonDocument(message).toJson(QJsonDocument::Compact);
    return socket_->sendTextMessage(QString::fromUtf8(payload)) == payload.size();
}

void LiveSocket::start()
{
    if (running_) return;
    running_ = true;
    nextDelayMs_ = initialDelayMs_;
    connectNow();
}

void LiveSocket::stop()
{
    running_ = false;
    ++generation_;
    ticketPending_ = false;
    reconnectTimer_.stop();
    keepaliveTimer_.stop();
    clearSocket();
}

void LiveSocket::reconnectNow()
{
    if (!running_) return;
    const bool wasConnected = isConnected();
    clearSocket();
    reconnectTimer_.stop();
    keepaliveTimer_.stop();
    if (wasConnected) emit disconnected();
    connectNow();
}

void LiveSocket::connectNow()
{
    if (!running_ || isConnected() || ticketPending_) return;
    requestTicket();
}

void LiveSocket::requestTicket()
{
    if (!running_ || api_ == nullptr) return;
    const QString origin = this->origin();
    if (origin.isEmpty()) {
        lastError_ = QStringLiteral("The server address has no HTTP origin.");
        emit errorOccurred(lastError_);
        scheduleReconnect();
        return;
    }
    ticketPending_ = true;
    const int ticketGeneration = generation_;
    QList<QPair<QByteArray, QByteArray>> headers{{QByteArrayLiteral("Origin"), origin.toUtf8()}};
    // The API client can outlive the socket.
    QPointer<LiveSocket> self(this);
    api_->postJson(QStringLiteral("/api/ws/tickets"), QJsonObject{}, headers,
                   [this, self, ticketGeneration](const ApiResponse &response) {
        if (!self) return;
        ticketPending_ = false;
        if (!running_ || ticketGeneration != generation_) return;
        if (!response.ok) {
            QString message = response.error;
            if (message.isEmpty()) message = response.oauthErrorDescription();
            if (message.isEmpty()) message = response.oauthError();
            if (message.isEmpty()) message = QStringLiteral("Could not get a WebSocket ticket (%1).").arg(response.status);
            lastError_ = message;
            emit errorOccurred(message);
            scheduleReconnect();
            return;
        }
        const QJsonObject data = response.json.object().value(QStringLiteral("data")).toObject();
        const QString ticket = data.value(QStringLiteral("ticket")).toString();
        static const QRegularExpression ticketPattern(QStringLiteral("^[0-9a-f]{64}$"));
        const QDateTime expiresAt = QDateTime::fromString(data.value(QStringLiteral("expiresAt")).toString(), Qt::ISODate);
        if (!ticketPattern.match(ticket).hasMatch() || !expiresAt.isValid()) {
            lastError_ = QStringLiteral("The server answered with an invalid WebSocket ticket.");
            emit errorOccurred(lastError_);
            scheduleReconnect();
            return;
        }
        openSocket(ticket);
    });
}

void LiveSocket::openSocket(const QString &ticket)
{
    clearSocket();
    const QUrl endpoint = webSocketUrl();
    if (!endpoint.isValid() || endpoint.isEmpty()) {
        lastError_ = QStringLiteral("The WebSocket address is not configured.");
        emit errorOccurred(lastError_);
        scheduleReconnect();
        return;
    }
    QUrl url = endpoint;
    QUrlQuery query(url);
    query.removeAllQueryItems(QStringLiteral("ticket"));
    query.addQueryItem(QStringLiteral("ticket"), ticket);
    url.setQuery(query);

    socket_ = new QWebSocket(origin(), QWebSocketProtocol::VersionLatest, this);
    socket_->setMaxAllowedIncomingMessageSize(16 * 1024 * 1024);
    connect(socket_, &QWebSocket::connected, this, &LiveSocket::handleSocketConnected);
    connect(socket_, &QWebSocket::disconnected, this, &LiveSocket::handleSocketDisconnected);
    connect(socket_, &QWebSocket::errorOccurred, this, [this](QAbstractSocket::SocketError) { handleSocketError(); });
    connect(socket_, &QWebSocket::textMessageReceived, this, [this](const QString &text) {
        if (text.toUtf8().size() > 16 * 1024 * 1024) return;
        QJsonParseError parseError{};
        const QJsonDocument document = QJsonDocument::fromJson(text.toUtf8(), &parseError);
        if (parseError.error != QJsonParseError::NoError || !document.isObject()) return;
        emit messageReceived(document.object());
    });
    socket_->open(QNetworkRequest(url));
}

void LiveSocket::handleSocketConnected()
{
    if (sender() != socket_ || !running_) return;
    nextDelayMs_ = initialDelayMs_;
    keepaliveTimer_.start();
    emit connected();
}

void LiveSocket::handleSocketDisconnected()
{
    if (sender() != socket_) return;
    keepaliveTimer_.stop();
    socket_->deleteLater();
    socket_ = nullptr;
    emit disconnected();
    scheduleReconnect();
}

void LiveSocket::handleSocketError()
{
    if (sender() != socket_) return;
    lastError_ = socket_->errorString();
    emit errorOccurred(lastError_);
    if (socket_->state() != QAbstractSocket::ConnectedState) {
        keepaliveTimer_.stop();
        socket_->disconnect(this);
        socket_->deleteLater();
        socket_ = nullptr;
        scheduleReconnect();
    }
}

void LiveSocket::scheduleReconnect()
{
    if (!running_ || reconnectTimer_.isActive()) return;
    const int delay = nextDelayMs_;
    nextDelayMs_ = std::min(maxDelayMs_, nextDelayMs_ * 2);
    reconnectTimer_.start(delay);
}

void LiveSocket::clearSocket()
{
    if (socket_ == nullptr) return;
    QWebSocket *socket = socket_;
    socket_ = nullptr;
    socket->disconnect(this);
    socket->abort();
    socket->deleteLater();
}

} // namespace baander::core
