#pragma once

#include "local_http_server.h"

#include <QDateTime>
#include <QHash>
#include <QHostAddress>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QList>
#include <QTimer>
#include <QUrlQuery>
#include <QUuid>
#include <QWebSocket>
#include <QWebSocketServer>

#include <algorithm>
#include <functional>
#include <optional>

/**
 * One account's playback session as the server coordinates it: registration, retained and executed
 * controls, the prepare, quiesce and start steps of a transfer, reports, override and recovery.
 * `addDevice()` puts another destination beside the client under test.
 */
class FakePlaybackServer : public QObject
{
public:
    struct Endpoint
    {
        QString destinationId;
        QString endpointId;
        QString pageId;
        QString name;
        QString kind;
        QStringList capabilities;
        QString incarnationId;
        QString capability;
        QString recoveryCredential;
        int epoch = 1;
        QString observed = QStringLiteral("stopped");
        double position = 0;
        std::optional<double> volume;
        bool available = true;
        /** A simulated device; it answers its commands by itself unless `silent`. */
        bool simulated = false;
        bool silent = false;
    };

    struct Request
    {
        QString path;
        QJsonObject body;
        QByteArray capability;
    };

    explicit FakePlaybackServer(QObject *parent = nullptr)
        : QObject(parent)
        , http(this)
        , ws(QStringLiteral("fake-playback"), QWebSocketServer::NonSecureMode, this)
    {
        if (!ws.listen(QHostAddress::LocalHost, 0)) qFatal("Could not listen for WebSocket connections.");
        connect(&ws, &QWebSocketServer::newConnection, this, [this] {
            while (QWebSocket *socket = ws.nextPendingConnection()) {
                sockets.append(socket);
                connect(socket, &QWebSocket::textMessageReceived, this, [this, socket](const QString &text) {
                    const QJsonObject message = QJsonDocument::fromJson(text.toUtf8()).object();
                    if (heard) heard(socket, message);
                    receive(socket, message);
                });
                connect(socket, &QWebSocket::disconnected, this, [this, socket] {
                    sockets.removeAll(socket);
                    bindings.remove(socket);
                    socket->deleteLater();
                });
            }
        });
        http.setHandler([this](const LocalHttpServer::Request &request) { return answer(request); });
    }

    ~FakePlaybackServer() override
    {
        for (QWebSocket *socket : std::as_const(sockets)) {
            socket->disconnect(this);
            delete socket;
        }
    }

    QUrl baseUrl() const { return http.baseUrl(); }
    QUrl webSocketUrl() const { return QUrl(QStringLiteral("ws://127.0.0.1:%1/api/ws").arg(ws.serverPort())); }

    // The session.
    QJsonValue media = QJsonValue::Null;
    QJsonArray queue;
    int index = 0;
    double position = 0;
    QString desired = QStringLiteral("stopped");
    QString observed = QStringLiteral("stopped");
    QString active;
    int revision = 0;
    QJsonObject transfer;
    QList<QJsonObject> commands;
    QList<Endpoint> endpoints;
    /** By device id; a device keeps the name of its first registration. */
    QHash<QString, QString> deviceNames;

    /** What the client asked over HTTP, the commands sent and the answers given, in order. */
    QList<Request> requests;
    QStringList log;
    QList<QJsonObject> observations;
    /** Returns a status other than 0 to answer a request instead of the session. */
    std::function<LocalHttpServer::Response(const LocalHttpServer::Request &)> intercept;
    /** Holds the answers to controls back, so the snapshots they cause arrive first. */
    int controlDelayMs = 0;
    /** Answers what is no part of the playback session. */
    std::function<LocalHttpServer::Response(const LocalHttpServer::Request &)> others;
    /** Hears every message on the socket, also those of the playback session. */
    std::function<void(QWebSocket *, const QJsonObject &)> heard;
    QList<QWebSocket *> sockets;

    static QJsonObject song(const QString &id)
    {
        return {{QStringLiteral("kind"), QStringLiteral("song")}, {QStringLiteral("publicId"), id}};
    }

    Endpoint &addDevice(const QString &name, const QString &kind = QStringLiteral("browser"))
    {
        Endpoint device;
        device.destinationId = device.endpointId = uuid();
        device.name = name;
        device.kind = kind;
        device.capabilities = {QStringLiteral("song"), QStringLiteral("video"), QStringLiteral("volume")};
        device.incarnationId = uuid();
        device.simulated = true;
        endpoints.append(device);
        push();
        return endpoints.last();
    }

    Endpoint *device(const QString &name)
    {
        const auto it = std::ranges::find_if(endpoints, [&name](const Endpoint &endpoint) {
            return endpoint.name == name && endpoint.simulated;
        });
        return it == endpoints.end() ? nullptr : &*it;
    }

    /** The registration of the client under test. */
    Endpoint *client()
    {
        const auto it = std::ranges::find_if(endpoints, [](const Endpoint &endpoint) {
            return !endpoint.simulated && endpoint.available;
        });
        return it == endpoints.end() ? nullptr : &*it;
    }

    bool clientIsActive() { return client() != nullptr && active == client()->incarnationId; }

    /** The named device plays these songs. */
    void playOn(const QString &name, const QStringList &songs, int at, double seconds, const QString &state = QStringLiteral("playing"))
    {
        media = song(songs.at(at));
        queue = QJsonArray::fromStringList(songs);
        index = at;
        position = seconds;
        desired = observed = state;
        active = device(name)->incarnationId;
        device(name)->observed = state;
        device(name)->position = seconds;
        ++revision;
        push();
    }

    void setAvailable(const QString &name, bool available)
    {
        device(name)->available = available;
        push();
    }

    /** Another device moves the session to the client, or from it. */
    void beginTransfer(const QString &target, const QString &requestId = uuid())
    {
        transfer = {
            {QStringLiteral("attemptId"), uuid()},
            {QStringLiteral("state"), QStringLiteral("preparing")},
            {QStringLiteral("sourceIncarnationId"), active.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(active)},
            {QStringLiteral("targetIncarnationId"), target},
            {QStringLiteral("position"), position},
            {QStringLiteral("desiredState"), desired == QStringLiteral("stopped") ? QStringLiteral("paused") : desired},
        };
        transferRequest = requestId;
        transferResults.insert(requestId, QJsonObject{{QStringLiteral("requestId"), requestId},
                                                      {QStringLiteral("state"), QStringLiteral("preparing")}});
        ++revision;
        enqueue(target, QStringLiteral("prepare"), transfer.value(QStringLiteral("attemptId")).toString(), requestId);
        push();
    }

    void makeUncertain()
    {
        transfer.insert(QStringLiteral("state"), QStringLiteral("uncertain"));
        setTransferResult(QStringLiteral("uncertain"));
        commands.clear();
        ++revision;
        push();
    }

    /** Answers the oldest command of a device that does not answer by itself. */
    void answerFor(const QString &name, bool ok = true, const QString &reason = {})
    {
        const Endpoint &endpoint = *device(name);
        const auto it = std::ranges::find_if(commands, [&endpoint](const QJsonObject &command) {
            return command.value(QStringLiteral("incarnationId")).toString() == endpoint.incarnationId;
        });
        if (it == commands.end()) qFatal("The device has no command to answer.");
        answerAs(endpoint.incarnationId, *it, ok, reason);
    }

    bool hasCommandFor(const QString &name, const QString &type)
    {
        const QString incarnation = device(name)->incarnationId;
        return std::ranges::any_of(commands, [&](const QJsonObject &command) {
            return command.value(QStringLiteral("incarnationId")).toString() == incarnation
                   && command.value(QStringLiteral("type")).toString() == type;
        });
    }

    QList<QJsonObject> bodies(const QString &path) const
    {
        QList<QJsonObject> result;
        for (const Request &request : requests) {
            if (request.path == path) result.append(request.body);
        }
        return result;
    }

    /** The controls asked for, each once: a request is repeated until its outcome is known. */
    QStringList actions() const
    {
        QStringList result;
        QStringList seen;
        for (const QJsonObject &body : bodies(QStringLiteral("/api/session/control"))) {
            const QString id = body.value(QStringLiteral("requestId")).toString();
            if (seen.contains(id)) continue;
            seen.append(id);
            result.append(body.value(QStringLiteral("action")).toString());
        }
        return result;
    }

    void dropSockets()
    {
        for (QWebSocket *socket : QList<QWebSocket *>(sockets)) socket->close(QWebSocketProtocol::CloseCodeGoingAway);
    }

    /** The client's process has died: its presence lapses and nobody reported anything. */
    void lapseClient()
    {
        for (Endpoint &endpoint : endpoints) {
            if (!endpoint.simulated) endpoint.available = false;
        }
    }

    void send(QWebSocket *socket, const QJsonObject &message)
    {
        socket->sendTextMessage(QString::fromUtf8(QJsonDocument(message).toJson(QJsonDocument::Compact)));
    }

private:
    static QString uuid() { return QUuid::createUuid().toString(QUuid::WithoutBraces); }

    static LocalHttpServer::Response json(int status, const QJsonObject &object)
    {
        return {status, {{"Content-Type", "application/json"}}, QJsonDocument(object).toJson(QJsonDocument::Compact)};
    }

    static LocalHttpServer::Response refusal(int status, const QString &message)
    {
        return json(status, {{QStringLiteral("error"), QJsonObject{{QStringLiteral("message"), message}}}});
    }

    Endpoint *byIncarnation(const QString &incarnation)
    {
        const auto it = std::ranges::find_if(endpoints, [&](const Endpoint &e) { return e.incarnationId == incarnation; });
        return it == endpoints.end() ? nullptr : &*it;
    }

    QJsonObject snapshot(const QString &forIncarnation = {}) const
    {
        QJsonArray destinations;
        for (const Endpoint &endpoint : endpoints) {
            destinations.append(QJsonObject{
                {QStringLiteral("destinationId"), endpoint.destinationId},
                {QStringLiteral("name"), endpoint.name},
                {QStringLiteral("kind"), endpoint.kind},
                {QStringLiteral("capabilities"), QJsonArray::fromStringList(endpoint.capabilities)},
                {QStringLiteral("incarnationId"), endpoint.incarnationId},
                {QStringLiteral("epoch"), endpoint.epoch},
                {QStringLiteral("observedState"), endpoint.observed},
                {QStringLiteral("position"), endpoint.position},
                {QStringLiteral("observedVolume"), endpoint.volume ? QJsonValue(*endpoint.volume) : QJsonValue::Null},
                {QStringLiteral("available"), endpoint.available},
            });
        }
        QJsonArray own;
        for (const QJsonObject &command : commands) {
            if (!forIncarnation.isEmpty() && command.value(QStringLiteral("incarnationId")).toString() == forIncarnation) {
                own.append(command);
            }
        }
        return {
            {QStringLiteral("schemaVersion"), 1},
            {QStringLiteral("publicId"), QStringLiteral("session")},
            {QStringLiteral("revision"), revision},
            {QStringLiteral("media"), media},
            {QStringLiteral("queue"), queue},
            {QStringLiteral("currentTrackIndex"), index},
            {QStringLiteral("position"), position},
            {QStringLiteral("desiredState"), desired},
            {QStringLiteral("observedState"), observed},
            {QStringLiteral("activeIncarnationId"), active.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(active)},
            {QStringLiteral("transfer"), transfer.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(transfer)},
            {QStringLiteral("destinations"), destinations},
            {QStringLiteral("commands"), own},
        };
    }

    void push()
    {
        for (auto it = bindings.cbegin(); it != bindings.cend(); ++it) {
            send(it.key(), {{QStringLiteral("type"), QStringLiteral("session.snapshot")},
                            {QStringLiteral("data"), snapshot(it.value())}});
        }
        QTimer::singleShot(0, this, [this] {
            const QList<QJsonObject> waiting = commands;
            for (const QJsonObject &command : waiting) {
                const Endpoint *endpoint = byIncarnation(command.value(QStringLiteral("incarnationId")).toString());
                if (endpoint && endpoint->simulated && !endpoint->silent) {
                    answerAs(endpoint->incarnationId, command, true, {});
                    return;
                }
            }
        });
    }

    void enqueue(const QString &incarnation, const QString &type, const QString &attempt, const QString &request,
                 const QJsonObject &extra = {})
    {
        QJsonObject payload{
            {QStringLiteral("media"), media},
            {QStringLiteral("queue"), queue},
            {QStringLiteral("currentTrackIndex"), index},
            {QStringLiteral("position"), position},
            {QStringLiteral("desiredState"), desired},
        };
        for (auto it = extra.begin(); it != extra.end(); ++it) payload.insert(it.key(), it.value());
        const Endpoint *endpoint = byIncarnation(incarnation);
        commands.append({
            {QStringLiteral("id"), uuid()},
            {QStringLiteral("attemptId"), attempt},
            {QStringLiteral("requestId"), request},
            {QStringLiteral("revision"), revision},
            {QStringLiteral("incarnationId"), incarnation},
            {QStringLiteral("epoch"), endpoint->epoch},
            {QStringLiteral("type"), type},
            {QStringLiteral("payload"), payload},
            {QStringLiteral("expiresAt"), QDateTime::currentDateTimeUtc().addSecs(20).toString(Qt::ISODateWithMs)},
        });
        log.append(QStringLiteral("%1:%2").arg(type, endpoint->name));
    }

    void answerAs(const QString &incarnation, const QJsonObject &command, bool ok, const QString &reason)
    {
        Endpoint &endpoint = *byIncarnation(incarnation);
        const QJsonObject payload = command.value(QStringLiteral("payload")).toObject();
        const QString type = command.value(QStringLiteral("type")).toString();
        double at = type == QStringLiteral("quiesce") ? endpoint.position : payload.value(QStringLiteral("position")).toDouble();
        if (ok && type != QStringLiteral("prepare")) {
            endpoint.position = at;
            if (type == QStringLiteral("quiesce") || type == QStringLiteral("pause")) endpoint.observed = QStringLiteral("paused");
            else if (type == QStringLiteral("stop")) endpoint.observed = QStringLiteral("stopped");
            else if (type == QStringLiteral("volume")) endpoint.volume = payload.value(QStringLiteral("volume")).toDouble();
            else endpoint.observed = payload.value(QStringLiteral("desiredState")).toString();
        }
        static const QHash<QString, QString> outcomes{
            {QStringLiteral("prepare"), QStringLiteral("prepared")}, {QStringLiteral("quiesce"), QStringLiteral("quiesced")},
            {QStringLiteral("start"), QStringLiteral("started")},    {QStringLiteral("play"), QStringLiteral("playing")},
            {QStringLiteral("pause"), QStringLiteral("paused")},     {QStringLiteral("stop"), QStringLiteral("stopped")},
        };
        settle(command.value(QStringLiteral("id")).toString(),
               ok ? outcomes.value(type, QStringLiteral("applied")) : QStringLiteral("rejected"), at, reason);
    }

    void setTransferResult(const QString &state, const QString &reason = {})
    {
        transferResults[transferRequest].insert(QStringLiteral("state"), state);
        transferResults[transferRequest].insert(QStringLiteral("rejectionReason"),
                                                reason.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(reason));
    }

    void settle(const QString &commandId, const QString &outcome, double at, const QString &reason)
    {
        const auto it = std::ranges::find_if(commands, [&](const QJsonObject &command) {
            return command.value(QStringLiteral("id")).toString() == commandId;
        });
        if (it == commands.end()) return;
        const QJsonObject command = *it;
        commands.erase(it);
        const QString type = command.value(QStringLiteral("type")).toString();
        const QString incarnation = command.value(QStringLiteral("incarnationId")).toString();
        const QString attempt = command.value(QStringLiteral("attemptId")).toString();
        const QString request = command.value(QStringLiteral("requestId")).toString();
        const bool rejected = outcome == QStringLiteral("rejected");
        log.append(QStringLiteral("%1:%2").arg(outcome, byIncarnation(incarnation)->name));
        ++revision;
        if (!transfer.isEmpty()) {
            const QString target = transfer.value(QStringLiteral("targetIncarnationId")).toString();
            const QString source = transfer.value(QStringLiteral("sourceIncarnationId")).toString();
            const auto start = [&] {
                transfer.insert(QStringLiteral("state"), QStringLiteral("starting"));
                enqueue(target, QStringLiteral("start"), attempt, request,
                        {{QStringLiteral("desiredState"), transfer.value(QStringLiteral("desiredState"))}});
            };
            if (rejected || type == QStringLiteral("stop")) {
                setTransferResult(QStringLiteral("failed"), reason);
                transfer = {};
            } else if (type == QStringLiteral("prepare") && !source.isEmpty()) {
                transfer.insert(QStringLiteral("state"), QStringLiteral("quiescing"));
                enqueue(source, QStringLiteral("quiesce"), attempt, request);
            } else if (type == QStringLiteral("prepare")) {
                start();
            } else if (type == QStringLiteral("quiesce")) {
                position = at;
                desired = observed = QStringLiteral("paused");
                start();
            } else if (type == QStringLiteral("start")) {
                active = target;
                desired = observed = transfer.value(QStringLiteral("desiredState")).toString();
                position = at;
                setTransferResult(QStringLiteral("committed"));
                transfer = {};
            }
        } else {
            controlResults.insert(request, QJsonObject{{QStringLiteral("requestId"), request},
                                                       {QStringLiteral("commandId"), commandId},
                                                       {QStringLiteral("outcome"), outcome},
                                                       {QStringLiteral("rejectionReason"), reason}});
            if (!rejected && type != QStringLiteral("volume")) {
                observed = byIncarnation(incarnation)->observed;
                position = at;
            }
        }
        push();
    }

    void release(double at)
    {
        active.clear();
        desired = observed = QStringLiteral("paused");
        position = at;
        ++revision;
    }

    void receive(QWebSocket *socket, const QJsonObject &message)
    {
        const QString type = message.value(QStringLiteral("type")).toString();
        if (type == QStringLiteral("session.endpoint")) {
            Endpoint endpoint;
            endpoint.endpointId = message.value(QStringLiteral("endpointId")).toString();
            endpoint.destinationId = endpoint.endpointId;
            endpoint.pageId = message.value(QStringLiteral("pageId")).toString();
            endpoint.name = message.value(QStringLiteral("name")).toString(
                deviceNames.value(message.value(QStringLiteral("deviceId")).toString()));
            endpoint.kind = message.value(QStringLiteral("kind")).toString();
            endpoint.capabilities = message.value(QStringLiteral("capabilities")).toVariant().toStringList();
            endpoint.incarnationId = uuid();
            endpoint.capability = uuid();
            const auto earlier = std::ranges::find_if(endpoints, [&](const Endpoint &e) { return e.endpointId == endpoint.endpointId; });
            if (earlier != endpoints.end()) {
                endpoint.epoch = earlier->epoch + 1;
                endpoint.observed = earlier->observed;
                endpoint.position = earlier->position;
                if (active == earlier->incarnationId) {
                    if (earlier->pageId == endpoint.pageId) active = endpoint.incarnationId;
                    else release(earlier->position);
                }
                endpoints.erase(earlier);
            }
            QJsonObject binding{
                {QStringLiteral("destinationId"), endpoint.destinationId},
                {QStringLiteral("incarnationId"), endpoint.incarnationId},
                {QStringLiteral("epoch"), endpoint.epoch},
                {QStringLiteral("capability"), endpoint.capability},
            };
            if (message.value(QStringLiteral("localRecoveryEligible")).toBool()) {
                endpoint.recoveryCredential = QString::fromLatin1(QUuid::createUuid().toRfc4122().toHex().repeated(2));
                binding.insert(QStringLiteral("recoveryCredential"), endpoint.recoveryCredential);
                binding.insert(QStringLiteral("recoveryExpiresAt"),
                               QDateTime::currentDateTimeUtc().addDays(30).toString(Qt::ISODate));
                binding.insert(QStringLiteral("recoveryTabId"), message.value(QStringLiteral("tabId")));
            }
            endpoints.append(endpoint);
            bindings.insert(socket, endpoint.incarnationId);
            log.append(QStringLiteral("register"));
            QJsonObject data = snapshot(endpoint.incarnationId);
            data.insert(QStringLiteral("endpoint"), binding);
            send(socket, {{QStringLiteral("type"), QStringLiteral("session.snapshot")}, {QStringLiteral("data"), data}});
        } else if (type == QStringLiteral("session.ack")) {
            Endpoint *endpoint = byIncarnation(message.value(QStringLiteral("incarnationId")).toString());
            const double at = message.value(QStringLiteral("position")).toDouble();
            if (endpoint) endpoint->position = at;
            const QString outcome = message.value(QStringLiteral("outcome")).toString();
            if (endpoint && outcome == QStringLiteral("quiesced")) endpoint->observed = QStringLiteral("paused");
            settle(message.value(QStringLiteral("commandId")).toString(), outcome, at,
                   message.value(QStringLiteral("rejectionReason")).toString());
        } else if (type == QStringLiteral("session.observe")) {
            observations.append(message);
            Endpoint *endpoint = byIncarnation(message.value(QStringLiteral("incarnationId")).toString());
            if (!endpoint) return;
            endpoint->observed = message.value(QStringLiteral("observedState")).toString();
            endpoint->position = message.value(QStringLiteral("position")).toDouble();
            if (active != endpoint->incarnationId || !transfer.isEmpty() || !commands.isEmpty()) return;
            if (message.value(QStringLiteral("expectedRevision")).toInt() != revision) return;
            if (endpoint->observed == QStringLiteral("stopped") && desired != QStringLiteral("stopped")) {
                release(endpoint->position);
            } else {
                observed = endpoint->observed;
                position = endpoint->position;
            }
            push();
        }
    }

    LocalHttpServer::Response answer(const LocalHttpServer::Request &request)
    {
        const QUrl url(QStringLiteral("http://127.0.0.1") + QString::fromUtf8(request.target));
        const QString path = url.path();
        const QJsonObject body = QJsonDocument::fromJson(request.body).object();
        requests.append({path, body, request.headers.value("x-baander-playback-endpoint")});
        if (intercept) {
            const LocalHttpServer::Response intercepted = intercept(request);
            if (intercepted.status != 0) return intercepted;
        }
        if (path == QStringLiteral("/api/ws/tickets")) {
            return json(200, {{QStringLiteral("data"), QJsonObject{
                {QStringLiteral("ticket"), QString(64, u'a')},
                {QStringLiteral("expiresAt"), QDateTime::currentDateTimeUtc().addSecs(30).toString(Qt::ISODate)}}}});
        }
        if (path == QStringLiteral("/api/devices")) {
            const QString deviceId = body.value(QStringLiteral("deviceId")).toString();
            if (!deviceNames.contains(deviceId)) deviceNames.insert(deviceId, body.value(QStringLiteral("name")).toString());
            return json(200, {{QStringLiteral("data"), QJsonObject{{QStringLiteral("message"), QStringLiteral("ok")}}}});
        }
        if (path == QStringLiteral("/api/songs/")) {
            QJsonArray songs;
            for (const QString &id : QUrlQuery(url).queryItemValue(QStringLiteral("publicIds")).split(u',')) {
                if (id.startsWith(u"gone")) continue;
                songs.append(QJsonObject{{QStringLiteral("publicId"), id}, {QStringLiteral("title"), QStringLiteral("Title ") + id},
                                         {QStringLiteral("artistName"), QStringLiteral("ABBA")}, {QStringLiteral("length"), 200},
                                         {QStringLiteral("available"), true}});
            }
            return json(200, {{QStringLiteral("data"), songs}});
        }
        if (path == QStringLiteral("/api/movies/movie-1")) {
            return json(200, {{QStringLiteral("data"), QJsonObject{
                {QStringLiteral("title"), QStringLiteral("Arrival")},
                {QStringLiteral("videos"), QJsonArray{QJsonObject{{QStringLiteral("publicId"), QStringLiteral("video-1")},
                                                                  {QStringLiteral("duration"), 6960}}}}}}});
        }
        if (path == QStringLiteral("/api/session/snapshot")) return json(200, {{QStringLiteral("data"), snapshot()}});
        if (path == QStringLiteral("/api/session/recover-local")) {
            Endpoint *endpoint = byIncarnation(body.value(QStringLiteral("incarnationId")).toString());
            if (!endpoint || endpoint->recoveryCredential != body.value(QStringLiteral("recoveryCredential")).toString()) {
                return refusal(409, QStringLiteral("Local recovery is unavailable."));
            }
            log.append(QStringLiteral("recover"));
            if (active == endpoint->incarnationId) {
                release(body.value(QStringLiteral("checkpoint")).toObject().value(QStringLiteral("position")).toDouble());
            }
            QJsonObject data = snapshot();
            data.insert(QStringLiteral("recoveryResult"), QJsonObject{{QStringLiteral("outcome"), QStringLiteral("recovered")}});
            return json(200, {{QStringLiteral("data"), data}});
        }
        if (path == QStringLiteral("/api/session/close")) {
            Endpoint *endpoint = byIncarnation(body.value(QStringLiteral("incarnationId")).toString());
            if (!endpoint) return refusal(409, QStringLiteral("Endpoint authority is invalid."));
            endpoint->available = false;
            if (active == endpoint->incarnationId) {
                release(body.value(QStringLiteral("checkpoint")).toObject().value(QStringLiteral("position")).toDouble());
            }
            return json(200, {{QStringLiteral("data"), snapshot()}});
        }
        if (others && !path.startsWith(QStringLiteral("/api/session/"))) return others(request);
        return coordinate(path, body);
    }

    LocalHttpServer::Response coordinate(const QString &path, const QJsonObject &body)
    {
        const QString request = body.value(QStringLiteral("requestId")).toString();
        const auto reply = [&](const char *field, const QHash<QString, QJsonObject> &results) {
            QJsonObject data = snapshot();
            if (results.contains(request)) data.insert(QLatin1String(field), results.value(request));
            return json(200, {{QStringLiteral("data"), data}});
        };
        const bool stale = body.value(QStringLiteral("expectedRevision")).toInt() != revision;
        const QString conflict = QStringLiteral("Playback revision conflict.");
        if (path == QStringLiteral("/api/session/transfer")) {
            if (transferResults.contains(request)) return reply("transferResult", transferResults);
            if (stale) return refusal(409, conflict);
            beginTransfer(body.value(QStringLiteral("targetIncarnationId")).toString(), request);
            return reply("transferResult", transferResults);
        }
        if (path == QStringLiteral("/api/session/reconcile")) {
            if (stale) return refusal(409, conflict);
            ++revision;
            enqueue(transfer.value(QStringLiteral("targetIncarnationId")).toString(), QStringLiteral("stop"), uuid(), uuid());
            push();
            return reply("requestResult", controlResults);
        }
        if (path == QStringLiteral("/api/session/override")) {
            if (stale) return refusal(409, conflict);
            const QString held = transfer.isEmpty() ? active : transfer.value(QStringLiteral("targetIncarnationId")).toString();
            if (held.isEmpty()) return refusal(409, QStringLiteral("No playback is waiting to be overridden."));
            if (byIncarnation(held)->available) return refusal(409, QStringLiteral("The destination is still connected. Stop playback there."));
            transfer = {};
            release(position);
            controlResults.insert(request, QJsonObject{{QStringLiteral("requestId"), request},
                                                       {QStringLiteral("outcome"), QStringLiteral("overridden")}});
            push();
            return reply("requestResult", controlResults);
        }
        if (path == QStringLiteral("/api/session/control")) {
            if (controlResults.contains(request)) return reply("requestResult", controlResults);
            if (stale) return refusal(409, conflict);
            if (!transfer.isEmpty()) return refusal(409, QStringLiteral("Playback controls wait for transfer reconciliation."));
            const QString action = body.value(QStringLiteral("action")).toString();
            if (body.contains(QStringLiteral("media"))) media = body.value(QStringLiteral("media"));
            if (body.contains(QStringLiteral("queue"))) {
                queue = body.value(QStringLiteral("queue")).toArray();
                index = body.value(QStringLiteral("currentTrackIndex")).toInt();
            }
            if (body.contains(QStringLiteral("position"))) position = body.value(QStringLiteral("position")).toDouble();
            if (action == QStringLiteral("play")) desired = QStringLiteral("playing");
            else if (action == QStringLiteral("pause")) desired = QStringLiteral("paused");
            else if (action == QStringLiteral("stop")) desired = QStringLiteral("stopped");
            else if (action == QStringLiteral("load")) desired = body.value(QStringLiteral("desiredState")).toString(QStringLiteral("playing"));
            ++revision;
            QJsonObject result{{QStringLiteral("requestId"), request}, {QStringLiteral("outcome"), QJsonValue::Null}};
            if (active.isEmpty()) {
                result.insert(QStringLiteral("outcome"), QStringLiteral("retained"));
            } else {
                QJsonObject extra;
                if (body.contains(QStringLiteral("volume"))) extra.insert(QStringLiteral("volume"), body.value(QStringLiteral("volume")));
                enqueue(active, action, request, request, extra);
            }
            controlResults.insert(request, result);
            push();
            LocalHttpServer::Response response = reply("requestResult", controlResults);
            response.delayMs = controlDelayMs;
            return response;
        }
        return refusal(404, QStringLiteral("Not found."));
    }

    LocalHttpServer http;
    QWebSocketServer ws;
    QHash<QWebSocket *, QString> bindings;
    QHash<QString, QJsonObject> controlResults;
    QHash<QString, QJsonObject> transferResults;
    QString transferRequest;
};
