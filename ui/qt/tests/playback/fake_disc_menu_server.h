#pragma once

#include "core/live_socket.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QHash>
#include <QHostAddress>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QList>
#include <QMap>
#include <QSet>
#include <QString>
#include <QUrl>
#include <QUrlQuery>
#include <QWebSocket>
#include <QWebSocketServer>

/** In-process Bånder stand-in for one member's live socket and disc menu session routes. */
class FakeDiscMenuServer : public QObject
{
public:
    struct RequestRecord
    {
        QByteArray method;
        QByteArray path;
        QByteArray target;
        QJsonObject body;
    };

    explicit FakeDiscMenuServer(QObject *parent = nullptr)
        : QObject(parent)
        , http_(this)
        , ws_(QStringLiteral("fake-disc-menu-ws"), QWebSocketServer::NonSecureMode, this)
    {
        expectedOrigin_ = baander::core::serializedOrigin(http_.baseUrl());
        if (!ws_.listen(QHostAddress::LocalHost, 0)) {
            qFatal("Could not listen for WebSocket connections in the disc menu test server.");
        }
        connect(&ws_, &QWebSocketServer::newConnection, this, [this] {
            while (QWebSocket *socket = ws_.nextPendingConnection()) acceptSocket(socket);
        });
        http_.setHandler([this](const LocalHttpServer::Request &request) { return handleHttp(request); });
    }

    ~FakeDiscMenuServer() override
    {
        for (QWebSocket *socket : sockets_) {
            if (socket == nullptr) continue;
            socket->disconnect(this);
            socket->abort();
            delete socket;
        }
        sockets_.clear();
    }

    QUrl baseUrl() const { return http_.baseUrl(); }
    QUrl webSocketUrl() const
    {
        return QUrl(QStringLiteral("ws://127.0.0.1:%1/api/ws").arg(ws_.serverPort()));
    }
    QString expectedOrigin() const { return expectedOrigin_; }

    QList<RequestRecord> creates;
    QList<RequestRecord> shows;
    QList<RequestRecord> inputs;
    QList<RequestRecord> deletes;
    QList<RequestRecord> overlayRequests;
    QList<RequestRecord> presentationRequests;
    QList<RequestRecord> tickets;
    QList<QJsonObject> watchMessages;
    QList<QJsonObject> unwatchMessages;
    QSet<QWebSocket *> watching;

    QJsonObject currentSession;
    QMap<int, QByteArray> overlayBytes;
    QMap<int, QByteArray> actionBytes;
    QMap<int, QByteArray> presentationBytes;
    bool rejectWatch = false;
    int createStatus = 201;
    QJsonObject createError;
    bool sessionGone = false;

    void setSession(const QJsonObject &session) { currentSession = session; }

    void pushSession(const QJsonObject &session)
    {
        currentSession = session;
        const QJsonObject frame{{QStringLiteral("type"), QStringLiteral("disc_menu.state")},
                                {QStringLiteral("data"), session}};
        for (QWebSocket *socket : watching) sendJson(socket, frame);
    }

    void sendWatchRefused(const QString &sessionId)
    {
        for (QWebSocket *socket : sockets_) {
            sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("disc_menu.watch_refused")},
                                         {QStringLiteral("sessionId"), sessionId}});
        }
    }

private:
    static QString queryValue(const QByteArray &target, const QString &key)
    {
        const QUrl url(QStringLiteral("http://localhost") + QString::fromUtf8(target));
        return QUrlQuery(url).queryItemValue(key);
    }

    LocalHttpServer::Response response(int status, const QJsonObject &object) const
    {
        return LocalHttpServer::Response{
            status,
            {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
            QJsonDocument(object).toJson(QJsonDocument::Compact),
        };
    }

    LocalHttpServer::Response jsonData(int status, const QJsonObject &data) const
    {
        return response(status, QJsonObject{{QStringLiteral("data"), data}});
    }

    LocalHttpServer::Response bytes(const QByteArray &body, const QByteArray &contentType, int status = 200) const
    {
        return LocalHttpServer::Response{
            status,
            {{QByteArrayLiteral("Content-Type"), contentType}},
            body,
        };
    }

    LocalHttpServer::Response handleHttp(const LocalHttpServer::Request &request)
    {
        const QString path = QString::fromUtf8(request.path);
        const QString method = QString::fromUtf8(request.method);
        const QJsonObject body = QJsonDocument::fromJson(request.body).object();

        if (path == QStringLiteral("/api/ws/tickets") && method == QStringLiteral("POST")) {
            const QByteArray origin = request.headers.value(QByteArrayLiteral("origin"));
            if (QString::fromUtf8(origin) != expectedOrigin_) return response(403, QJsonObject{});
            const QString ticket = QStringLiteral("%1").arg(++ticketCounter_, 64, 16, QLatin1Char('0'));
            pendingTickets_.insert(ticket);
            tickets.append(RequestRecord{request.method, request.path, request.target, body});
            return response(200, QJsonObject{{QStringLiteral("data"), QJsonObject{
                {QStringLiteral("ticket"), ticket},
                {QStringLiteral("expiresAt"), QDateTime::currentDateTimeUtc().addSecs(30).toString(Qt::ISODate)},
            }}});
        }

        if (path == QStringLiteral("/api/disc-menus") && method == QStringLiteral("POST")) {
            creates.append(RequestRecord{request.method, request.path, request.target, body});
            if (createStatus >= 400) return response(createStatus, createError);
            if (currentSession.isEmpty()) {
                currentSession = QJsonObject{
                    {QStringLiteral("id"), QStringLiteral("0190a4e2-7c1d-7000-8000-00000000d15c")},
                    {QStringLiteral("status"), QStringLiteral("preparing")},
                    {QStringLiteral("revision"), 1},
                    {QStringLiteral("presentations"), QJsonArray{}},
                    {QStringLiteral("overlay"), QJsonValue::Null},
                    {QStringLiteral("title"), QJsonValue::Null},
                    {QStringLiteral("error"), QJsonValue::Null},
                };
            }
            return jsonData(createStatus, currentSession);
        }

        const QString menuPrefix = QStringLiteral("/api/disc-menus/");
        if (path.startsWith(menuPrefix)) {
            const QString rest = path.mid(menuPrefix.size());
            const QStringList parts = rest.split(QLatin1Char('/'));
            const QString id = parts.value(0);
            if (!currentSession.isEmpty() && currentSession.value(QStringLiteral("id")).toString() != id) {
                return response(404, QJsonObject{{QStringLiteral("error"), QJsonObject{{QStringLiteral("message"), QStringLiteral("Disc menu session not found.")}}}});
            }
            if (method == QStringLiteral("DELETE") && parts.size() == 1) {
                deletes.append(RequestRecord{request.method, request.path, request.target, body});
                return LocalHttpServer::Response{204, {}, {}};
            }
            if (method == QStringLiteral("GET") && parts.size() == 1) {
                shows.append(RequestRecord{request.method, request.path, request.target, body});
                if (sessionGone) {
                    return response(404, QJsonObject{{QStringLiteral("error"), QJsonObject{{QStringLiteral("message"), QStringLiteral("Disc menu session not found.")}}}});
                }
                return jsonData(200, currentSession);
            }
            if (method == QStringLiteral("POST") && parts.size() == 2 && parts.value(1) == QStringLiteral("input")) {
                inputs.append(RequestRecord{request.method, request.path, request.target, body});
                return jsonData(202, currentSession);
            }
            if (method == QStringLiteral("GET") && parts.size() == 3 && parts.value(1) == QStringLiteral("overlays")) {
                overlayRequests.append(RequestRecord{request.method, request.path, request.target, body});
                const int revision = parts.value(2).toInt();
                if (!overlayBytes.contains(revision)) return response(404, QJsonObject{});
                return bytes(overlayBytes.value(revision), QByteArrayLiteral("image/png"));
            }
            if (method == QStringLiteral("GET") && parts.size() == 4 && parts.value(1) == QStringLiteral("overlays")
                && parts.value(3) == QStringLiteral("action")) {
                overlayRequests.append(RequestRecord{request.method, request.path, request.target, body});
                const int revision = parts.value(2).toInt();
                if (!actionBytes.contains(revision)) return response(404, QJsonObject{});
                return bytes(actionBytes.value(revision), QByteArrayLiteral("image/png"));
            }
            if (method == QStringLiteral("GET") && parts.size() == 3 && parts.value(1) == QStringLiteral("presentations")) {
                presentationRequests.append(RequestRecord{request.method, request.path, request.target, body});
                const int sequence = parts.value(2).toInt();
                if (!presentationBytes.contains(sequence)) return response(404, QJsonObject{});
                return bytes(presentationBytes.value(sequence), QByteArrayLiteral("video/mp4"));
            }
        }

        return response(404, QJsonObject{{QStringLiteral("error"), QJsonObject{{QStringLiteral("message"), QStringLiteral("Not found.")}}}});
    }

    void acceptSocket(QWebSocket *socket)
    {
        const QUrl url = socket->requestUrl();
        const QString ticket = QUrlQuery(url).queryItemValue(QStringLiteral("ticket"));
        const QString origin = socket->origin();
        const QString originQuery = QUrlQuery(url).queryItemValue(QStringLiteral("origin"));
        Q_UNUSED(originQuery);
        if (!pendingTickets_.remove(ticket) || origin != expectedOrigin_) {
            socket->close(QWebSocketProtocol::CloseCodePolicyViolated, QStringLiteral("refused"));
            socket->deleteLater();
            return;
        }
        sockets_.append(socket);
        connect(socket, &QWebSocket::textMessageReceived, this, [this, socket](const QString &text) {
            handleSocketMessage(socket, QJsonDocument::fromJson(text.toUtf8()).object());
        });
        connect(socket, &QWebSocket::disconnected, this, [this, socket] {
            sockets_.removeAll(socket);
            watching.remove(socket);
            socket->deleteLater();
        });
        sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("connected")}});
    }

    void handleSocketMessage(QWebSocket *socket, const QJsonObject &message)
    {
        const QString type = message.value(QStringLiteral("type")).toString();
        if (type == QStringLiteral("ping")) {
            sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("pong")}});
            return;
        }
        if (type == QStringLiteral("disc_menu.watch")) {
            watchMessages.append(message);
            if (rejectWatch) {
                sendJson(socket, QJsonObject{
                    {QStringLiteral("type"), QStringLiteral("disc_menu.watch_refused")},
                    {QStringLiteral("sessionId"), message.value(QStringLiteral("sessionId"))},
                });
                return;
            }
            if (!currentSession.isEmpty()
                && message.value(QStringLiteral("sessionId")).toString()
                       == currentSession.value(QStringLiteral("id")).toString()) {
                watching.insert(socket);
                sendJson(socket, QJsonObject{
                    {QStringLiteral("type"), QStringLiteral("disc_menu.state")},
                    {QStringLiteral("data"), currentSession},
                });
            } else {
                sendJson(socket, QJsonObject{
                    {QStringLiteral("type"), QStringLiteral("disc_menu.watch_refused")},
                    {QStringLiteral("sessionId"), message.value(QStringLiteral("sessionId"))},
                });
            }
            return;
        }
        if (type == QStringLiteral("disc_menu.unwatch")) {
            unwatchMessages.append(message);
            watching.remove(socket);
        }
    }

    void sendJson(QWebSocket *socket, const QJsonObject &object)
    {
        if (socket != nullptr && socket->state() == QAbstractSocket::ConnectedState) {
            socket->sendTextMessage(QString::fromUtf8(QJsonDocument(object).toJson(QJsonDocument::Compact)));
        }
    }

    LocalHttpServer http_;
    QWebSocketServer ws_;
    QList<QWebSocket *> sockets_;
    QSet<QString> pendingTickets_;
    QString expectedOrigin_;
    quint64 ticketCounter_ = 0;
};
