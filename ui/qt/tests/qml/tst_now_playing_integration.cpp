#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/lyrics_model.h"
#include "core/playback_queue.h"
#include "playback/media_backend.h"
#include "playback/music_engine.h"

#include "../core/local_http_server.h"
#include "../playback/fake_music_backend.h"

#include <QDateTime>
#include <QJsonDocument>
#include <QJsonObject>
#include <QQmlComponent>
#include <QQmlContext>
#include <QQmlEngine>
#include <QQmlEngineExtensionPlugin>
#include <QQmlProperty>
#include <QQuickItem>
#include <QQuickWindow>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

#include <memory>

Q_IMPORT_QML_PLUGIN(Baander_ThemePlugin)
Q_IMPORT_QML_PLUGIN(Baander_ComponentsPlugin)
Q_IMPORT_QML_PLUGIN(Baander_ScreensPlugin)
Q_IMPORT_QML_PLUGIN(Baander_TypographyPlugin)
Q_IMPORT_QML_PLUGIN(Baander_Desktop_ComponentsPlugin)

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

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

MusicAudioPreferences transparentPreferences()
{
    MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
    preferences.eqEnabled = false;
    preferences.normalizationEnabled = false;
    preferences.masterGain = 0;
    return preferences;
}

} // namespace

class NowPlayingIntegrationTest : public QObject
{
    Q_OBJECT

private slots:
    void engineAndLyricsDriveTheNowPlayingScreen()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        FileKeyStore keys(directory.filePath(u"keys"_s));
        const auto key = keys.create(u"key-a"_s);
        QVERIFY(key != nullptr);
        LocalHttpServer server;
        ApiClient api;
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_tv_device_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);

        PlaybackQueue queue;
        MusicEngine engine;
        LyricsModel lyrics(&api);
        auto backendPtr = std::make_unique<FakeMusicBackend>();
        FakeMusicBackend *backend = backendPtr.get();
        engine.setQueue(&queue);
        engine.setBackend(std::move(backendPtr));
        engine.setLoudnessCachePath(directory.filePath(u"loudness.json"_s));
        engine.setMpvOptionOverrides({{QStringLiteral("ao"), QStringLiteral("null")}});
        engine.setApiClient(&api);

        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == QStringLiteral("/api/user/audio-preferences/")
                || request.path == QStringLiteral("/api/user/player-preferences/")) {
                return noContent();
            }
            if (request.path == QStringLiteral("/api/stream/delivery")) {
                const QJsonObject body = QJsonDocument::fromJson(request.body).object();
                const QString id = body.value(QStringLiteral("id")).toString();
                return jsonResponse(200, QJsonObject{
                    {QStringLiteral("kind"), QStringLiteral("original")},
                    {QStringLiteral("url"), QStringLiteral("https://media.baander.app/api/stream/original/track?id=%1&exp=4102444800&sig=test").arg(id)},
                    {QStringLiteral("requestId"), QJsonValue::Null},
                });
            }
            if (request.path == QStringLiteral("/api/songs/song-1/lyrics")) {
                return jsonResponse(200, QJsonObject{
                    {QStringLiteral("data"), QJsonObject{
                        {QStringLiteral("plainLyrics"), QStringLiteral("First line\nSecond line")},
                        {QStringLiteral("syncedLyrics"), QStringLiteral("[00:10.00]First line\n[00:20.00]Second line")},
                        {QStringLiteral("source"), QStringLiteral("lrclib")},
                        {QStringLiteral("isInstrumental"), false},
                    }},
                });
            }
            if (request.path == QStringLiteral("/api/songs/song-2/lyrics")) {
                return jsonResponse(200, QJsonObject{
                    {QStringLiteral("data"), QJsonObject{
                        {QStringLiteral("plainLyrics"), QStringLiteral("Plain fallback line")},
                        {QStringLiteral("syncedLyrics"), QJsonValue::Null},
                        {QStringLiteral("source"), QStringLiteral("lrclib")},
                        {QStringLiteral("isInstrumental"), false},
                    }},
                });
            }
            return jsonResponse(404, QJsonObject{{QStringLiteral("error"), QStringLiteral("not_found")}});
        });

        MusicAudioPreferences audio = MusicAudioPreferences::defaults();
        audio.eqEnabled = true;
        audio.bands[0].gain = 4;
        engine.setAudioPreferences(audio);
        engine.setPlayerPreferences(PlayerPreferences::defaults());
        backend->setAudioFormat(u"s16"_s);

        const QVariantList tracks{
            QVariantMap{{QStringLiteral("publicId"), QStringLiteral("song-1")},
                        {QStringLiteral("title"), QStringLiteral("Song One")},
                        {QStringLiteral("artistName"), QStringLiteral("ABBA")},
                        {QStringLiteral("albumName"), QStringLiteral("Gold")},
                        {QStringLiteral("subtitle"), QStringLiteral("ABBA")}},
            QVariantMap{{QStringLiteral("publicId"), QStringLiteral("song-2")},
                        {QStringLiteral("title"), QStringLiteral("Song Two")},
                        {QStringLiteral("artistName"), QStringLiteral("ABBA")},
                        {QStringLiteral("albumName"), QStringLiteral("Arrival")},
                        {QStringLiteral("subtitle"), QStringLiteral("ABBA")}},
        };
        QVERIFY(queue.startPlaylist(u"album-1"_s, u"Gold"_s, tracks));
        QTRY_COMPARE(engine.state(), u"playing"_s);
        QCOMPARE(engine.outputMode(), u"processed"_s);

        QQmlEngine qmlEngine;
        qmlEngine.rootContext()->setContextProperty(QStringLiteral("testQueue"), &queue);
        qmlEngine.rootContext()->setContextProperty(QStringLiteral("testEngine"), &engine);
        qmlEngine.rootContext()->setContextProperty(QStringLiteral("testLyrics"), &lyrics);
        QQmlComponent component(&qmlEngine);
        component.setData(R"(
            import QtQuick
            import Baander.Screens
            NowPlayingScreen {
                width: 1412
                height: 972
                controller: QtObject {
                    readonly property real playingPosition: testEngine.position
                    function togglePlaying() { testEngine.togglePause(); }
                }
                playbackQueue: testQueue
                engine: testEngine
                nowPlaying: ({ kind: "song", id: testEngine.currentTrack.publicId, title: testEngine.currentTrack.title, playing: !testEngine.paused })
                lyricsModel: testLyrics
            }
        )", QUrl(QStringLiteral("qrc:/test/NowPlayingScreenTest.qml")));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        QScopedPointer<QObject> screen(component.create());
        QVERIFY2(screen != nullptr, qPrintable(component.errorString()));

        QQuickWindow window;
        window.resize(1412, 972);
        window.show();
        if (auto *item = qobject_cast<QQuickItem *>(screen.data())) item->setParentItem(window.contentItem());
        QTest::qWait(0);

        QObject *toggle = screen->findChild<QObject *>(QStringLiteral("nowPlayingToggle"));
        QVERIFY(toggle != nullptr);
        QCOMPARE(screen->property("currentLine").toInt(), -1);

        backend->emitPosition(12.0);
        QTRY_COMPARE(engine.position(), 12.0);
        QTRY_COMPARE(screen->property("currentLine").toInt(), 0);
        backend->emitPosition(25.0);
        QTRY_COMPARE(screen->property("currentLine").toInt(), 1);

        QQuickItem *secondLine = nullptr;
        QVERIFY(QMetaObject::invokeMethod(screen->property("lyricRepeater").value<QObject *>(), "itemAt",
                                          Q_RETURN_ARG(QQuickItem *, secondLine), Q_ARG(int, 1)));
        QVERIFY(secondLine != nullptr);
        QVERIFY(secondLine->property("current").toBool());

        QVERIFY(QMetaObject::invokeMethod(screen.data(), "toggle"));
        QTRY_VERIFY(engine.paused());
        QTRY_COMPARE(toggle->property("text").toString(), u"Play"_s);
        QVERIFY(QMetaObject::invokeMethod(screen.data(), "toggle"));
        QTRY_VERIFY(!engine.paused());
        QTRY_COMPARE(toggle->property("text").toString(), u"Pause"_s);

        // The page of the settings with the technical details says the output mode.
        engine.setAudioPreferences(transparentPreferences());
        QTRY_COMPARE(engine.outputMode(), u"bit-perfect"_s);
        backend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 44100, 2);
        QTRY_COMPARE(engine.outputMode(), u"processed"_s);
        backend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 48000, 2);
        QTRY_COMPARE(engine.outputMode(), u"bit-perfect"_s);

        engine.playAt(1);
        QTRY_COMPARE(queue.currentIndex(), 1);
        QTRY_COMPARE(engine.currentIndex(), 1);
        QObject *plainView = screen->property("plainView").value<QObject *>();
        QVERIFY(plainView != nullptr);
        QTRY_VERIFY(plainView->property("visible").toBool());
        QTRY_COMPARE(plainView->property("text").value<QObject *>()->property("text").toString(), u"Plain fallback line"_s);
        QCOMPARE(lyrics.songId(), u"song-2"_s);

        QVERIFY(QMetaObject::invokeMethod(screen->property("volumeButton").value<QObject *>(), "change", Q_ARG(double, -0.25)));
        QTRY_COMPARE(engine.volume(), 0.75);
        QCOMPARE(screen->findChild<QObject *>(QStringLiteral("nowPlayingVolume"))->property("text").toString(), u"Volume 75%"_s);
        QCOMPARE(backend->properties.value(QStringLiteral("volume")).toDouble(), 75.0);

        engine.stop();
    }
};

QTEST_MAIN(NowPlayingIntegrationTest)
#include "tst_now_playing_integration.moc"
