#pragma once

#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/playback_queue.h"
#include "playback/loudness_measure.h"
#include "playback/music_engine.h"

#include "../core/local_http_server.h"
#include "fake_music_backend.h"

#include <QDateTime>
#include <QHash>
#include <QJsonDocument>
#include <QJsonObject>
#include <QList>
#include <QSet>
#include <QString>
#include <QTemporaryDir>

#include <algorithm>
#include <memory>

inline LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

inline LocalHttpServer::Response noContent()
{
    return LocalHttpServer::Response{204, {}, {}};
}

class NullMeasurer : public baander::playback::LoudnessMeasurer
{
public:
    baander::playback::LoudnessMeasurement measure(const QString &) override { return {}; }
};

/** The parts of the server the music engine talks to. */
class MusicServer
{
public:
    explicit MusicServer(quint16 port = 0)
        : http(port)
    {
        http.setHandler([this](const LocalHttpServer::Request &request) { return answer(request); });
    }

    /** The delivery requests for one track. */
    QList<QJsonObject> deliveriesOf(const QString &trackId) const
    {
        QList<QJsonObject> matching;
        std::ranges::copy_if(deliveries, std::back_inserter(matching), [&trackId](const QJsonObject &body) {
            return body.value(QStringLiteral("id")).toString() == trackId;
        });
        return matching;
    }

    QStringList playedIds() const
    {
        QStringList ids;
        for (const QJsonObject &play : plays) ids.append(play.value(QStringLiteral("songId")).toString());
        return ids;
    }

    LocalHttpServer http;
    /** Every request is refused with 503. */
    bool down = false;
    QSet<QString> encodedIds;
    QByteArray encodedBody = QByteArrayLiteral("encoded");
    QJsonObject preferences;
    int preferencesVersion = 0;
    /** Where a track or a spoken file really is, for a player that opens it. */
    QHash<QString, QString> urls;
    /** When the next answered URL expires, in Unix seconds. */
    qint64 urlExpires = 4102444800;

    /** The reason deliveries, or the encoded tracks themselves, are refused with. */
    QString refusal;
    QString trackRefusal;
    /** The reason deliveries say that no version of the track plays here. */
    QString incompatibility;

    QList<QJsonObject> deliveries;
    QStringList trackQueries;
    QList<QJsonObject> plays;
    QList<QJsonObject> preferenceSaves;

private:
    LocalHttpServer::Response answer(const LocalHttpServer::Request &request)
    {
        if (down) return jsonResponse(503, {});
        const QJsonObject body = QJsonDocument::fromJson(request.body).object();
        if (request.path == "/live") return jsonResponse(200, {{QStringLiteral("draining"), false}});
        if (request.path == "/api/stream/delivery") return deliver(body);
        if (request.path == "/api/stream/track") {
            trackQueries.append(QUrl::fromEncoded(request.target).query());
            return trackRefusal.isEmpty() ? LocalHttpServer::Response{200, {}, encodedBody} : refused(trackRefusal);
        }
        if (request.path == "/api/user/player-preferences/") return playerPreferences(request.method, body);
        if (request.path == "/api/user/audio-preferences/") return noContent();
        if (request.path == "/api/activity/play") {
            plays.append(body);
            return jsonResponse(201, {});
        }
        return jsonResponse(404, {{QStringLiteral("error"), QStringLiteral("not_found")}});
    }

    static LocalHttpServer::Response refused(const QString &reason)
    {
        return jsonResponse(409, {{QStringLiteral("error"), QJsonObject{
            {QStringLiteral("message"), QStringLiteral("Refused.")},
            {QStringLiteral("details"), QJsonObject{{QStringLiteral("reason"), reason}}}}}});
    }

    LocalHttpServer::Response deliver(const QJsonObject &body)
    {
        deliveries.append(body);
        if (!refusal.isEmpty()) return refused(refusal);
        if (!incompatibility.isEmpty()) {
            return jsonResponse(200, {{QStringLiteral("kind"), QStringLiteral("incompatible")},
                                      {QStringLiteral("reason"), incompatibility},
                                      {QStringLiteral("requestId"), QJsonValue::Null}});
        }
        const QString id = body.value(QStringLiteral("id")).toString();
        if (encodedIds.contains(id)) {
            return jsonResponse(200, {{QStringLiteral("kind"), QStringLiteral("encoded")},
                                      {QStringLiteral("requestId"), QJsonValue::Null}});
        }
        return jsonResponse(200, {
            {QStringLiteral("kind"), QStringLiteral("original")},
            {QStringLiteral("url"), urls.value(id, QStringLiteral("https://media.baander.app/api/stream/original/track?id=%1&exp=%2&sig=test").arg(id).arg(urlExpires))},
            {QStringLiteral("requestId"), QJsonValue::Null},
        });
    }

    LocalHttpServer::Response playerPreferences(const QByteArray &method, const QJsonObject &body)
    {
        if (method == "PUT") {
            if (body.value(QStringLiteral("version")).toInt() != preferencesVersion) return jsonResponse(409, {});
            preferences = body.value(QStringLiteral("payload")).toObject();
            ++preferencesVersion;
            preferenceSaves.append(preferences);
        } else if (preferences.isEmpty()) {
            return noContent();
        }
        return jsonResponse(200, {{QStringLiteral("data"), QJsonObject{
            {QStringLiteral("payload"), preferences}, {QStringLiteral("version"), preferencesVersion}}}});
    }
};

inline QVariantMap musicTrack(const QString &id, const QString &title, double length = 0)
{
    QVariantMap track{{QStringLiteral("publicId"), id}, {QStringLiteral("title"), title}};
    if (length > 0) track.insert(QStringLiteral("length"), length);
    return track;
}

struct MusicFixture
{
    QTemporaryDir directory;
    baander::core::FileKeyStore keys;
    MusicServer server;
    baander::core::ApiClient api;
    baander::core::PlaybackQueue queue;
    baander::playback::MusicEngine engine;
    FakeMusicBackend *mainBackend = nullptr;
    FakeMusicBackend *secondaryBackend = nullptr;

    explicit MusicFixture(bool withSecondHandle = false)
        : keys(directory.filePath(QStringLiteral("keys")))
    {
        const auto key = keys.create(QStringLiteral("key-a"));
        Q_ASSERT(key != nullptr);
        api.setBaseUrl(server.http.baseUrl());
        api.setClientId(QStringLiteral("baander_tv_device_001"));
        api.setDpopKey(key);
        baander::core::TokenPair tokens;
        tokens.accessToken = QStringLiteral("access");
        tokens.refreshToken = QStringLiteral("refresh");
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);

        auto mainFake = std::make_unique<FakeMusicBackend>();
        mainBackend = mainFake.get();
        engine.setQueue(&queue);
        engine.setBackend(std::move(mainFake));
        engine.setLoudnessCachePath(directory.filePath(QStringLiteral("loudness.json")));
        engine.setQueueDirectory(directory.filePath(QStringLiteral("queues")));
        engine.setLoudnessMeasurer(std::make_shared<NullMeasurer>());
        if (withSecondHandle) {
            auto secondFake = std::make_unique<FakeMusicBackend>();
            secondaryBackend = secondFake.get();
            engine.setCrossfadeBackend(std::move(secondFake));
        }
        engine.setAudioDriver(QStringLiteral("pipewire"));
        engine.setMpvOptionOverrides({{QStringLiteral("ao"), QStringLiteral("null")}});
        engine.setApiClient(&api);
    }

    QVariantList twoTracks() const
    {
        return {musicTrack(QStringLiteral("song-1"), QStringLiteral("One")),
                musicTrack(QStringLiteral("song-2"), QStringLiteral("Two"))};
    }

    QVariantList threeTracks() const
    {
        return twoTracks() << musicTrack(QStringLiteral("song-3"), QStringLiteral("Three"));
    }
};
