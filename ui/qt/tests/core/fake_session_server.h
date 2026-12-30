#pragma once

#include "core/live_socket.h"

#include "local_http_server.h"

#include <QCryptographicHash>
#include <QDateTime>
#include <QHash>
#include <QHostAddress>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QList>
#include <QMap>
#include <QStringList>
#include <QUuid>
#include <QUrlQuery>
#include <QWebSocket>
#include <QWebSocketServer>

/** In-process Bånder stand-in for one box with several signed-in members. */
class FakeSessionServer : public QObject
{
public:
    struct Incarnation
    {
        QString destinationId;
        QString endpointId;
        QString name;
        QString kind;
        QStringList capabilities;
        QString pageId;
        QString incarnationId;
        QString capability;
        int epoch = 0;
        bool available = false;
        bool retired = false;
        QString observedState = QStringLiteral("stopped");
        double position = 0;
    };

    struct MemberState
    {
        QString memberId;
        QString token;
        QMap<QString, QString> devices;
        QHash<QString, Incarnation> endpoints; // endpointId -> latest incarnation
        QString activeIncarnationId;
        QString selectedDestinationId;
        int revision = 0;
        QString desiredState = QStringLiteral("stopped");
        QString observedState = QStringLiteral("stopped");
        QJsonValue media = QJsonValue::Null;
        QJsonArray queue;
        int currentTrackIndex = 0;
        double position = 0;
        bool hasTransfer = false;
        QJsonObject transfer;
        QString transferRequestId;
        QString transferAttemptId;
        QJsonObject lastTransferResult;
        QList<QJsonObject> commands;
        QHash<QString, QString> commandTypes;
        QHash<QString, QString> requestOutcomes;
        QList<QWebSocket *> sockets;
    };

    struct Registration
    {
        QString memberId;
        QString deviceId;
        QString endpointId;
        QString name;
        QString kind;
        QStringList capabilities;
        QString pageId;
        QString incarnationId;
        int epoch = 0;
        int seq = 0;
    };

    struct AckRecord
    {
        QString memberId;
        QJsonObject ack;
        QString type;
        int seq = 0;
    };

    struct CommandRecord
    {
        QString memberId;
        QString type;
        QString incarnationId;
        int epoch = 0;
        int revision = 0;
        int seq = 0;
    };

    struct CloseRecord
    {
        QString memberId;
        QJsonObject body;
        QString capability;
        int seq = 0;
    };

    struct TicketRecord
    {
        QString memberId;
        QString origin;
        bool hasDpop = false;
        int seq = 0;
    };

    struct HandshakeRecord
    {
        QString memberId;
        QString origin;
        int seq = 0;
    };

    struct ReportRecord
    {
        QString memberId;
        QString path;
        QJsonObject body;
        int seq = 0;
    };

    struct ControlRecord
    {
        QString memberId;
        QString action;
        QString requestId;
        int seq = 0;
    };

    explicit FakeSessionServer(const QHash<QString, QString> &memberTokens, QObject *parent = nullptr)
        : QObject(parent)
        , http_(this)
        , ws_(QStringLiteral("fake-baander-ws"), QWebSocketServer::NonSecureMode, this)
    {
        for (auto it = memberTokens.begin(); it != memberTokens.end(); ++it) {
            MemberState state;
            state.memberId = it.key();
            state.token = it.value();
            members_.insert(it.key(), state);
            tokenToMember_.insert(it.value(), it.key());
        }
        expectedOrigin_ = baander::core::serializedOrigin(http_.baseUrl());
        if (!ws_.listen(QHostAddress::LocalHost, 0)) {
            qFatal("Could not listen for WebSocket connections in the test server.");
        }
        connect(&ws_, &QWebSocketServer::newConnection, this, [this] {
            while (QWebSocket *socket = ws_.nextPendingConnection()) acceptSocket(socket);
        });
        http_.setHandler([this](const LocalHttpServer::Request &request) { return handleHttp(request); });
    }

    ~FakeSessionServer() override
    {
        for (MemberState &state : members_) {
            const QList<QWebSocket *> sockets = state.sockets;
            state.sockets.clear();
            for (QWebSocket *socket : sockets) {
                if (socket == nullptr) continue;
                socket->disconnect(this);
                socket->abort();
                delete socket;
            }
        }
        bindings_.clear();
    }

    QUrl baseUrl() const { return http_.baseUrl(); }
    QUrl webSocketUrl() const
    {
        QUrl url(QStringLiteral("ws://127.0.0.1:%1/api/ws").arg(ws_.serverPort()));
        return url;
    }
    QString expectedOrigin() const { return expectedOrigin_; }

    QList<Registration> registrations;
    QList<AckRecord> acks;
    QList<CommandRecord> commandsSent;
    QList<CloseRecord> closeReports;
    QList<TicketRecord> tickets;
    QList<HandshakeRecord> handshakes;
    QList<ReportRecord> reports;
    QList<ControlRecord> controls;
    QStringList eventLog;
    /** Handles test routes the built-in fake does not know; return status 0 to fall through. */
    std::function<LocalHttpServer::Response(const LocalHttpServer::Request &)> extraHandler;

    void addMember(const QString &memberId, const QString &token)
    {
        MemberState state;
        state.memberId = memberId;
        state.token = token;
        members_.insert(memberId, state);
        tokenToMember_.insert(token, memberId);
    }

    MemberState &member(const QString &memberId) { return members_[memberId]; }

    Incarnation latestEndpoint(const QString &memberId) const
    {
        const MemberState &state = members_[memberId];
        Incarnation latest;
        for (const Incarnation &incarnation : state.endpoints) {
            if (incarnation.epoch >= latest.epoch) latest = incarnation;
        }
        return latest;
    }

    QWebSocket *latestSocket(const QString &memberId) const
    {
        const QList<QWebSocket *> sockets = members_[memberId].sockets;
        return sockets.isEmpty() ? nullptr : sockets.last();
    }

    void dropSocket(const QString &memberId)
    {
        const QList<QWebSocket *> sockets = members_[memberId].sockets;
        for (QWebSocket *socket : sockets) {
            if (socket != nullptr) socket->close(QWebSocketProtocol::CloseCodeGoingAway, QStringLiteral("dropped"));
        }
    }

    void setPlaying(const QString &memberId, const QJsonObject &media, double position = 0.0)
    {
        MemberState &state = member(memberId);
        const Incarnation endpoint = latestEndpoint(memberId);
        state.media = media;
        state.queue = QJsonArray{media.value(QStringLiteral("publicId")).toString()};
        state.currentTrackIndex = 0;
        state.position = position;
        state.desiredState = QStringLiteral("playing");
        state.observedState = QStringLiteral("playing");
        state.activeIncarnationId = endpoint.incarnationId;
        state.selectedDestinationId = endpoint.destinationId;
        endpointById(memberId, endpoint.endpointId).observedState = QStringLiteral("playing");
        endpointById(memberId, endpoint.endpointId).position = position;
        ++state.revision;
        pushSnapshot(memberId);
    }

    /** The TV loses power: its sockets vanish without close reports and its open transfers fail. */
    void simulatePowerLoss()
    {
        for (auto it = members_.begin(); it != members_.end(); ++it) {
            MemberState &state = it.value();
            const QList<QWebSocket *> sockets = state.sockets;
            state.sockets.clear();
            for (QWebSocket *socket : sockets) {
                if (socket == nullptr) continue;
                bindings_.remove(socket);
                socket->disconnect(this);
                socket->abort();
                socket->deleteLater();
            }
            for (auto &endpoint : state.endpoints) {
                endpoint.available = false;
                endpoint.retired = true;
            }
            state.endpoints.clear();
            if (state.hasTransfer) {
                state.hasTransfer = false;
                state.transfer = QJsonObject();
                state.lastTransferResult = QJsonObject{
                    {QStringLiteral("requestId"), state.transferRequestId},
                    {QStringLiteral("attemptId"), state.transferAttemptId},
                    {QStringLiteral("state"), QStringLiteral("failed")},
                    {QStringLiteral("rejectionReason"), QJsonValue::Null},
                };
                state.transferRequestId.clear();
                state.transferAttemptId.clear();
            }
            state.commands.clear();
            state.activeIncarnationId.clear();
            state.selectedDestinationId.clear();
            state.desiredState = QStringLiteral("paused");
            state.observedState = QStringLiteral("paused");
            ++state.revision;
        }
        eventLog.append(QStringLiteral("powerloss"));
    }

    void setEndpointObservation(const QString &memberId, const QString &incarnationId,
                                const QString &observedState, double position)
    {
        MemberState &state = member(memberId);
        for (auto &endpoint : state.endpoints) {
            if (endpoint.incarnationId == incarnationId) {
                endpoint.observedState = observedState;
                endpoint.position = position;
            }
        }
    }

    void sendTransferPrepare(const QString &memberId, const QJsonObject &media, double position = 0.0)
    {
        MemberState &state = member(memberId);
        const Incarnation target = latestEndpoint(memberId);
        const QString attemptId = uuid();
        const QString requestId = uuid();
        state.media = media;
        state.queue = QJsonArray{media.value(QStringLiteral("publicId")).toString()};
        state.currentTrackIndex = 0;
        state.desiredState = QStringLiteral("playing");
        state.observedState = QStringLiteral("paused");
        state.position = position;
        state.hasTransfer = true;
        state.transferRequestId = requestId;
        state.transferAttemptId = attemptId;
        state.transfer = QJsonObject{
            {QStringLiteral("attemptId"), attemptId},
            {QStringLiteral("state"), QStringLiteral("preparing")},
            {QStringLiteral("sourceIncarnationId"), QJsonValue::Null},
            {QStringLiteral("targetIncarnationId"), target.incarnationId},
            {QStringLiteral("position"), position},
            {QStringLiteral("desiredState"), QStringLiteral("playing")},
        };
        ++state.revision;
        QJsonObject command{
            {QStringLiteral("id"), uuid()},
            {QStringLiteral("attemptId"), attemptId},
            {QStringLiteral("revision"), state.revision},
            {QStringLiteral("incarnationId"), target.incarnationId},
            {QStringLiteral("epoch"), target.epoch},
            {QStringLiteral("type"), QStringLiteral("prepare")},
            {QStringLiteral("payload"), QJsonObject{
                {QStringLiteral("media"), media},
                {QStringLiteral("queue"), state.queue},
                {QStringLiteral("currentTrackIndex"), state.currentTrackIndex},
                {QStringLiteral("position"), position},
                {QStringLiteral("desiredState"), QStringLiteral("playing")},
                {QStringLiteral("subtitleRendererSupported"), true},
            }},
            {QStringLiteral("expiresAt"), QDateTime::currentDateTimeUtc().addSecs(120).toString(Qt::ISODateWithMs)},
        };
        state.commands.append(command);
        state.commandTypes.insert(command.value(QStringLiteral("id")).toString(), QStringLiteral("prepare"));
        commandsSent.append(CommandRecord{memberId, QStringLiteral("prepare"), target.incarnationId,
                                          target.epoch, state.revision, nextSeq()});
        sendToTarget(memberId, target.incarnationId, command);
    }

    QJsonObject snapshotForTest(const QString &memberId) const
    {
        return buildSnapshot(members_[memberId], QString(), QJsonObject());
    }

private:
    int nextSeq() { return ++_seq; }

    static QString uuid()
    {
        return QUuid::createUuid().toString(QUuid::WithoutBraces);
    }

    LocalHttpServer::Response response(int status, const QJsonObject &object) const
    {
        return LocalHttpServer::Response{
            status,
            {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
            QJsonDocument(object).toJson(QJsonDocument::Compact),
        };
    }

    LocalHttpServer::Response errorResponse(int status, const QString &error) const
    {
        return response(status, QJsonObject{{QStringLiteral("error"), error}});
    }

    static QByteArray header(const LocalHttpServer::Request &request, const char *name)
    {
        return request.headers.value(QByteArray(name));
    }

    QString memberFromAuth(const LocalHttpServer::Request &request) const
    {
        const QByteArray auth = header(request, "authorization");
        if (!auth.startsWith("DPoP ")) return {};
        const QString token = QString::fromUtf8(auth.mid(5));
        return tokenToMember_.value(token);
    }

    LocalHttpServer::Response handleHttp(const LocalHttpServer::Request &request)
    {
        if (extraHandler) {
            const LocalHttpServer::Response extra = extraHandler(request);
            if (extra.status != 0) return extra;
        }
        if (request.path == "/api/ws/tickets") {
            const QString memberId = memberFromAuth(request);
            if (memberId.isEmpty()) return errorResponse(401, QStringLiteral("unauthorized"));
            const QString origin = QString::fromUtf8(header(request, "origin"));
            if (origin != expectedOrigin_) return errorResponse(403, QStringLiteral("origin"));
            const QString ticket = QStringLiteral("%1").arg(++ticketCounter_, 64, 16, QLatin1Char('0'));
            ticketToMember_.insert(ticket, memberId);
            tickets.append(TicketRecord{memberId, origin, !header(request, "dpop").isEmpty(), nextSeq()});
            return response(200, QJsonObject{{QStringLiteral("data"), QJsonObject{
                {QStringLiteral("ticket"), ticket},
                {QStringLiteral("expiresAt"), QDateTime::currentDateTimeUtc().addSecs(30).toString(Qt::ISODate)},
            }}});
        }
        if (request.path == "/api/devices") {
            const QString memberId = memberFromAuth(request);
            if (memberId.isEmpty()) return errorResponse(401, QStringLiteral("unauthorized"));
            const QJsonObject body = QJsonDocument::fromJson(request.body).object();
            const QString deviceId = body.value(QStringLiteral("deviceId")).toString();
            if (deviceId.isEmpty()) return errorResponse(422, QStringLiteral("deviceId"));
            QMap<QString, QString> &devices = members_[memberId].devices;
            if (!devices.contains(deviceId)) devices.insert(deviceId, body.value(QStringLiteral("name")).toString());
            return response(200, QJsonObject{{QStringLiteral("data"), QJsonObject{
                {QStringLiteral("message"), QStringLiteral("Device registered.")},
            }}});
        }
        if (request.path == "/api/session/close") {
            const QString memberId = memberFromAuth(request);
            if (memberId.isEmpty()) return errorResponse(401, QStringLiteral("unauthorized"));
            const QString capability = QString::fromUtf8(header(request, "x-baander-playback-endpoint"));
            const QJsonObject body = QJsonDocument::fromJson(request.body).object();
            const QString incarnationId = body.value(QStringLiteral("incarnationId")).toString();
            MemberState &state = members_[memberId];
            Incarnation *target = nullptr;
            for (auto &endpoint : state.endpoints) {
                if (endpoint.capability == capability && !capability.isEmpty()) target = &endpoint;
            }
            if (target == nullptr || target->incarnationId != incarnationId) {
                return errorResponse(409, QStringLiteral("Endpoint authority is invalid."));
            }
            closeReports.append(CloseRecord{memberId, body, capability, nextSeq()});
            eventLog.append(QStringLiteral("close:%1").arg(memberId));
            const QJsonObject checkpoint = body.value(QStringLiteral("checkpoint")).toObject();
            const double position = checkpoint.value(QStringLiteral("position")).toDouble(state.position);
            target->available = false;
            target->retired = true;
            target->observedState = QStringLiteral("stopped");
            target->position = position;
            if (state.activeIncarnationId == incarnationId) {
                state.activeIncarnationId.clear();
                state.selectedDestinationId.clear();
                state.observedState = QStringLiteral("paused");
                state.desiredState = QStringLiteral("paused");
                state.position = position;
                ++state.revision;
            }
            if (state.hasTransfer) {
                state.hasTransfer = false;
                state.lastTransferResult = QJsonObject{{QStringLiteral("state"), QStringLiteral("failed")}};
            }
            return response(200, QJsonObject{{QStringLiteral("data"), buildSnapshot(state, QString(), QJsonObject())}});
        }
        if (request.path.startsWith(QByteArrayLiteral("/api/test/reports"))) {
            const QString memberId = memberFromAuth(request);
            if (memberId.isEmpty()) return errorResponse(401, QStringLiteral("unauthorized"));
            const QJsonObject body = QJsonDocument::fromJson(request.body).object();
            reports.append(ReportRecord{memberId, request.path, body, nextSeq()});
            eventLog.append(QStringLiteral("report:%1").arg(body.value(QStringLiteral("reportedAt")).toString()));
            return response(200, QJsonObject{{QStringLiteral("data"), QJsonObject{{QStringLiteral("ok"), true}}}});
        }
        return errorResponse(404, QStringLiteral("not found"));
    }

    Incarnation &endpointById(const QString &memberId, const QString &endpointId)
    {
        return members_[memberId].endpoints[endpointId];
    }

    void acceptSocket(QWebSocket *socket)
    {
        const QUrl url = socket->requestUrl();
        const QUrlQuery query(url);
        const QString ticket = query.queryItemValue(QStringLiteral("ticket"));
        const QString memberId = ticketToMember_.take(ticket);
        const QString origin = socket->origin();
        if (memberId.isEmpty() || origin != expectedOrigin_) {
            socket->close(QWebSocketProtocol::CloseCodePolicyViolated, QStringLiteral("refused"));
            socket->deleteLater();
            return;
        }
        HandshakeRecord handshake{memberId, origin, nextSeq()};
        handshakes.append(handshake);
        MemberState &state = members_[memberId];
        state.sockets.append(socket);
        connect(socket, &QWebSocket::textMessageReceived, this, [this, socket, memberId](const QString &text) {
            const QJsonObject message = QJsonDocument::fromJson(text.toUtf8()).object();
            handleSocketMessage(socket, memberId, message);
        });
        connect(socket, &QWebSocket::disconnected, this, [this, socket, memberId] {
            members_[memberId].sockets.removeAll(socket);
            bindings_.remove(socket);
            socket->deleteLater();
        });
        socket->sendTextMessage(QStringLiteral("{\"type\":\"connected\"}"));
    }

    void sendJson(QWebSocket *socket, const QJsonObject &object)
    {
        if (socket != nullptr && socket->state() == QAbstractSocket::ConnectedState) {
            socket->sendTextMessage(QString::fromUtf8(QJsonDocument(object).toJson(QJsonDocument::Compact)));
        }
    }

    void sendSnapshot(QWebSocket *socket, const QJsonObject &snapshot)
    {
        sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("session.snapshot")},
                                     {QStringLiteral("data"), snapshot}});
    }

    QJsonObject buildSnapshot(const MemberState &state, const QString &forIncarnation,
                              const QJsonObject &extra) const
    {
        QJsonArray destinations;
        QString activeDestinationId;
        for (const Incarnation &endpoint : state.endpoints) {
            destinations.append(QJsonObject{
                {QStringLiteral("destinationId"), endpoint.destinationId},
                {QStringLiteral("name"), endpoint.name},
                {QStringLiteral("kind"), endpoint.kind},
                {QStringLiteral("capabilities"), QJsonArray::fromStringList(endpoint.capabilities)},
                {QStringLiteral("incarnationId"), endpoint.incarnationId},
                {QStringLiteral("epoch"), endpoint.epoch},
                {QStringLiteral("observedState"), endpoint.observedState},
                {QStringLiteral("position"), endpoint.position},
                {QStringLiteral("observedVolume"), QJsonValue::Null},
                {QStringLiteral("available"), endpoint.available},
            });
            if (endpoint.incarnationId == state.activeIncarnationId) activeDestinationId = endpoint.destinationId;
        }
        QJsonArray commands;
        for (const QJsonObject &command : state.commands) {
            if (forIncarnation.isEmpty() || command.value(QStringLiteral("incarnationId")).toString() == forIncarnation) {
                commands.append(command);
            }
        }
        QJsonObject snapshot{
            {QStringLiteral("schemaVersion"), 1},
            {QStringLiteral("publicId"), QStringLiteral("session-%1").arg(state.memberId)},
            {QStringLiteral("revision"), state.revision},
            {QStringLiteral("viewing"), QJsonObject{{QStringLiteral("generation"), QJsonValue::Null},
                                                    {QStringLiteral("previousGeneration"), QJsonValue::Null},
                                                    {QStringLiteral("cancelled"), false}}},
            {QStringLiteral("media"), state.media},
            {QStringLiteral("queue"), state.queue},
            {QStringLiteral("currentTrackIndex"), state.currentTrackIndex},
            {QStringLiteral("position"), state.position},
            {QStringLiteral("playbackState"), state.desiredState},
            {QStringLiteral("desiredState"), state.desiredState},
            {QStringLiteral("observedState"), state.observedState},
            {QStringLiteral("selectedDestinationId"), state.selectedDestinationId.isEmpty() ? QJsonValue::Null : QJsonValue(state.selectedDestinationId)},
            {QStringLiteral("activeDestinationId"), activeDestinationId.isEmpty() ? QJsonValue::Null : QJsonValue(activeDestinationId)},
            {QStringLiteral("activeIncarnationId"), state.activeIncarnationId.isEmpty() ? QJsonValue::Null : QJsonValue(state.activeIncarnationId)},
            {QStringLiteral("transfer"), state.hasTransfer ? QJsonValue(state.transfer) : QJsonValue::Null},
            {QStringLiteral("destinations"), destinations},
            {QStringLiteral("commands"), commands},
        };
        for (auto it = extra.begin(); it != extra.end(); ++it) snapshot.insert(it.key(), it.value());
        return snapshot;
    }

    void pushSnapshot(const QString &memberId)
    {
        MemberState &state = member(memberId);
        for (auto it = bindings_.begin(); it != bindings_.end(); ++it) {
            if (it->memberId != memberId) continue;
            QJsonObject snapshot = buildSnapshot(state, it->incarnationId, QJsonObject());
            if (!it->requestResult.isEmpty()) snapshot.insert(QStringLiteral("requestResult"), it->requestResult);
            sendSnapshot(it.key(), snapshot);
        }
    }

    void sendToTarget(const QString &memberId, const QString &incarnationId, const QJsonObject &requestResult = {})
    {
        MemberState &state = member(memberId);
        for (auto it = bindings_.begin(); it != bindings_.end(); ++it) {
            if (it->memberId != memberId || it->incarnationId != incarnationId) continue;
            QJsonObject snapshot = buildSnapshot(state, incarnationId, QJsonObject());
            if (!requestResult.isEmpty()) snapshot.insert(QStringLiteral("requestResult"), requestResult);
            sendSnapshot(it.key(), snapshot);
        }
    }

    struct Binding
    {
        QString memberId;
        QString endpointId;
        QString incarnationId;
        QJsonObject requestResult;
    };

    void handleSocketMessage(QWebSocket *socket, const QString &memberId, const QJsonObject &message)
    {
        const QString type = message.value(QStringLiteral("type")).toString();
        MemberState &state = member(memberId);
        if (type == QStringLiteral("session.endpoint")) {
            const QString endpointId = message.value(QStringLiteral("endpointId")).toString();
            const QString deviceId = message.value(QStringLiteral("deviceId")).toString();
            if (!state.devices.contains(deviceId)) {
                sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("session.error")},
                                             {QStringLiteral("message"), QStringLiteral("Register this browser device first.")}});
                return;
            }
            Incarnation previous = state.endpoints.value(endpointId);
            Incarnation endpoint;
            endpoint.endpointId = endpointId;
            endpoint.destinationId = previous.destinationId.isEmpty() ? uuid() : previous.destinationId;
            endpoint.name = message.value(QStringLiteral("name")).toString(state.devices.value(deviceId));
            endpoint.kind = message.value(QStringLiteral("kind")).toString();
            endpoint.capabilities = message.value(QStringLiteral("capabilities")).toVariant().toStringList();
            endpoint.pageId = message.value(QStringLiteral("pageId")).toString();
            endpoint.incarnationId = uuid();
            endpoint.capability = uuid();
            endpoint.epoch = previous.epoch + 1;
            endpoint.available = true;
            endpoint.observedState = state.observedState;
            endpoint.position = state.position;
            if (previous.epoch > 0) {
                previous.available = false;
                previous.retired = true;
                state.endpoints.insert(previous.endpointId, previous);
                if (state.activeIncarnationId == previous.incarnationId) {
                    if (previous.pageId == endpoint.pageId) {
                        state.activeIncarnationId = endpoint.incarnationId;
                    } else {
                        state.activeIncarnationId.clear();
                        state.selectedDestinationId.clear();
                        state.desiredState = QStringLiteral("paused");
                        state.observedState = QStringLiteral("paused");
                        ++state.revision;
                    }
                }
            }
            state.endpoints.insert(endpointId, endpoint);
            bindings_[socket] = Binding{memberId, endpointId, endpoint.incarnationId, {}};
            registrations.append(Registration{memberId, deviceId, endpointId, endpoint.name, endpoint.kind,
                                               endpoint.capabilities, endpoint.pageId, endpoint.incarnationId,
                                               endpoint.epoch, nextSeq()});
            eventLog.append(QStringLiteral("register:%1:%2").arg(memberId).arg(endpoint.epoch));
            QJsonObject endpointJson{
                {QStringLiteral("destinationId"), endpoint.destinationId},
                {QStringLiteral("incarnationId"), endpoint.incarnationId},
                {QStringLiteral("epoch"), endpoint.epoch},
                {QStringLiteral("capability"), endpoint.capability},
            };
            QJsonObject snapshot = buildSnapshot(state, endpoint.incarnationId,
                                                 QJsonObject{{QStringLiteral("endpoint"), endpointJson}});
            sendSnapshot(socket, snapshot);
            return;
        }
        const Binding binding = bindings_.value(socket);
        if (binding.memberId.isEmpty()) return;
        if (type == QStringLiteral("session.ack")) {
            const QString commandId = message.value(QStringLiteral("commandId")).toString();
            const QString incarnationId = message.value(QStringLiteral("incarnationId")).toString();
            const int epoch = message.value(QStringLiteral("epoch")).toInt();
            const int revision = message.value(QStringLiteral("revision")).toInt();
            const QString outcome = message.value(QStringLiteral("outcome")).toString();
            const QString reason = message.value(QStringLiteral("rejectionReason")).toString();
            Incarnation *endpoint = nullptr;
            for (auto &candidate : state.endpoints) {
                if (candidate.incarnationId == incarnationId) endpoint = &candidate;
            }
            QJsonObject command;
            bool found = false;
            for (const QJsonObject &candidate : state.commands) {
                if (candidate.value(QStringLiteral("id")).toString() == commandId) {
                    command = candidate;
                    found = true;
                    break;
                }
            }
            if (endpoint == nullptr || !found || command.value(QStringLiteral("revision")).toInt() != revision
                || command.value(QStringLiteral("epoch")).toInt() != epoch || endpoint->epoch != epoch) {
                sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("session.error")},
                                             {QStringLiteral("message"), QStringLiteral("Stale command acknowledgement.")}});
                return;
            }
            state.commands.removeAll(command);
            const QString commandType = state.commandTypes.value(commandId);
            acks.append(AckRecord{memberId, message, commandType, nextSeq()});
            eventLog.append(QStringLiteral("ack:%1:%2:%3").arg(memberId, commandType, outcome));
            state.requestOutcomes.insert(commandId, outcome);
            if (commandType == QStringLiteral("stop") && outcome == QStringLiteral("stopped")) {
                state.observedState = QStringLiteral("stopped");
                state.desiredState = QStringLiteral("stopped");
                if (message.value(QStringLiteral("position")).isDouble()) {
                    state.position = message.value(QStringLiteral("position")).toDouble();
                }
                ++state.revision;
            } else if (commandType == QStringLiteral("prepare")) {
                const QString requestId = state.transferRequestId.isEmpty() ? commandId : state.transferRequestId;
                const QString attemptId = state.transferAttemptId.isEmpty()
                    ? command.value(QStringLiteral("attemptId")).toString() : state.transferAttemptId;
                state.hasTransfer = false;
                state.transfer = QJsonObject();
                state.transferRequestId.clear();
                state.transferAttemptId.clear();
                if (outcome == QStringLiteral("rejected")) {
                    state.lastTransferResult = QJsonObject{
                        {QStringLiteral("requestId"), requestId},
                        {QStringLiteral("attemptId"), attemptId},
                        {QStringLiteral("state"), QStringLiteral("failed")},
                        {QStringLiteral("rejectionReason"), reason},
                    };
                    state.desiredState = QStringLiteral("paused");
                    state.observedState = QStringLiteral("paused");
                    ++state.revision;
                } else {
                    Incarnation *target = findEndpoint(state, incarnationId);
                    state.lastTransferResult = QJsonObject{
                        {QStringLiteral("requestId"), requestId},
                        {QStringLiteral("attemptId"), attemptId},
                        {QStringLiteral("state"), QStringLiteral("committed")},
                        {QStringLiteral("rejectionReason"), QJsonValue::Null},
                    };
                    state.desiredState = QStringLiteral("playing");
                    state.observedState = QStringLiteral("playing");
                    if (target != nullptr) {
                        state.activeIncarnationId = target->incarnationId;
                        state.selectedDestinationId = target->destinationId;
                        target->observedState = state.observedState;
                        target->position = state.position;
                    }
                    ++state.revision;
                    if (target != nullptr) {
                        QJsonObject payload = command.value(QStringLiteral("payload")).toObject();
                        payload.insert(QStringLiteral("desiredState"), QStringLiteral("playing"));
                        const QJsonObject start{
                            {QStringLiteral("id"), uuid()},
                            {QStringLiteral("attemptId"), attemptId},
                            {QStringLiteral("revision"), state.revision},
                            {QStringLiteral("incarnationId"), target->incarnationId},
                            {QStringLiteral("epoch"), target->epoch},
                            {QStringLiteral("type"), QStringLiteral("start")},
                            {QStringLiteral("payload"), payload},
                            {QStringLiteral("expiresAt"), QDateTime::currentDateTimeUtc().addSecs(20).toString(Qt::ISODateWithMs)},
                        };
                        state.commands.append(start);
                        state.commandTypes.insert(start.value(QStringLiteral("id")).toString(), QStringLiteral("start"));
                        commandsSent.append(CommandRecord{memberId, QStringLiteral("start"), target->incarnationId,
                                                          target->epoch, state.revision, nextSeq()});
                    }
                }
            } else {
                ++state.revision;
            }
            bindings_[socket].requestResult = QJsonObject();
            sendSnapshot(socket, buildSnapshot(state, incarnationId, QJsonObject()));
            return;
        }
        if (type == QStringLiteral("session.observe")) {
            if (message.value(QStringLiteral("incarnationId")).toString() != binding.incarnationId) return;
            const QString observed = message.value(QStringLiteral("observedState")).toString();
            if (observed == QStringLiteral("playing") || observed == QStringLiteral("paused")
                || observed == QStringLiteral("stopped") || observed == QStringLiteral("unknown")) {
                state.observedState = observed;
            }
            if (message.value(QStringLiteral("position")).isDouble()) {
                state.position = message.value(QStringLiteral("position")).toDouble();
            }
            if (Incarnation *endpoint = findEndpoint(state, binding.incarnationId)) {
                endpoint->observedState = state.observedState;
                endpoint->position = state.position;
            }
            sendSnapshot(socket, buildSnapshot(state, binding.incarnationId, QJsonObject()));
            return;
        }
        if (type == QStringLiteral("session.control")) {
            const QString requestId = message.value(QStringLiteral("requestId")).toString();
            const QString action = message.value(QStringLiteral("action")).toString();
            const int expectedRevision = message.value(QStringLiteral("expectedRevision")).toInt(-1);
            if (expectedRevision != state.revision || action != QStringLiteral("stop")) {
                sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("session.error")},
                                             {QStringLiteral("message"), QStringLiteral("Playback revision conflict.")},
                                             {QStringLiteral("requestId"), requestId}});
                return;
            }
            controls.append(ControlRecord{memberId, action, requestId, nextSeq()});
            eventLog.append(QStringLiteral("control:%1:%2").arg(memberId, action));
            ++state.revision;
            state.desiredState = QStringLiteral("stopped");
            if (!state.activeIncarnationId.isEmpty()) {
                Incarnation *active = findEndpoint(state, state.activeIncarnationId);
                QJsonObject command{
                    {QStringLiteral("id"), requestId},
                    {QStringLiteral("attemptId"), requestId},
                    {QStringLiteral("revision"), state.revision},
                    {QStringLiteral("incarnationId"), state.activeIncarnationId},
                    {QStringLiteral("epoch"), active ? active->epoch : 1},
                    {QStringLiteral("type"), QStringLiteral("stop")},
                    {QStringLiteral("payload"), QJsonObject{
                        {QStringLiteral("media"), state.media},
                        {QStringLiteral("queue"), state.queue},
                        {QStringLiteral("currentTrackIndex"), state.currentTrackIndex},
                        {QStringLiteral("position"), state.position},
                        {QStringLiteral("desiredState"), QStringLiteral("stopped")},
                        {QStringLiteral("subtitleRendererSupported"), false},
                    }},
                    {QStringLiteral("expiresAt"), QDateTime::currentDateTimeUtc().addSecs(20).toString(Qt::ISODateWithMs)},
                };
                state.commands.append(command);
                state.commandTypes.insert(command.value(QStringLiteral("id")).toString(), QStringLiteral("stop"));
                commandsSent.append(CommandRecord{memberId, QStringLiteral("stop"), state.activeIncarnationId,
                                                  active ? active->epoch : 1, state.revision, nextSeq()});
                sendToTarget(memberId, state.activeIncarnationId,
                             QJsonObject{{QStringLiteral("requestId"), requestId},
                                         {QStringLiteral("commandId"), requestId},
                                         {QStringLiteral("outcome"), QJsonValue::Null},
                                         {QStringLiteral("rejectionReason"), QJsonValue::Null}});
            } else {
                state.requestOutcomes.insert(requestId, QStringLiteral("retained"));
                const QJsonObject requestResult{
                    {QStringLiteral("requestId"), requestId},
                    {QStringLiteral("commandId"), requestId},
                    {QStringLiteral("outcome"), QStringLiteral("retained")},
                    {QStringLiteral("rejectionReason"), QJsonValue::Null},
                };
                bindings_[socket].requestResult = requestResult;
                sendSnapshot(socket, buildSnapshot(state, binding.incarnationId,
                                                   QJsonObject{{QStringLiteral("requestResult"), requestResult}}));
                bindings_[socket].requestResult = QJsonObject();
            }
            return;
        }
        if (type == QStringLiteral("ping")) {
            sendJson(socket, QJsonObject{{QStringLiteral("type"), QStringLiteral("pong")}});
        }
    }

    Incarnation *findEndpoint(MemberState &state, const QString &incarnationId)
    {
        for (auto &endpoint : state.endpoints) {
            if (endpoint.incarnationId == incarnationId) return &endpoint;
        }
        return nullptr;
    }

    LocalHttpServer http_;
    QWebSocketServer ws_;
    QHash<QString, MemberState> members_;
    QHash<QString, QString> tokenToMember_;
    QHash<QString, QString> ticketToMember_;
    QHash<QWebSocket *, Binding> bindings_;
    QString expectedOrigin_;
    quint64 ticketCounter_ = 0;
    int _seq = 0;
};
