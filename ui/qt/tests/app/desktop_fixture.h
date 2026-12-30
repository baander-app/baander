#pragma once

#include "app_test_fixture.h"

#include "../core/fake_playback_server.h"

#include <memory>

namespace {

const auto kAccount = u"https://music.baander.app member-a"_s;
const auto kUserId = u"memberBo0000000000001"_s;

/** The desktop program with its real engines on fake backends, signed in and in desktop mode. */
struct Desktop
{
    FileKeyStore keys;
    ApiClient api;
    LiveSocket socket;
    /** The TV side has its own server, or its members would register on the desktop account's session. */
    FakeSessionServer members{{}};
    std::unique_ptr<AppController> controller;

    Desktop(FakePlaybackServer &server, const QString &directory)
        : keys(QDir(directory).filePath(u"desktop-keys"_s))
        , socket(&api)
    {
        server.others = [](const LocalHttpServer::Request &request) { return mediaFixtureHandler(request); };
        auto key = keys.load(u"desktop-key"_s);
        if (key == nullptr) key = keys.create(u"desktop-key"_s);
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_desktop_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access-desktop"_s;
        tokens.refreshToken = u"refresh-desktop"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);
        socket.setWebSocketUrl(server.webSocketUrl());
        socket.setReconnectPolicy(10, 10);
        socket.start();

        controller = std::make_unique<AppController>(fixtureOptions(directory, members));
        controller->musicEngine().setLoudnessMeasurer(nullptr);
        controller->musicEngine().setQueueDirectory(QDir(directory).filePath(u"queues"_s));
        controller->setDesktopSession(&api, kAccount, &socket, kUserId);
        controller->setDesktopMode(true);
    }

    PlaybackSessionClient &session() { return controller->playbackSession(); }
    MusicEngine &music() { return controller->musicEngine(); }
    PlaybackQueue &queue() { return controller->playbackQueue(); }
    bool joined() { return QTest::qWaitFor([this] { return session().isConnected(); }); }

    /** Plays the book from where the member stopped. */
    bool playBook()
    {
        controller->nowPlayingCore().spoken().start("book-1", {}, {});
        return QTest::qWaitFor([this] { return controller->spokenPlayer().state() == baander::client::MusicState::Playing; });
    }

    bool playAlbum()
    {
        return queue().startPlaylist(u"album"_s, u"Gold"_s,
                                     {QVariantMap(songJson(u"song-1"_s, u"One"_s).toVariantMap()),
                                      QVariantMap(songJson(u"song-2"_s, u"Two"_s).toVariantMap())}, 0)
               && QTest::qWaitFor([this] { return music().state() == u"playing"_s; });
    }

    QString incarnationOf(const QString &name)
    {
        for (const QVariant &value : session().destinations()) {
            if (value.toMap().value(u"name"_s).toString() == name) return value.toMap().value(u"incarnationId"_s).toString();
        }
        return {};
    }
};

/** Two parts of half an hour with three chapters, of which the member has heard 25 minutes a moment ago. */
LocalHttpServer::Response bookHandler(const LocalHttpServer::Request &request)
{
    if (request.path == u"/api/spoken-items/book-1"_s) {
        return jsonResponse(200, QJsonDocument::fromJson(R"({"data": {"publicId": "book-1", "title": "The Lighthouse Keeper",
            "byline": "Ellen Winther", "coverUrl": null, "duration": 3600,
            "files": [{"publicId": "part-1", "start": 0, "duration": 1800}, {"publicId": "part-2", "start": 1800, "duration": 1800}],
            "chapters": [{"title": "The Storm", "start": 0, "end": 1200}, {"title": null, "start": 1200, "end": 2400},
                         {"title": "Calm", "start": 2400, "end": 3600}]}})").object());
    }
    if (request.path == u"/api/audiobooks/book-1"_s) {
        return jsonResponse(200, QJsonObject{{u"data"_s, QJsonObject{{u"title"_s, u"The Lighthouse Keeper"_s}, {u"listening"_s, QJsonObject{
            {u"position"_s, QJsonObject{{u"file"_s, u"part-1"_s}, {u"offsetMs"_s, 1500000}, {u"timeMs"_s, 1500000}}},
            {u"finishedAt"_s, QJsonValue::Null}, {u"speed"_s, 1.25},
            {u"updatedAt"_s, QDateTime::currentDateTimeUtc().toString(Qt::ISODateWithMs)}}}}}});
    }
    return mediaFixtureHandler(request);
}

QVariantMap film()
{
    return {
        {u"titleKind"_s, u"movie"_s}, {u"titleId"_s, u"movie-arrival"_s}, {u"videoId"_s, u"video-movie-arrival"_s},
        {u"title"_s, u"Arrival"_s}, {u"positionSeconds"_s, 300.0},
    };
}

} // namespace
