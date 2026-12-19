#pragma once

#include "app/app_controller.h"
#include "core/file_key_store.h"
#include "core/member_store.h"
#include "core/pin_store.h"
#include "core/tpm_key_store.h"
#include "playback/media_backend.h"

#include "../core/fake_session_server.h"

#include <QDateTime>
#include <QDir>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSet>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QTimer>
#include <QUrlQuery>

#include <memory>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;
using namespace baander::app;

namespace {

LocalHttpServer::Response jsonResponse(int status, const QJsonObject &object)
{
    return LocalHttpServer::Response{
        status,
        {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("application/json")}},
        QJsonDocument(object).toJson(QJsonDocument::Compact),
    };
}

LocalHttpServer::Response noContent()
{
    return LocalHttpServer::Response{204, {}, {}};
}

LocalHttpServer::Response notHandled()
{
    return LocalHttpServer::Response{0, {}, {}};
}

class FakeMusicBackend : public MediaBackend
{
public:
    bool isAvailable() const override { return true; }
    bool initialize(const QMap<QString, QString> &options, QString *error) override
    {
        Q_UNUSED(options);
        if (error) error->clear();
        properties.insert(QStringLiteral("volume"), 100.0);
        properties.insert(QStringLiteral("mute"), false);
        properties.insert(QStringLiteral("replaygain"), QStringLiteral("no"));
        properties.insert(QStringLiteral("audio-exclusive"), QStringLiteral("no"));
        return true;
    }
    bool load(const QString &url, double startSeconds, bool paused) override
    {
        loadedUrl = url;
        ++loadCount;
        position_ = startSeconds;
        paused_ = paused;
        emit fileLoaded();
        return true;
    }
    void stop() override
    {
        position_ = 0;
        paused_ = false;
        ++stopCount;
    }
    void setPaused(bool paused) override
    {
        if (paused_ == paused) return;
        paused_ = paused;
        emit pauseChanged(paused_);
    }
    void seek(double seconds) override
    {
        position_ = seconds;
        emit positionChanged(position_);
    }
    bool selectTrackByStreamIndex(const QString &, int) override { return true; }
    bool selectSubtitleTrack(int) override { return true; }
    double position() const override { return position_; }
    double duration() const override { return duration_; }
    bool isPaused() const override { return paused_; }
    QVariantList tracks() const override { return {}; }
    QString propertyString(const QString &name) const override { return properties.value(name).toString(); }
    double propertyDouble(const QString &name, double fallback) const override
    {
        bool ok = false;
        const double value = properties.value(name).toDouble(&ok);
        return ok ? value : fallback;
    }
    bool command(const QStringList &arguments, QString *error) override
    {
        if (error) error->clear();
        return !arguments.isEmpty();
    }
    bool setPropertyString(const QString &name, const QString &value) override
    {
        propertyWrites.append({name, value});
        if (name == QStringLiteral("volume")) properties.insert(name, value.toDouble());
        else properties.insert(name, value);
        emit propertyChanged(name, properties.value(name));
        return true;
    }
    bool observeProperty(const QString &) override { return true; }
    QVariant property(const QString &name) const override { return properties.value(name); }
    double volume() const { return properties.value(QStringLiteral("volume")).toDouble(); }

    QString loadedUrl;
    int loadCount = 0;
    int stopCount = 0;
    QList<QPair<QString, QString>> propertyWrites;

private:
    QMap<QString, QVariant> properties;
    double position_ = 0;
    double duration_ = 180;
    bool paused_ = false;
};

class FakeVideoBackend : public MediaBackend
{
public:
    bool isAvailable() const override { return true; }
    bool initialize(const QMap<QString, QString> &options, QString *error) override
    {
        Q_UNUSED(options);
        if (error) error->clear();
        return true;
    }
    bool load(const QString &url, double startSeconds, bool paused) override
    {
        loadedUrl = url;
        ++loadCount;
        position_ = startSeconds;
        paused_ = paused;
        emit fileLoaded();
        return true;
    }
    void stop() override
    {
        position_ = 0;
        paused_ = false;
        ++stopCount;
    }
    void setPaused(bool paused) override
    {
        if (paused_ == paused) return;
        paused_ = paused;
        emit pauseChanged(paused_);
    }
    void seek(double seconds) override
    {
        position_ = seconds;
        emit positionChanged(position_);
    }
    bool selectTrackByStreamIndex(const QString &, int) override { return true; }
    bool selectSubtitleTrack(int) override { return true; }
    double position() const override { return position_; }
    double duration() const override { return duration_; }
    bool isPaused() const override { return paused_; }
    QVariantList tracks() const override { return {}; }
    QString propertyString(const QString &name) const override { return strings.value(name); }
    double propertyDouble(const QString &name, double fallback) const override
    {
        return doubles.contains(name) ? doubles.value(name) : fallback;
    }
    bool setPropertyString(const QString &name, const QString &value) override
    {
        propertyWrites.append({name, value});
        strings.insert(name, value);
        if (name == QStringLiteral("volume")) {
            bool ok = false;
            const double parsed = value.toDouble(&ok);
            if (ok) doubles.insert(name, parsed);
        }
        return true;
    }
    bool observeProperty(const QString &) override { return true; }
    QVariant property(const QString &name) const override { return strings.value(name); }
    double volume() const { return doubles.value(QStringLiteral("volume"), 100.0); }

    QString loadedUrl;
    int loadCount = 0;
    int stopCount = 0;
    QList<QPair<QString, QString>> propertyWrites;

private:
    QMap<QString, QString> strings;
    QMap<QString, double> doubles;
    double position_ = 0;
    double duration_ = 240;
    bool paused_ = false;
};

struct SeededMember
{
    QString id;
    QString token;
    QString displayName;
};

void seedMember(const QString &directory, const SeededMember &entry)
{
    FileKeyStore keys(QDir(directory).filePath(QStringLiteral("keys")));
    if (!keys.contains(entry.id)) {
        if (keys.create(entry.id) == nullptr) qFatal("Could not create test key.");
    }
    MemberStore store(QDir(directory).filePath(QStringLiteral("members")));
    Member member;
    member.id = entry.id;
    member.subject = u"subject-"_s + entry.id;
    member.displayName = entry.displayName.isEmpty() ? entry.id : entry.displayName;
    member.keyId = entry.id;
    member.keyBackend = KeyBackend::File;
    if (!store.find(entry.id)) {
        if (!store.add(member)) qFatal("Could not add test member.");
    }
    TokenPair tokens;
    tokens.accessToken = entry.token;
    tokens.refreshToken = u"refresh-"_s + entry.id;
    tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
    tokens.scope = u"profile library playlist preferences live"_s;
    if (!store.saveTokens(entry.id, tokens)) qFatal("Could not store test tokens.");
}

QJsonObject songJson(const QString &id, const QString &title)
{
    return QJsonObject{
        {u"publicId"_s, id},
        {u"albumId"_s, u"album-1"_s},
        {u"available"_s, true},
        {u"title"_s, title},
        {u"artistName"_s, u"ABBA"_s},
        {u"albumName"_s, u"Gold"_s},
        {u"length"_s, 180},
    };
}

QJsonObject albumJson()
{
    return QJsonObject{
        {u"publicId"_s, u"album-1"_s},
        {u"title"_s, u"Gold"_s},
        {u"artists"_s, QJsonArray{QJsonObject{{u"name"_s, u"ABBA"_s}}}},
        {u"year"_s, 1992},
    };
}

QJsonObject playlistJson()
{
    return QJsonObject{
        {u"publicId"_s, u"playlist-1"_s},
        {u"name"_s, u"Road Trip"_s},
        {u"description"_s, u"Drive music"_s},
        {u"songCount"_s, 2},
        {u"songs"_s, QJsonArray{songJson(u"song-1"_s, u"Track One"_s), songJson(u"song-2"_s, u"Track Two"_s)}},
    };
}

QJsonObject viewingItemJson(const QString &kind, const QString &id, const QString &title)
{
    return QJsonObject{
        {u"titleKind"_s, kind},
        {u"titleId"_s, id},
        {u"videoId"_s, u"video-"_s + id},
        {u"title"_s, title},
        {u"posterUrl"_s, QJsonValue::Null},
        {u"seriesTitle"_s, QJsonValue::Null},
        {u"seasonNumber"_s, QJsonValue::Null},
        {u"episodeNumber"_s, QJsonValue::Null},
        {u"positionSeconds"_s, kind == u"movie"_s ? 120.0 : 0.0},
        {u"lastPlayedAt"_s, QJsonValue::Null},
        {u"expiresAt"_s, QJsonValue::Null},
    };
}

QJsonObject movieJson(const QString &id, const QString &title, double position)
{
    return QJsonObject{
        {u"publicId"_s, id},
        {u"title"_s, title},
        {u"year"_s, 2016},
        {u"overview"_s, u"Overview"_s},
        {u"posterUrl"_s, u"/poster"_s},
        {u"backdropUrl"_s, u"/backdrop"_s},
        {u"runtime"_s, 116},
        {u"rating"_s, 7.6},
        {u"genres"_s, QJsonArray{QJsonObject{{u"slug"_s, u"sci-fi"_s}, {u"name"_s, u"Science Fiction"_s}}}},
        {u"videos"_s, QJsonArray{QJsonObject{
             {u"publicId"_s, u"video-"_s + id},
             {u"duration"_s, 6960},
             {u"positionSeconds"_s, position},
             {u"source"_s, QJsonObject{{u"kind"_s, u"file"_s}, {u"format"_s, QJsonValue::Null},
                                       {u"menu"_s, false}, {u"playable"_s, true},
                                       {u"unavailableReason"_s, QJsonValue::Null}}},
         }}},
        {u"defaultVideoPublicId"_s, u"video-"_s + id},
        {u"watched"_s, false},
        {u"progress"_s, 0.3},
    };
}

QJsonObject creditJson()
{
    return QJsonObject{
        {u"publicId"_s, u"credit-1"_s},
        {u"personPublicId"_s, u"person-1"_s},
        {u"name"_s, u"Amy Adams"_s},
        {u"role"_s, QJsonObject{{u"role"_s, u"cast"_s}, {u"job"_s, u"Actor"_s},
                                {u"characterName"_s, u"Louise"_s}, {u"department"_s, u"Acting"_s}}},
    };
}

LocalHttpServer::Response mediaFixtureHandler(const LocalHttpServer::Request &request,
                                              bool *tokenApproved = nullptr)
{
    if (request.path == u"/api/oauth/device/authorize"_s) {
        return jsonResponse(200, QJsonObject{
            {u"device_code"_s, u"device-code"_s},
            {u"user_code"_s, u"BCDF-GHJK"_s},
            {u"verification_uri"_s, u"https://baander.app/device"_s},
            {u"verification_uri_complete"_s, u"https://baander.app/device?code=BCDF-GHJK"_s},
            {u"expires_in"_s, 900},
            {u"interval"_s, 1},
        });
    }
    if (request.path == u"/api/oauth/token"_s) {
        const QJsonObject body = QJsonDocument::fromJson(request.body).object();
        if (body.value(u"grant_type"_s).toString() == u"urn:ietf:params:oauth:grant-type:device_code"_s) {
            if (tokenApproved != nullptr && !*tokenApproved) {
                return jsonResponse(400, QJsonObject{{u"error"_s, u"authorization_pending"_s}});
            }
            return jsonResponse(200, QJsonObject{
                {u"access_token"_s, u"access-new"_s},
                {u"token_type"_s, u"DPoP"_s},
                {u"expires_in"_s, 3600},
                {u"refresh_token"_s, u"refresh-new"_s},
                {u"scope"_s, u"profile library playlist preferences live"_s},
            });
        }
    }
    if (request.path == u"/api/auth/me"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"publicId"_s, u"subject-new"_s},
            {u"name"_s, u"New Member"_s},
        }}});
    }
    if (request.path == u"/api/user/audio-preferences/"_s
        || request.path == u"/api/user/player-preferences/"_s) {
        return noContent();
    }
    if (request.path == u"/api/user/settings"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{}}});
    }
    if (request.path == u"/api/user/audio-track-preferences"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"version"_s, 1}, {u"choice"_s, QJsonValue::Null},
            {u"effectiveTrackKey"_s, u"a-en"_s}, {u"source"_s, u"source"_s}}}});
    }
    if (request.path == u"/api/user/subtitle-preferences"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"version"_s, 1}, {u"choice"_s, QJsonValue::Null},
            {u"effectiveTrackKey"_s, QJsonValue::Null}, {u"source"_s, u"source"_s}}}});
    }
    if (request.path == u"/api/stream/delivery"_s) {
        const QJsonObject body = QJsonDocument::fromJson(request.body).object();
        const QString requestId = body.value(u"requestId"_s).toString();
        return jsonResponse(200, QJsonObject{
            {u"kind"_s, u"original"_s},
            {u"reason"_s, QJsonValue::Null},
            {u"url"_s, u"https://media.baander.app/stream/test?exp=4102444800&sig=test"_s},
            {u"requestId"_s, requestId.isEmpty() ? QJsonValue::Null : QJsonValue(requestId)},
            {u"sessionId"_s, QJsonValue::Null},
            {u"jobId"_s, QJsonValue::Null},
        });
    }
    if (request.path.startsWith("/api/videos/") && request.path.endsWith("/playback-information")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"audioTracks"_s, QJsonArray{QJsonObject{
                 {u"key"_s, u"a-en"_s}, {u"index"_s, 1}, {u"language"_s, u"en"_s},
                 {u"title"_s, u"English"_s}, {u"codec"_s, u"aac"_s}, {u"channels"_s, 2},
                 {u"isDefault"_s, true}, {u"isCommentary"_s, false},
             }}},
            {u"subtitleTracks"_s, QJsonArray{}},
            {u"chapters"_s, QJsonArray{}},
        }}});
    }
    if (request.path == u"/api/user/recent"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{QJsonObject{
            {u"publicId"_s, u"recent-1"_s}, {u"activityType"_s, u"music"_s},
            {u"songTitle"_s, u"Track One"_s}, {u"songPublicId"_s, u"song-1"_s},
            {u"albumTitle"_s, u"Gold"_s}, {u"albumPublicId"_s, u"album-1"_s},
            {u"artistName"_s, u"ABBA"_s}, {u"lastPlayedAt"_s, u"2026-12-18T20:00:00Z"_s},
            {u"playCount"_s, 3},
        }}}});
    }
    if (request.path == u"/api/user/albums/not-played"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{QJsonObject{
            {u"publicId"_s, u"old-1"_s}, {u"albumTitle"_s, u"Ring Ring"_s},
            {u"albumPublicId"_s, u"album-old"_s}, {u"artistName"_s, u"ABBA"_s},
            {u"lastPlayedAt"_s, u"2026-01-01T20:00:00Z"_s}, {u"playCount"_s, 2},
        }}}});
    }
    if (request.path == u"/api/user/albums/loved"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{albumJson()}}});
    }
    if (request.path == u"/api/albums/"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{albumJson()}}});
    }
    if (request.path == u"/api/artists/"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{QJsonObject{
            {u"publicId"_s, u"artist-1"_s}, {u"name"_s, u"ABBA"_s}, {u"type"_s, u"group"_s},
        }}}});
    }
    if (request.path == u"/api/playlists/"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{QJsonObject{
            {u"publicId"_s, u"playlist-1"_s}, {u"name"_s, u"Road Trip"_s},
            {u"description"_s, u"Drive music"_s}, {u"songCount"_s, 2},
        }}}});
    }
    if (request.path.startsWith("/api/playlists/")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, playlistJson()}});
    }
    if (request.path.startsWith("/api/songs/") && request.path.endsWith("/lyrics")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"plainLyrics"_s, u"First line\nSecond line"_s},
            {u"syncedLyrics"_s, u"[00:01.00]First line\n[00:05.00]Second line"_s},
            {u"source"_s, u"lrclib"_s},
            {u"isInstrumental"_s, false},
        }}});
    }
    if (request.path == u"/api/user/continue-watching"_s) {
        const QUrl url(QStringLiteral("http://localhost") + QString::fromUtf8(request.target));
        const QString kind = QUrlQuery(url).queryItemValue(u"kind"_s);
        if (kind == u"movie"_s) {
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                {u"items"_s, QJsonArray{viewingItemJson(u"movie"_s, u"movie-arrival"_s, u"Arrival"_s)}},
                {u"nextOffset"_s, QJsonValue::Null}, {u"expiresAt"_s, QJsonValue::Null},
            }}});
        }
        if (kind == u"episode"_s) {
            return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
                {u"items"_s, QJsonArray{}}, {u"nextOffset"_s, QJsonValue::Null},
                {u"expiresAt"_s, QJsonValue::Null},
            }}});
        }
    }
    if (request.path == u"/api/user/up-next"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"items"_s, QJsonArray{}}, {u"nextOffset"_s, QJsonValue::Null},
            {u"expiresAt"_s, QJsonValue::Null},
        }}});
    }
    if (request.path == u"/api/movies/"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{movieJson(u"movie-arrival"_s, u"Arrival"_s, 120.0)}}});
    }
    if (request.path.startsWith("/api/movies/") && request.path.endsWith("/credits")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{creditJson()}}});
    }
    if (request.path.startsWith("/api/movies/")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, movieJson(u"movie-arrival"_s, u"Arrival"_s, 120.0)}});
    }
    if (request.path == u"/api/tv/series"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{}}});
    }
    if (request.path.startsWith("/api/tv/series/") && request.path.endsWith("/episodes")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{}}});
    }
    if (request.path.startsWith("/api/tv/series/") && request.path.endsWith("/credits")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonArray{}}});
    }
    if (request.path.startsWith("/api/tv/series/")) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{
            {u"publicId"_s, u"series-1"_s}, {u"name"_s, u"Severance"_s},
            {u"seasons"_s, QJsonArray{}},
        }}});
    }
    if (request.path.startsWith("/api/activity/")) return noContent();
    return notHandled();
}

AppOptions fixtureOptions(const QString &directory, const FakeSessionServer &server)
{
    qputenv("BAANDER_KEY_STORAGE", "file");
    AppOptions options;
    options.dataDirectory = directory;
    options.serverBaseUrl = server.baseUrl();
    options.webSocketUrl = server.webSocketUrl();
    options.deviceId = u"11111111-1111-4111-8111-111111111111"_s;
    options.deviceName = u"Living room TV"_s;
    options.boxConfigPath = QDir(directory).filePath(QStringLiteral("box.conf"));
    options.deviceFlowTimeScale = 0.01;
    options.tpmProbe = [] { return TpmProbeResult::missing(); };
    options.musicBackendFactory = [] { return std::make_unique<FakeMusicBackend>(); };
    options.videoBackendFactory = [] { return std::make_unique<FakeVideoBackend>(); };
    options.gamepadSourceFactory = [] { return std::unique_ptr<baander::input::GamepadSource>(); };
    return options;
}

bool hasAck(const FakeSessionServer &server, const QString &memberId, const QString &type,
            const QString &outcome, const QString &reason = {})
{
    for (const FakeSessionServer::AckRecord &ack : server.acks) {
        if (ack.memberId != memberId || ack.type != type) continue;
        if (ack.ack.value(u"outcome"_s).toString() != outcome) continue;
        if (!reason.isEmpty() && ack.ack.value(u"rejectionReason"_s).toString() != reason) continue;
        return true;
    }
    return false;
}

} // namespace
