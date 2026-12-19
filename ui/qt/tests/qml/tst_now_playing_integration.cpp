#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/lyrics_model.h"
#include "core/playback_queue.h"
#include "playback/media_backend.h"
#include "playback/music_engine.h"

#include "../core/local_http_server.h"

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

class FakeMusicBackend : public MediaBackend
{
public:
    bool isAvailable() const override { return true; }

    bool initialize(const QMap<QString, QString> &options, QString *error) override
    {
        initializedOptions = options;
        properties.insert(QStringLiteral("volume"), 100.0);
        properties.insert(QStringLiteral("mute"), false);
        properties.insert(QStringLiteral("replaygain"), QStringLiteral("no"));
        properties.insert(QStringLiteral("audio-exclusive"), options.value(QStringLiteral("audio-exclusive")));
        if (options.contains(QStringLiteral("af"))) properties.insert(QStringLiteral("af"), options.value(QStringLiteral("af")));
        if (error) error->clear();
        return true;
    }

    bool load(const QString &url, double startSeconds, bool paused) override
    {
        playlistUrls = {url};
        playlistPos = 0;
        properties.insert(QStringLiteral("playlist-pos"), 0);
        properties.insert(QStringLiteral("playlist-count"), 1);
        position_ = startSeconds;
        paused_ = paused;
        emit fileLoaded();
        return true;
    }

    void stop() override
    {
        position_ = 0;
        paused_ = false;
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

    bool setPropertyString(const QString &name, const QString &value) override
    {
        if (name == QStringLiteral("volume")) properties.insert(name, value.toDouble());
        else properties.insert(name, value);
        emit propertyChanged(name, properties.value(name));
        return true;
    }

    bool command(const QStringList &arguments, QString *error) override
    {
        if (error) error->clear();
        if (arguments.size() >= 4 && arguments.at(0) == QStringLiteral("loadfile")) {
            if (arguments.at(2) == QStringLiteral("append")) {
                playlistUrls.append(arguments.value(1));
                properties.insert(QStringLiteral("playlist-count"), playlistUrls.size());
            }
            return true;
        }
        return true;
    }

    bool observeProperty(const QString &) override { return true; }
    QVariant property(const QString &name) const override { return properties.value(name); }

    void emitPosition(double position)
    {
        position_ = position;
        emit positionChanged(position_);
    }

    void setAudioFormat(const QString &format, int sampleRate = 48000, int channels = 2,
                        const QString &outputFormat = QString(), int outputRate = 0, int outputChannels = 0)
    {
        const QString resolvedOutputFormat = outputFormat.isEmpty() ? format : outputFormat;
        const int resolvedRate = outputRate > 0 ? outputRate : sampleRate;
        const int resolvedChannels = outputChannels > 0 ? outputChannels : channels;
        const QVariantMap input{
            {QStringLiteral("format"), format},
            {QStringLiteral("samplerate"), sampleRate},
            {QStringLiteral("channels"), channels == 2 ? QStringLiteral("stereo") : QStringLiteral("mono")},
            {QStringLiteral("channel-count"), channels},
        };
        const QVariantMap output{
            {QStringLiteral("format"), resolvedOutputFormat},
            {QStringLiteral("samplerate"), resolvedRate},
            {QStringLiteral("channels"), resolvedChannels == 2 ? QStringLiteral("stereo") : QStringLiteral("mono")},
            {QStringLiteral("channel-count"), resolvedChannels},
        };
        properties.insert(QStringLiteral("audio-params"), input);
        properties.insert(QStringLiteral("audio-out-params"), output);
        emit propertyChanged(QStringLiteral("audio-params"), input);
        emit propertyChanged(QStringLiteral("audio-out-params"), output);
    }

    QMap<QString, QString> initializedOptions;
    QMap<QString, QVariant> properties;
    QList<QString> playlistUrls;
    int playlistPos = 0;

private:
    double position_ = 0;
    double duration_ = 0;
    bool paused_ = false;
};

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
                objectName: "nowPlayingScreen"
                width: 1600
                height: 900
                playbackQueue: testQueue
                engine: testEngine
                lyricsModel: testLyrics
            }
        )", QUrl(QStringLiteral("qrc:/test/NowPlayingScreenTest.qml")));
        QVERIFY2(component.isReady(), qPrintable(component.errorString()));
        QScopedPointer<QObject> screen(component.create());
        QVERIFY2(screen != nullptr, qPrintable(component.errorString()));

        QQuickWindow window;
        window.resize(1600, 900);
        window.show();
        if (auto *item = qobject_cast<QQuickItem *>(screen.data())) item->setParentItem(window.contentItem());
        QTest::qWait(0);

        QObject *indicator = screen->findChild<QObject *>(QStringLiteral("outputModeIndicator"));
        QVERIFY(indicator != nullptr);
        QObject *playButton = screen->findChild<QObject *>(QStringLiteral("nowPlayingPlayPauseButton"));
        QVERIFY(playButton != nullptr);
        QObject *plainLyrics = screen->findChild<QObject *>(QStringLiteral("plainLyricsText"));
        QVERIFY(plainLyrics != nullptr);

        QCOMPARE(QQmlProperty(indicator, QStringLiteral("text")).read().toString(), u"Processed"_s);
        QTRY_COMPARE(QQmlProperty(screen.data(), QStringLiteral("activeLyricIndex")).read().toInt(), -1);

        backend->emitPosition(12.0);
        QTRY_COMPARE(engine.position(), 12.0);
        QTRY_COMPARE(QQmlProperty(screen.data(), QStringLiteral("activeLyricIndex")).read().toInt(), 0);
        QCOMPARE(lyrics.currentLine(), 0);

        backend->emitPosition(25.0);
        QTRY_COMPARE(QQmlProperty(screen.data(), QStringLiteral("activeLyricIndex")).read().toInt(), 1);

        QObject *repeater = screen->property("lyricsRepeater").value<QObject *>();
        QVERIFY(repeater != nullptr);
        QQuickItem *secondLine = nullptr;
        QVERIFY(QMetaObject::invokeMethod(repeater, "itemAt", Q_RETURN_ARG(QQuickItem *, secondLine),
                                          Q_ARG(int, 1)));
        QVERIFY(secondLine != nullptr);
        QVERIFY(QQmlProperty(secondLine, QStringLiteral("active")).read().toBool());

        QVERIFY(QMetaObject::invokeMethod(screen.data(), "togglePlayback"));
        QTRY_VERIFY(engine.paused());
        QTRY_COMPARE(QQmlProperty(playButton, QStringLiteral("text")).read().toString(), u"Play"_s);
        QVERIFY(QMetaObject::invokeMethod(screen.data(), "togglePlayback"));
        QTRY_VERIFY(!engine.paused());
        QTRY_COMPARE(QQmlProperty(playButton, QStringLiteral("text")).read().toString(), u"Pause"_s);

        engine.setAudioPreferences(transparentPreferences());
        QTRY_COMPARE(engine.outputMode(), u"bit-perfect"_s);
        QTRY_COMPARE(QQmlProperty(indicator, QStringLiteral("text")).read().toString(), u"Bit-perfect"_s);

        backend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 44100, 2);
        QTRY_COMPARE(engine.outputMode(), u"processed"_s);
        QTRY_COMPARE(QQmlProperty(indicator, QStringLiteral("text")).read().toString(), u"Processed"_s);
        backend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 48000, 2);
        QTRY_COMPARE(engine.outputMode(), u"bit-perfect"_s);
        QTRY_COMPARE(QQmlProperty(indicator, QStringLiteral("text")).read().toString(), u"Bit-perfect"_s);

        QVERIFY(QMetaObject::invokeMethod(screen.data(), "playQueueEntry", Q_ARG(QVariant, 1)));
        QTRY_COMPARE(queue.currentIndex(), 1);
        QTRY_COMPARE(engine.currentIndex(), 1);
        QTRY_VERIFY(QQmlProperty(plainLyrics, QStringLiteral("visible")).read().toBool());
        QTRY_COMPARE(QQmlProperty(plainLyrics, QStringLiteral("text")).read().toString(),
                     u"Plain fallback line"_s);
        QCOMPARE(lyrics.songId(), u"song-2"_s);

        QObject *volumeLabel = screen->findChild<QObject *>(QStringLiteral("nowPlayingVolume"));
        QVERIFY(volumeLabel != nullptr);
        QCOMPARE(QQmlProperty(volumeLabel, QStringLiteral("text")).read().toString(), u"Volume 100%"_s);
        QVERIFY(QMetaObject::invokeMethod(screen.data(), "adjustVolume", Q_ARG(QVariant, -0.25)));
        QTRY_COMPARE(engine.volume(), 0.75);
        QTRY_COMPARE(QQmlProperty(volumeLabel, QStringLiteral("text")).read().toString(),
                     u"Volume 75%"_s);
        QCOMPARE(backend->properties.value(QStringLiteral("volume")).toDouble(), 75.0);

        engine.stop();
    }
};

QTEST_MAIN(NowPlayingIntegrationTest)
#include "tst_now_playing_integration.moc"
