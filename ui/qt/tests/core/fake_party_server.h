#pragma once

#include "fake_playback_server.h"

#include <QDateTime>
#include <QJsonArray>
#include <QJsonObject>
#include <QPointer>

#include <functional>
#include <optional>

/**
 * One party as the server keeps it, on the socket and HTTP server of a FakePlaybackServer: its
 * timeline, and the entry of the member under test with the device that plays for them and that
 * device's lease. A member without control who plays, pauses or seeks steps out.
 */
class FakeParty
{
public:
    struct Item
    {
        QString id;
        QString mediaId;
        QString title;
        double duration = 200;
    };

    static constexpr int kLeaseSeconds = 60;
    inline static const QString kUser = QStringLiteral("memberBo0000000000001");
    inline static const QString kHost = QStringLiteral("hostAnna0000000000001");

    explicit FakeParty(FakePlaybackServer &playbackServer, const QString &partyKind = QStringLiteral("jam"))
        : server(playbackServer)
        , kind(partyKind)
    {
        server.heard = [this](QWebSocket *socket, const QJsonObject &message) { receive(socket, message); };
        server.others = [this, others = server.others](const LocalHttpServer::Request &request) {
            if (request.path.startsWith("/api/party/")) return answer(request);
            return others ? others(request) : LocalHttpServer::Response{404, {}, {}};
        };
    }

    FakePlaybackServer &server;
    std::function<QDateTime()> now = [] { return QDateTime::currentDateTimeUtc(); };

    QString id = QStringLiteral("partyFriday0000000001");
    QString kind;
    QString host = kHost;
    bool controlShared = false;
    QString playbackState = QStringLiteral("paused");
    double anchorPosition = 0;
    QDateTime anchorAt;
    std::optional<Item> item;
    QList<Item> queue;
    int revision = 1;

    /** The member under test: whether they take part, what plays for them, and how. */
    bool takesPart = true;
    QString followDevice;
    QString memberState = QStringLiteral("following");
    bool loaded = false;
    QDateTime leaseUntil;

    /** Party requests over HTTP are answered with 503. */
    bool down = false;
    QList<QJsonObject> messages;
    QStringList httpRequests;
    QList<QJsonObject> added;

    QJsonObject state() const
    {
        const auto entry = [](const Item &queued) {
            return QJsonObject{{QStringLiteral("publicId"), queued.id}, {QStringLiteral("mediaId"), queued.mediaId},
                               {QStringLiteral("title"), queued.title}, {QStringLiteral("subtitle"), QStringLiteral("ABBA")}};
        };
        QJsonArray entries;
        for (const Item &queued : queue) entries.append(entry(queued));
        const auto orNull = [](const QString &value) { return value.isEmpty() ? QJsonValue(QJsonValue::Null) : QJsonValue(value); };
        return {
            {QStringLiteral("publicId"), id},
            {QStringLiteral("kind"), kind},
            {QStringLiteral("hostUserId"), host},
            {QStringLiteral("revision"), revision},
            {QStringLiteral("controlShared"), controlShared},
            {QStringLiteral("playbackState"), playbackState},
            {QStringLiteral("anchorPosition"), anchorPosition},
            {QStringLiteral("anchorAt"), anchorAt.isValid() ? QJsonValue(anchorAt.toString(Qt::ISODateWithMs)) : QJsonValue::Null},
            {QStringLiteral("serverTime"), now().toString(Qt::ISODateWithMs)},
            {QStringLiteral("currentItem"), !item ? QJsonValue(QJsonValue::Null) : QJsonValue(QJsonObject{
                {QStringLiteral("publicId"), item->id},
                {QStringLiteral("mediaKind"), kind == QStringLiteral("jam") ? QStringLiteral("song") : QStringLiteral("video")},
                {QStringLiteral("mediaId"), item->mediaId},
                {QStringLiteral("duration"), item->duration},
            })},
            {QStringLiteral("members"), QJsonArray{
                QJsonObject{{QStringLiteral("userId"), kHost}, {QStringLiteral("role"), QStringLiteral("host")},
                            {QStringLiteral("state"), QStringLiteral("following")}, {QStringLiteral("followDevice"), QJsonValue::Null}},
                QJsonObject{{QStringLiteral("userId"), kUser}, {QStringLiteral("role"), QStringLiteral("member")},
                            {QStringLiteral("state"), memberState}, {QStringLiteral("loaded"), loaded},
                            {QStringLiteral("followDevice"), orNull(followDevice)}},
            }},
            {QStringLiteral("queue"), entries},
        };
    }

    void setItem(const Item &next)
    {
        item = next;
        queue = {next};
        loaded = false;
        anchorPosition = 0;
        anchorAt = now();
    }

    /** What the host does from another device; the new state goes to the room. */
    void play(double position) { move(QStringLiteral("playing"), position); }
    void pause(double position) { move(QStringLiteral("paused"), position); }

    void push()
    {
        ++revision;
        broadcast({{QStringLiteral("type"), QStringLiteral("party.state")}, {QStringLiteral("sessionId"), id},
                   {QStringLiteral("party"), state()}});
    }

    void notice(const QString &name, const QString &party = {})
    {
        broadcast({{QStringLiteral("type"), QStringLiteral("party.notice")},
                   {QStringLiteral("sessionId"), party.isEmpty() ? id : party}, {QStringLiteral("notice"), name}});
    }

    void broadcast(const QJsonObject &message)
    {
        for (QWebSocket *socket : std::as_const(server.sockets)) server.send(socket, message);
    }

    /** The server ends the lease of a device that has not reported for a minute. */
    void endStaleLease()
    {
        if (followDevice.isEmpty() || now() <= leaseUntil) return;
        followDevice.clear();
        memberState = QStringLiteral("away");
        push();
    }

    QList<QJsonObject> heard(const QString &type) const
    {
        QList<QJsonObject> result;
        for (const QJsonObject &message : messages) {
            if (message.value(QStringLiteral("type")).toString() == type) result.append(message);
        }
        return result;
    }

    /** The newest message of a type, or an empty one. */
    QJsonObject last(const QString &type) const
    {
        const QList<QJsonObject> all = heard(type);
        return all.value(all.size() - 1);
    }

private:
    void move(const QString &state, double position)
    {
        playbackState = state;
        anchorPosition = position;
        anchorAt = now();
        push();
    }

    void setDevice(const QString &device)
    {
        followDevice = device;
        leaseUntil = now().addSecs(kLeaseSeconds);
    }

    void receive(QWebSocket *socket, const QJsonObject &message)
    {
        const QString type = message.value(QStringLiteral("type")).toString();
        if (!type.startsWith(QStringLiteral("party."))) return;
        messages.append(message);
        if (type == QStringLiteral("party.time")) {
            server.send(socket, {{QStringLiteral("type"), type},
                                 {QStringLiteral("clientTime"), message.value(QStringLiteral("clientTime"))},
                                 {QStringLiteral("serverTime"), now().toString(Qt::ISODateWithMs)}});
            return;
        }
        if (message.value(QStringLiteral("sessionId")).toString() != id) return;
        const QString device = message.value(QStringLiteral("deviceId")).toString();
        if (type == QStringLiteral("party.join")) {
            server.send(socket, {{QStringLiteral("type"), QStringLiteral("party.joined")}, {QStringLiteral("sessionId"), id}});
            if (!device.isEmpty()) {
                setDevice(device);
                memberState = QStringLiteral("following");
                push();
            }
        } else if (type == QStringLiteral("party.leave")) {
            takesPart = false;
            followDevice.clear();
        } else if (type == QStringLiteral("party.step") || type == QStringLiteral("party.return")) {
            memberState = type == QStringLiteral("party.step") ? QStringLiteral("stepped_out") : QStringLiteral("following");
            push();
        } else if (type == QStringLiteral("party.report")) {
            if (!followDevice.isEmpty() && device != followDevice) return;
            setDevice(device);
            loaded = message.value(QStringLiteral("loaded")).toBool();
        } else if (type == QStringLiteral("party.command")) {
            steer(message);
        }
    }

    void steer(const QJsonObject &command)
    {
        const QString action = command.value(QStringLiteral("action")).toString();
        if (host != kUser && !controlShared) {
            memberState = QStringLiteral("stepped_out");
            push();
        } else if (action == QStringLiteral("seek")) {
            move(playbackState, command.value(QStringLiteral("position")).toDouble());
        } else if (action == QStringLiteral("play") || action == QStringLiteral("pause")) {
            const double elapsed = playbackState == QStringLiteral("playing") ? anchorAt.msecsTo(now()) / 1000.0 : 0;
            move(action == QStringLiteral("play") ? QStringLiteral("playing") : QStringLiteral("paused"), anchorPosition + elapsed);
        }
    }

    static LocalHttpServer::Response json(int status, const QJsonObject &object)
    {
        return {status, {{"Content-Type", "application/json"}}, QJsonDocument(object).toJson(QJsonDocument::Compact)};
    }

    LocalHttpServer::Response answer(const LocalHttpServer::Request &request)
    {
        const QString path = QString::fromUtf8(request.path);
        httpRequests.append(QString::fromUtf8(request.method) + QLatin1Char(' ') + path);
        if (down) return json(503, {{QStringLiteral("error"), QJsonObject{{QStringLiteral("message"), QStringLiteral("Down.")}}}});
        const QString root = QStringLiteral("/api/party/sessions/");
        if (path == root && request.method == "GET") {
            return json(200, {{QStringLiteral("data"), takesPart ? QJsonArray{state()} : QJsonArray{}}});
        }
        if (path == root + id) return json(200, {{QStringLiteral("data"), state()}});
        if (path == root + id + QStringLiteral("/leave")) {
            takesPart = false;
            followDevice.clear();
            return json(200, {});
        }
        if (path == root + id + QStringLiteral("/queue")) {
            added.append(QJsonDocument::fromJson(request.body).object().value(QStringLiteral("item")).toObject());
            return json(200, {{QStringLiteral("data"), state()}});
        }
        return json(404, {{QStringLiteral("error"), QJsonObject{{QStringLiteral("message"), QStringLiteral("Not found.")}}}});
    }
};
