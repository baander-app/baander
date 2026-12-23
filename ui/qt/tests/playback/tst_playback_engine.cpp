#include "playback/video_playback_engine.h"

#include "core/api_client.h"
#include "core/file_key_store.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QDir>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QUrl>

#include <utility>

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

class FakeMediaBackend : public MediaBackend
{
public:
    struct LoadCall
    {
        QString url;
        double start = 0;
        bool paused = false;
    };

    bool isAvailable() const override { return true; }

    bool initialize(const QMap<QString, QString> &options, QString *error) override
    {
        initializedOptions = options;
        ++initializeCount;
        if (error) error->clear();
        return true;
    }

    bool load(const QString &url, double startSeconds, bool paused) override
    {
        loads.append(LoadCall{url, startSeconds, paused});
        position_ = startSeconds;
        paused_ = paused;
        if (loadsAtOnce) emit fileLoaded();
        return true;
    }

    void stop() override
    {
        ++stopCount;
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

    bool selectTrackByStreamIndex(const QString &type, int streamIndex) override
    {
        selections.append({type, streamIndex});
        return selectResult;
    }

    bool selectSubtitleTrack(int trackId) override
    {
        subtitleSelections.append(trackId);
        return selectResult;
    }

    bool addSubtitleFile(const QString &filePath, const QString &title, const QString &language) override
    {
        QFile file(filePath);
        QByteArray bytes;
        if (file.open(QIODevice::ReadOnly)) bytes = file.readAll();
        addedSubtitlePaths.append(filePath);
        addedSubtitleBytes.append(bytes);
        addedSubtitleTitles.append(title);
        addedSubtitleLanguages.append(language);
        return addSubtitleResult;
    }

    bool removeExternalSubtitles() override
    {
        ++removeSubtitleCalls;
        return true;
    }

    bool createRenderContext(mpv_render_param *) override
    {
        return !std::exchange(renderContextActive, true);
    }

    void destroyRenderContext() override
    {
        if (onDestroyRenderContext) onDestroyRenderContext();
        if (renderContextActive) ++renderContextDestroys;
        renderContextActive = false;
    }

    bool setPropertyString(const QString &name, const QString &value) override
    {
        properties.insert(name, value);
        return true;
    }

    bool observeProperty(const QString &name) override
    {
        observed.append(name);
        return true;
    }

    double position() const override { return position_; }
    double duration() const override { return duration_; }
    bool isPaused() const override { return paused_; }
    QVariantList tracks() const override { return trackList; }
    QString propertyString(const QString &name) const override { return properties.value(name); }
    double propertyDouble(const QString &, double fallback) const override { return fallback; }

    void emitPosition(double position)
    {
        position_ = position;
        emit positionChanged(position);
    }

    void emitDuration(double duration)
    {
        duration_ = duration;
        emit durationChanged(duration);
    }

    /** What mpv reports at the end of a file that keep-open leaves loaded. */
    void emitEof(double position)
    {
        position_ = position;
        emit positionChanged(position_);
        emit propertyChanged(u"eof-reached"_s, true);
    }

    void emitEndAt(double position, const QString &reason, double duration)
    {
        position_ = position;
        duration_ = duration;
        emit durationChanged(duration_);
        emit positionChanged(position_);
        emit endFile(reason);
    }

    QMap<QString, QString> initializedOptions;
    QMap<QString, QString> properties;
    QStringList observed;
    int initializeCount = 0;
    int stopCount = 0;
    bool loadsAtOnce = true;
    bool selectResult = true;
    bool addSubtitleResult = true;
    QList<LoadCall> loads;
    QList<QPair<QString, int>> selections;
    QList<int> subtitleSelections;
    QVariantList trackList;
    QList<QString> addedSubtitlePaths;
    QList<QByteArray> addedSubtitleBytes;
    QList<QString> addedSubtitleTitles;
    QList<QString> addedSubtitleLanguages;
    int removeSubtitleCalls = 0;
    int renderContextDestroys = 0;
    bool renderContextActive = false;
    std::function<void()> onDestroyRenderContext;

private:
    double position_ = 0;
    double duration_ = 0;
    bool paused_ = false;
};

struct EngineFixture
{
    QTemporaryDir directory;
    FileKeyStore keys;
    LocalHttpServer server;
    ApiClient api;
    VideoPlaybackEngine engine;
    FakeMediaBackend *backend = nullptr;

    explicit EngineFixture()
        : keys(directory.filePath(u"keys"_s))
    {
        const auto key = keys.create(u"key-a"_s);
        Q_ASSERT(key != nullptr);
        api.setBaseUrl(server.baseUrl());
        api.setClientId(u"baander_tv_device_001"_s);
        api.setDpopKey(key);
        TokenPair tokens;
        tokens.accessToken = u"access"_s;
        tokens.refreshToken = u"refresh"_s;
        tokens.expiresAt = QDateTime::currentDateTimeUtc().addSecs(3600);
        api.setTokens(tokens);

        auto fake = std::make_unique<FakeMediaBackend>();
        backend = fake.get();
        engine.setApiClient(&api);
        engine.setBackend(std::move(fake));
        engine.setRenderMode(VideoPlaybackEngine::VideoRenderMode::NativeWindow);
        engine.setMpvOptionOverrides({{QStringLiteral("vo"), QStringLiteral("null")},
                                      {QStringLiteral("ao"), QStringLiteral("null")}});
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = true;
        capabilities.vulkan = true;
        engine.setOutputCapabilities(capabilities);
    }
};

const baander::client::Delivery &delivery(EngineFixture &fixture)
{
    return fixture.engine.coreVideo().delivery().value();
}

QJsonObject requestBody(const LocalHttpServer::Request &request)
{
    return QJsonDocument::fromJson(request.body).object();
}

QJsonObject deliveryAnswer(const QString &requestId, const QString &url, const QJsonObject &selection = {})
{
    QJsonObject object{
        {u"kind"_s, u"original"_s},
        {u"url"_s, url},
        {u"requestId"_s, requestId},
        {u"reason"_s, QJsonValue::Null},
    };
    if (!selection.isEmpty()) object.insert(u"selection"_s, selection);
    return object;
}

VideoPlaybackRequest videoRequest(const QString &videoId = u"video-arrival"_s)
{
    VideoPlaybackRequest request;
    request.videoId = videoId;
    request.title = u"Arrival"_s;
    request.titleKind = u"movie"_s;
    request.titleId = u"movie-arrival"_s;
    request.requestId = u"11111111-1111-4111-8111-111111111111"_s;
    return request;
}

VideoPlaybackRequest fileRequest()
{
    VideoPlaybackRequest request = videoRequest();
    request.localFile = u"/home/member/Videos/Baander/Arrival.mp4"_s;
    request.downloadId = u"dl_arrival"_s;
    return request;
}

QJsonObject encodedDelivery(const QJsonObject &body, const QString &subtitleDelivery = {})
{
    QJsonObject object{
        {u"kind"_s, u"encoded"_s},
        {u"url"_s, QJsonValue::Null},
        {u"requestId"_s, body.value(u"requestId"_s).toString()},
        {u"jobId"_s, u"job-1"_s},
        {u"selection"_s, QJsonObject{
            {u"container"_s, u"mp4"_s}, {u"transport"_s, u"hls"_s},
            {u"videoStreamIndex"_s, 0}, {u"audioStreamIndex"_s, 2},
        }},
    };
    if (!subtitleDelivery.isEmpty()) object.insert(u"subtitleDelivery"_s, subtitleDelivery);
    return object;
}

QJsonObject readySign(const QJsonObject &body, double startTime = 0)
{
    return QJsonObject{
        {u"url"_s, u"https://cdn.baander.app/api/transcode/video-arrival/master.m3u8?set=job-1.1&exp=4102444800&sig=sig"_s},
        {u"requestId"_s, body.value(u"requestId"_s).toString()},
        {u"jobId"_s, u"job-1"_s},
        {u"jobIds"_s, QJsonArray{u"job-1"_s}},
        {u"sessionId"_s, u"session-1"_s},
        {u"generation"_s, 1},
        {u"revision"_s, 1},
        {u"position"_s, body.value(u"position"_s).toDouble()},
        {u"startTime"_s, startTime},
        {u"duration"_s, 3600},
        {u"ready"_s, true},
        {u"status"_s, u"running"_s},
        {u"renditionSet"_s, u"job-1.1"_s},
        {u"preparationStage"_s, QJsonValue::Null},
    };
}

QJsonObject preparingSign(const QJsonObject &body, const QString &stage)
{
    QJsonObject object = readySign(body);
    object.insert(u"url"_s, QJsonValue::Null);
    object.insert(u"startTime"_s, QJsonValue::Null);
    object.insert(u"duration"_s, QJsonValue::Null);
    object.insert(u"ready"_s, false);
    object.insert(u"renditionSet"_s, u""_s);
    object.insert(u"preparationStage"_s, stage);
    return object;
}

LocalHttpServer::Response originalDelivery(const LocalHttpServer::Request &request)
{
    return jsonResponse(200, deliveryAnswer(
        requestBody(request).value(u"requestId"_s).toString(),
        u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s));
}

QString sidecarKey(QChar digit)
{
    return QStringLiteral("x") + QString(32, digit);
}

QJsonObject sidecarDelivery(const QString &requestId, const QString &url, const QString &key,
                            const QString &delivery = QStringLiteral("independent"))
{
    QJsonObject object{
        {u"kind"_s, u"original"_s},
        {u"url"_s, url},
        {u"requestId"_s, requestId},
        {u"reason"_s, QJsonValue::Null},
        {u"selectedSubtitleKey"_s, key},
        {u"subtitleDelivery"_s, delivery},
    };
    return object;
}

QJsonObject sidecarGrant(const QString &videoId, const QString &key, const QString &format,
                         const QString &sourceRevision = QStringLiteral("src-1"))
{
    const QString path = QStringLiteral("/api/videos/%1/subtitle-assets/%2?principal=user-1&revision=rev-1&format=%3&sig=abc&exp=4102444800")
                             .arg(videoId, key, format);
    return QJsonObject{
        {u"url"_s, path},
        {u"sig"_s, u"abc"_s},
        {u"exp"_s, qint64{4102444800LL}},
        {u"revision"_s, format == u"font"_s ? u"rev-font"_s : u"rev-asset"_s},
        {u"sourceRevision"_s, sourceRevision},
        {u"format"_s, format},
        {u"mimeType"_s, format == u"font"_s ? u"font/ttf"_s
                                       : (format == u"ass"_s ? u"text/x-ssa"_s : u"text/vtt"_s)},
    };
}

} // namespace

class PlaybackEngineTest : public QObject
{
    Q_OBJECT

private slots:
    void hardwareDecodingOffAppliesFromTheNextStartInBothRenderModes_data()
    {
        QTest::addColumn<bool>("renderContext");
        QTest::addColumn<QString>("whenOn");
        QTest::newRow("native window") << false << u"auto"_s;
        QTest::newRow("render context") << true << u"auto-safe"_s;
    }

    void hardwareDecodingOffAppliesFromTheNextStartInBothRenderModes()
    {
        QFETCH(bool, renderContext);
        QFETCH(QString, whenOn);
        EngineFixture fixture;
        if (renderContext) {
            fixture.engine.setRenderMode(VideoPlaybackEngine::VideoRenderMode::RenderContext);
        }
        fixture.engine.play(videoRequest());
        QCOMPARE(fixture.backend->properties.value(u"hwdec"_s), whenOn);

        fixture.engine.setHardwareDecodingEnabled(false);
        QCOMPARE(fixture.backend->properties.value(u"hwdec"_s), whenOn);
        fixture.engine.play(videoRequest());
        QCOMPARE(fixture.backend->properties.value(u"hwdec"_s), u"no"_s);

        fixture.engine.setHardwareDecodingEnabled(true);
        fixture.engine.playPresentation(QUrl(u"https://baander.app/menu.mkv"_s), false, 1);
        QCOMPARE(fixture.backend->properties.value(u"hwdec"_s), whenOn);
        fixture.engine.setHardwareDecodingEnabled(false);
        fixture.engine.playPresentation(QUrl(u"https://baander.app/menu.mkv"_s), false, 2);
        QCOMPARE(fixture.backend->properties.value(u"hwdec"_s), u"no"_s);
    }

    void playsOriginalDeliveryWithResumeAndSelectsTracksByStreamIndex()
    {
        EngineFixture fixture;
        QJsonObject capturedDelivery;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                capturedDelivery = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    capturedDelivery.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s,
                    QJsonObject{{u"container"_s, u"matroska"_s}, {u"transport"_s, u"file"_s},
                                {u"videoStreamIndex"_s, 0}, {u"audioStreamIndex"_s, 2}}));
            }
            return jsonResponse(404, QJsonObject{{u"error"_s, u"not_found"_s}});
        });

        VideoPlaybackRequest request = videoRequest();
        request.startPosition = 2525;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.deliveryKind(), u"original"_s);

        const FakeMediaBackend::LoadCall load = fixture.backend->loads.first();
        QCOMPARE(load.url, u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s);
        QCOMPARE(load.start, 2525.0);
        QCOMPARE(load.paused, false);
        QCOMPARE(fixture.engine.position(), 2525.0);
        QCOMPARE(fixture.backend->selections.size(), 2);
        QCOMPARE(fixture.backend->selections.at(0).first, u"video"_s);
        QCOMPARE(fixture.backend->selections.at(0).second, 0);
        QCOMPARE(fixture.backend->selections.at(1).first, u"audio"_s);
        QCOMPARE(fixture.backend->selections.at(1).second, 2);

        QCOMPARE(fixture.backend->initializedOptions.value(u"vo"_s), u"null"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"ao"_s), u"null"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"demuxer-max-bytes"_s), u"67108864"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"demuxer-max-back-bytes"_s), u"8388608"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"cache-secs"_s), u"60"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"wayland-app-id"_s), u"app.baander"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"target-colorspace-hint"_s), u"yes"_s);
        QVERIFY(capturedDelivery.value(u"videoCodecs"_s).toArray().contains(u"hevc"_s));
        QVERIFY(capturedDelivery.value(u"videoCodecs"_s).toArray().contains(u"av1"_s));
        QVERIFY(capturedDelivery.value(u"videoCodecs"_s).toArray().contains(u"vvc"_s));
        QVERIFY(capturedDelivery.value(u"audioCodecs"_s).toArray().contains(u"truehd"_s));
        QVERIFY(capturedDelivery.value(u"audioCodecs"_s).toArray().contains(u"dts"_s));
        QCOMPARE(capturedDelivery.value(u"supportsHdr"_s).toBool(), true);
        QCOMPARE(capturedDelivery.value(u"maxBitDepth"_s).toInt(), 10);
        QCOMPARE(capturedDelivery.value(u"selectsTracksInFile"_s).toBool(), true);
    }

    void missingColorManagementPlaysSdrAndSaysSoInTheInformationLine()
    {
        EngineFixture fixture;
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = false;
        capabilities.vulkan = true;
        fixture.engine.setOutputCapabilities(capabilities);
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-hdr&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });

        fixture.engine.play(videoRequest(u"video-hdr"_s));
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"target-colorspace-hint"_s), u"no"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"gpu-api"_s), u"vulkan"_s);
        QCOMPARE(fixture.engine.outputRange(), u"SDR"_s);
        const QString line = fixture.engine.informationLine();
        QVERIFY(line.contains(u"SDR"_s));
        QVERIFY(line.contains(u"compositor colour management unavailable"_s));
    }

    void switchesRefreshRateToTwentyThreePointNineSevenSixAndRestoresOnStop()
    {
        EngineFixture fixture;
        QStringList commands;
        const QString output = QStringLiteral(
            "Output: 1 DP-2\n\tModes: 1:3840x2160@60.00*!  2:3840x2160@23.976  3:3840x2160@24.00\n");
        fixture.engine.setRefreshRateRunner([&](const QStringList &arguments) {
            commands.append(arguments.join(QLatin1Char(' ')));
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = output;
            return result;
        });
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        VideoPlaybackRequest request = videoRequest();
        request.frameRate = 24000.0 / 1001.0;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QVERIFY(commands.contains(u"-o"_s));
        QVERIFY(commands.contains(u"output.DP-2.mode.2"_s));
        QCOMPARE(fixture.engine.refreshRateSwitched(), true);
        QCOMPARE(fixture.engine.refreshRateHz(), 23.976);

        fixture.engine.stop();
        QVERIFY(commands.contains(u"output.DP-2.mode.1"_s));
        QCOMPARE(fixture.engine.refreshRateSwitched(), false);
        QCOMPARE(fixture.engine.state(), u"idle"_s);
    }

    void refreshRateMatchingSettingOffPreventsModeSwitch()
    {
        EngineFixture fixture;
        QFile configFile(fixture.directory.filePath(u"box.conf"_s));
        QVERIFY(configFile.open(QIODevice::WriteOnly | QIODevice::Truncate));
        configFile.write("server_url=https://baander.app\nrefresh_rate_matching=off\n");
        configFile.close();
        const BoxConfig boxConfig = BoxConfig::load(configFile.fileName());
        QVERIFY(boxConfig.isValid());
        QVERIFY(!boxConfig.refreshRateMatching());
        fixture.engine.applyBoxConfig(boxConfig);
        QVERIFY(!fixture.engine.refreshRateMatchingEnabled());
        QStringList commands;
        fixture.engine.setRefreshRateRunner([&](const QStringList &arguments) {
            commands.append(arguments.join(QLatin1Char(' ')));
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            result.standardOutput = u"Output: 1 DP-2\n\tModes: 1:3840x2160@60*  2:3840x2160@23.976\n"_s;
            return result;
        });
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        VideoPlaybackRequest request = videoRequest();
        request.frameRate = 24000.0 / 1001.0;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QCOMPARE(commands.size(), 0);
        QCOMPARE(fixture.engine.refreshRateSwitched(), false);
        fixture.engine.stop();
        QCOMPARE(commands.size(), 0);
    }

    void refreshRateSwitchesTheConfiguredDisplayAndRestoresOnStop()
    {
        EngineFixture fixture;
        QStringList commands;
        const QString outputs = QStringLiteral(
            "Output: 1 DP-2\n\tModes: 1:3840x2160@60.00*!  2:3840x2160@23.976\n"
            "Output: 2 HDMI-A-1\n\tModes: 1:1920x1080@60.00*!  2:1920x1080@24.00\n");
        fixture.engine.setDisplayId(u"HDMI-A-1"_s);
        fixture.engine.setRefreshRateRunner([&](const QStringList &arguments) {
            commands.append(arguments.join(QLatin1Char(' ')));
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = outputs;
            return result;
        });
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        VideoPlaybackRequest request = videoRequest();
        request.frameRate = 24.0;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QVERIFY2(commands.contains(u"output.HDMI-A-1.mode.2"_s), qPrintable(commands.join(u" | "_s)));
        QCOMPARE(fixture.engine.refreshRateHz(), 24.0);
        QVERIFY(fixture.engine.refreshRateSwitched());

        fixture.engine.stop();
        QVERIFY(commands.contains(u"output.HDMI-A-1.mode.1"_s));
        QVERIFY(!fixture.engine.refreshRateSwitched());
    }

    void playbackPlacesTheMpvWindowOnTheConfiguredDisplay()
    {
        EngineFixture fixture;
        fixture.engine.setDisplayId(u"HDMI-A-1"_s);
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QCOMPARE(fixture.backend->properties.value(u"fs-screen-name"_s), u"HDMI-A-1"_s);

        fixture.engine.setDisplayId(u"DP-2"_s);
        QCOMPARE(fixture.backend->properties.value(u"fs-screen-name"_s), u"DP-2"_s);
        fixture.engine.stop();
    }

    void aFilmGoesOnWhenItMovesBetweenTheWindowAndFullScreen()
    {
        EngineFixture fixture;
        fixture.engine.setMpvOptionOverrides({{u"ao"_s, u"null"_s}});
        QStringList steps;
        QObject::connect(&fixture.engine, &VideoPlaybackEngine::renderContextLeft, &fixture.engine, [&] {
            steps.append(u"free after "_s + fixture.backend->properties.value(u"vo"_s));
            fixture.engine.destroyRenderContext();
        });
        fixture.server.setHandler(originalDelivery);
        fixture.engine.setUsesRenderContext(true);
        QVERIFY(!fixture.engine.wantsRenderContext());

        // The window has no context before mpv runs, and mpv must not look for one that is not there.
        fixture.engine.play(videoRequest());
        QCOMPARE(fixture.backend->initializedOptions.value(u"vo"_s), u"null"_s);
        QVERIFY(fixture.engine.wantsRenderContext());
        QVERIFY(fixture.engine.createRenderContext(nullptr));
        fixture.engine.setRenderContextReady(true);
        QCOMPARE(fixture.backend->properties.value(u"vo"_s), u"libmpv"_s);
        QCOMPARE(fixture.backend->properties.value(u"hwdec"_s), u"auto-safe"_s);
        QCOMPARE(fixture.backend->properties.value(u"target-colorspace-hint"_s), u"no"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        QVERIFY(fixture.engine.selectAudioTrack(2));
        QVERIFY(fixture.engine.selectSubtitleTrack(3, u"danish"_s));
        fixture.engine.setVolume(0.4);
        fixture.engine.setSpeed(1.5);
        fixture.engine.setAudioOffsetMs(300);
        fixture.engine.setSubtitleOffsetMs(-200);
        fixture.engine.pause();
        fixture.backend->emitPosition(754.25);
        const auto selections = fixture.backend->selections;
        const auto properties = fixture.backend->properties;

        fixture.engine.setUsesRenderContext(false);
        QCOMPARE(steps, QStringList{u"free after null"_s});
        QCOMPARE(fixture.backend->renderContextDestroys, 1);
        QCOMPARE(fixture.backend->properties.value(u"vo"_s), u"gpu-next"_s);
        QCOMPARE(fixture.backend->properties.value(u"hwdec"_s), u"auto"_s);
        QCOMPARE(fixture.backend->properties.value(u"target-colorspace-hint"_s), u"yes"_s);
        QVERIFY(!fixture.engine.wantsRenderContext());

        fixture.engine.setUsesRenderContext(true);
        QCOMPARE(fixture.backend->properties.value(u"vo"_s), u"null"_s);
        QVERIFY(fixture.engine.createRenderContext(nullptr));
        fixture.engine.setRenderContextReady(true);

        // Everything else is as it was, in the same file and without another word to the server.
        QCOMPARE(fixture.backend->properties, properties);
        QCOMPARE(fixture.backend->selections, selections);
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        QVERIFY(fixture.backend->isPaused());
        QCOMPARE(fixture.engine.position(), 754.25);
        QCOMPARE(fixture.backend->loads.size(), 1);
        QCOMPARE(fixture.backend->initializeCount, 1);
        QCOMPARE(fixture.server.requests().size(), 1);
    }

    void mpvLeavesARenderContextBeforeItGoes()
    {
        EngineFixture fixture;
        fixture.engine.setMpvOptionOverrides({});
        fixture.engine.setUsesRenderContext(true);
        fixture.server.setHandler(originalDelivery);
        fixture.engine.play(videoRequest());
        QVERIFY(fixture.engine.createRenderContext(nullptr));
        fixture.engine.setRenderContextReady(true);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        // The window is hidden.
        fixture.engine.setRenderContextReady(false);
        QCOMPARE(fixture.backend->properties.value(u"vo"_s), u"null"_s);
        fixture.engine.destroyRenderContext();
        QVERIFY(fixture.engine.createRenderContext(nullptr));
        fixture.engine.setRenderContextReady(true);
        QCOMPARE(fixture.backend->properties.value(u"vo"_s), u"libmpv"_s);

        // The window is destroyed, and its scene graph with it, before anything else hears of it.
        QString outputAtTheEnd;
        fixture.backend->onDestroyRenderContext = [&] { outputAtTheEnd = fixture.backend->properties.value(u"vo"_s); };
        fixture.engine.destroyRenderContext();
        QCOMPARE(outputAtTheEnd, u"null"_s);
        fixture.engine.setRenderContextReady(false);
        QCOMPARE(fixture.backend->properties.value(u"vo"_s), u"null"_s);
        QCOMPARE(fixture.backend->loads.size(), 1);
    }

    void withoutAWindowOfItsOwnMpvStaysInTheRenderContext()
    {
        EngineFixture fixture;
        QSignalSpy changed(&fixture.engine, &VideoPlaybackEngine::renderModeChanged);
        QVERIFY(fixture.engine.isNativeWindowPossible());
        fixture.engine.setNativeWindowPossible(false);
        QCOMPARE(changed.size(), 1);
        QVERIFY(fixture.engine.usesRenderContext());
        fixture.engine.setUsesRenderContext(false);
        QVERIFY(fixture.engine.usesRenderContext());
        fixture.engine.setNativeWindowPossible(true);
        fixture.engine.setUsesRenderContext(false);
        QVERIFY(!fixture.engine.usesRenderContext());
    }

    void theInformationLineSaysHdrOnlyWhileTheScreenShowsIt()
    {
        EngineFixture fixture;
        fixture.server.setHandler(originalDelivery);
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const auto range = [&](const QString &film, const QString &screen) {
            emit fixture.backend->propertyChanged(u"video-params"_s, QVariantMap{{u"gamma"_s, film}});
            emit fixture.backend->propertyChanged(u"video-target-params"_s, QVariantMap{{u"gamma"_s, screen}});
            return fixture.engine.outputRange();
        };
        QCOMPARE(range(u"bt.1886"_s, u"pq"_s), u"SDR"_s);
        QVERIFY(fixture.engine.informationLine().startsWith(u"SDR · "_s));
        QCOMPARE(range(u"pq"_s, u"bt.1886"_s), u"SDR"_s);
        QSignalSpy changed(&fixture.engine, &VideoPlaybackEngine::informationLineChanged);
        QCOMPARE(range(u"pq"_s, u"pq"_s), u"HDR"_s);
        QVERIFY(changed.size() > 0);
        QVERIFY(fixture.engine.informationLine().startsWith(u"HDR · "_s));

        fixture.engine.setUsesRenderContext(true);
        QCOMPARE(fixture.engine.outputRange(), u"SDR"_s);
        QVERIFY(fixture.engine.informationLine().startsWith(u"SDR · "_s));
    }

    void theEndOfAnEncodedSessionIsOverWhenTheServerHasAnswered()
    {
        EngineFixture fixture;
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            const QJsonObject body = requestBody(request);
            if (request.path == "/api/stream/delivery") return jsonResponse(200, encodedDelivery(body));
            if (request.path == "/api/stream/sign") return jsonResponse(200, readySign(body));
            return jsonResponse(200, QJsonObject{});
        });
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QVERIFY(!fixture.engine.isReleasing());
        QSignalSpy released(&fixture.engine, &VideoPlaybackEngine::released);
        fixture.engine.stop();
        QVERIFY(fixture.engine.isReleasing());
        QTRY_COMPARE(released.size(), 1);
        QVERIFY(!fixture.engine.isReleasing());
        QCOMPARE(fixture.server.requests().last().method, "DELETE");
        QCOMPARE(fixture.server.requests().last().path, "/api/transcode/sessions/session-1");
    }

    void encodedStreamShowsSourceDurationAndSeeksThroughTheServer()
    {
        EngineFixture fixture;
        QList<QJsonObject> signBodies;
        QList<QJsonObject> controls;
        int signs = 0;
        int postSeekPolls = 0;
        bool seekAccepted = false;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, QJsonObject{
                    {u"kind"_s, u"encoded"_s},
                    {u"url"_s, QJsonValue::Null},
                    {u"requestId"_s, body.value(u"requestId"_s).toString()},
                    {u"jobId"_s, u"job-seek"_s},
                    {u"selection"_s, QJsonObject{
                        {u"container"_s, u"mp4"_s}, {u"transport"_s, u"hls"_s},
                        {u"videoStreamIndex"_s, 0}, {u"audioStreamIndex"_s, 2},
                    }},
                });
            }
            if (request.path == "/api/stream/sign") {
                ++signs;
                const QJsonObject body = requestBody(request);
                signBodies.append(body);
                QJsonObject answer{
                    {u"requestId"_s, body.value(u"requestId"_s).toString()},
                    {u"jobId"_s, u"job-seek"_s},
                    {u"jobIds"_s, QJsonArray{u"job-seek"_s}},
                    {u"sessionId"_s, u"session-seek"_s},
                    {u"generation"_s, 1},
                    {u"revision"_s, 1},
                    {u"position"_s, 0},
                    {u"startTime"_s, 0},
                    {u"duration"_s, 3600},
                    {u"ready"_s, true},
                    {u"status"_s, u"running"_s},
                    {u"renditionSet"_s, u"job-seek.1"_s},
                    {u"url"_s, u"https://cdn.baander.app/api/transcode/video-arrival/master.m3u8?set=job-seek.1&exp=4102444800&sig=sig1"_s},
                };
                if (body.value(u"refresh"_s).toBool() && seekAccepted) {
                    ++postSeekPolls;
                    if (postSeekPolls == 1) {
                        answer.insert(u"generation"_s, 2);
                        answer.insert(u"revision"_s, 2);
                        answer.insert(u"position"_s, 1200);
                        answer.insert(u"startTime"_s, QJsonValue::Null);
                        answer.insert(u"duration"_s, QJsonValue::Null);
                        answer.insert(u"ready"_s, false);
                        answer.insert(u"renditionSet"_s, u""_s);
                        answer.insert(u"url"_s, QJsonValue::Null);
                    } else {
                        answer.insert(u"generation"_s, 2);
                        answer.insert(u"revision"_s, 2);
                        answer.insert(u"position"_s, 1200);
                        answer.insert(u"startTime"_s, 1180);
                        answer.insert(u"renditionSet"_s, u"job-seek.2"_s);
                        answer.insert(u"url"_s, u"https://cdn.baander.app/api/transcode/video-arrival/master.m3u8?set=job-seek.2&exp=4102444800&sig=sig2"_s);
                    }
                }
                return jsonResponse(200, answer);
            }
            if (request.path == "/api/transcode/sessions/session-seek/position") {
                const QJsonObject body = requestBody(request);
                controls.append(body);
                if (body.value(u"action"_s).toString() == u"seek"_s) seekAccepted = true;
                return jsonResponse(200, QJsonObject{
                    {u"status"_s, u"ok"_s},
                    {u"position"_s, body.value(u"position"_s).toDouble()},
                });
            }
            if (request.method == "DELETE" && request.path == "/api/transcode/sessions/session-seek") {
                return jsonResponse(200, QJsonObject{{u"message"_s, u"Session cancelled."_s}});
            }
            return jsonResponse(404, QJsonObject{});
        });

        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.duration(), 3600.0);

        // mpv reads the growing EVENT playlist and reports only the published segments.
        fixture.backend->emitDuration(63);
        QCOMPARE(fixture.engine.duration(), 3600.0);
        fixture.backend->emitPosition(30);
        QCOMPARE(fixture.engine.position(), 30.0);

        fixture.engine.seek(1200);
        QCOMPARE(fixture.engine.position(), 1200.0);
        QCOMPARE(fixture.engine.state(), u"loading"_s);
        QTRY_COMPARE(controls.size(), 1);
        QCOMPARE(controls.first().value(u"action"_s).toString(), u"seek"_s);
        QCOMPARE(controls.first().value(u"position"_s).toDouble(), 1200.0);
        QVERIFY(!controls.first().value(u"requestId"_s).toString().isEmpty());

        QTRY_COMPARE(fixture.backend->loads.size(), 2);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const FakeMediaBackend::LoadCall second = fixture.backend->loads.at(1);
        QVERIFY(second.url.contains(u"set=job-seek.2"_s));
        QCOMPARE(second.start, 20.0);
        QCOMPARE(fixture.engine.position(), 1200.0);
        QCOMPARE(fixture.engine.duration(), 3600.0);
        QVERIFY(signBodies.last().value(u"refresh"_s).toBool());
        QCOMPARE(signBodies.last().value(u"jobIds"_s).toArray().at(0).toString(), u"job-seek"_s);

        fixture.backend->emitDuration(84);
        QCOMPARE(fixture.engine.duration(), 3600.0);
        QVERIFY(signs >= 3);
    }

    void replacingTheFileOfAPausedTitleDoesNotEndIt()
    {
        EngineFixture fixture;
        QStringList actions;
        fixture.engine.setProgressSender([&](const QString &, const QJsonObject &body,
                                             std::function<void(bool, const QString &)> done) {
            actions.append(body.value(u"action"_s).toString());
            done(true, {});
        });
        fixture.server.setHandler(originalDelivery);
        QSignalSpy finished(&fixture.engine, &VideoPlaybackEngine::finished);
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.backend->emitDuration(3600);
        fixture.backend->emitPosition(300);
        fixture.engine.pause();
        emit fixture.backend->endFile(u"stop"_s);
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        QCOMPARE(fixture.engine.position(), 300.0);
        QCOMPARE(finished.size(), 0);
        QTRY_COMPARE(actions, QStringList{u"pause"_s});
    }

    void aSubtitleChosenBeforeTheTracksAreKnownIsSelectedWithThem()
    {
        EngineFixture fixture;
        fixture.engine.setApiClient(nullptr);
        VideoPlaybackRequest request = fileRequest();
        request.subtitleStreamIndex = 3;
        fixture.backend->selectResult = false;
        fixture.engine.play(request);
        fixture.backend->selections.clear();
        fixture.backend->selectResult = true;
        emit fixture.backend->tracksChanged({});
        QCOMPARE(fixture.backend->selections, (QList<QPair<QString, int>>{{u"sub"_s, 3}}));
        emit fixture.backend->tracksChanged({});
        QCOMPARE(fixture.backend->selections.size(), 1);
    }

    void stoppingAFileKeepsWhereItWasLeft()
    {
        EngineFixture fixture;
        fixture.engine.setApiClient(nullptr);
        QSignalSpy progressed(&fixture.engine, &VideoPlaybackEngine::fileProgressed);
        fixture.engine.play(fileRequest());
        fixture.backend->emitPosition(70);
        fixture.engine.stop();
        QCOMPARE(progressed.size(), 1);
        QCOMPARE(progressed.first().at(1).toDouble(), 70.0);

        // A disc menu's own video afterwards is not the file.
        fixture.engine.playPresentation(QUrl(u"baander://menu"_s), false, 1);
        QVERIFY(!fixture.engine.playsLocalFile());
        fixture.backend->emitPosition(5);
        fixture.engine.stop();
        QCOMPARE(progressed.size(), 1);
    }

    void sidecarSubtitleLoadsWithFontsOffsetAndReplacesOldTrack()
    {
        EngineFixture fixture;
        const QString key1 = sidecarKey(QChar('1'));
        const QString key2 = sidecarKey(QChar('2'));
        QJsonObject capturedDelivery;
        QStringList signPaths;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            const QString path = QString::fromUtf8(request.path);
            if (path == u"/api/stream/delivery"_s) {
                capturedDelivery = requestBody(request);
                return jsonResponse(200, sidecarDelivery(
                    capturedDelivery.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/media.m3u8?exp=4102444800"_s, key1));
            }
            if (request.method == "POST" && path.endsWith(u"/sign"_s)) {
                signPaths.append(path);
                if (path.contains(u"/"_s + key1 + u"/"_s)) {
                    return jsonResponse(200, sidecarGrant(u"video-sub"_s, key1, u"ass"_s));
                }
                if (path.contains(u"/"_s + key2 + u"/"_s)) {
                    return jsonResponse(200, sidecarGrant(u"video-sub"_s, key2, u"vtt"_s));
                }
                if (path.contains(u"/f5/"_s)) {
                    return jsonResponse(200, sidecarGrant(u"video-sub"_s, u"f5"_s, u"font"_s));
                }
                return jsonResponse(404, QJsonObject{});
            }
            if (request.method == "GET") {
                if (path.endsWith(u"/"_s + key1)) {
                    return LocalHttpServer::Response{
                        200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("text/x-ssa")}},
                        QByteArrayLiteral("[Script Info]\nTitle: sidecar\n")};
                }
                if (path.endsWith(u"/"_s + key2)) {
                    return LocalHttpServer::Response{
                        200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("text/vtt")}},
                        QByteArrayLiteral("WEBVTT\n\n00:01.000 --> 00:02.000\nSidecar\n")};
                }
                if (path.endsWith(u"/f5"_s)) {
                    return LocalHttpServer::Response{
                        200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("font/ttf")}},
                        QByteArrayLiteral("FONTBYTES")};
                }
            }
            return jsonResponse(404, QJsonObject{});
        });

        VideoPlaybackRequest request = videoRequest(u"video-sub"_s);
        request.selectedSubtitleKey = key1;
        request.subtitleFontKeys = QStringList{u"f5"_s};
        request.subtitleTitle = u"English"_s;
        request.subtitleLanguage = u"en"_s;
        request.subtitleOffsetMs = 750;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->addedSubtitlePaths.size(), 1);
        QCOMPARE(capturedDelivery.value(u"selectedSubtitleKey"_s).toString(), key1);
        QVERIFY(!capturedDelivery.contains(u"selectedSubtitleRevision"_s));
        QCOMPARE(capturedDelivery.value(u"subtitleOffsetMs"_s).toInt(), 750);

        QCOMPARE(fixture.backend->initializedOptions.value(u"sub-ass-override"_s), u"no"_s);
        QCOMPARE(fixture.backend->properties.value(u"sub-delay"_s), u"0.750"_s);
        const QString fontsDir = fixture.backend->properties.value(u"sub-fonts-dir"_s);
        QVERIFY(!fontsDir.isEmpty());
        QFile fontFile(QDir(fontsDir).filePath(u"f5.ttf"_s));
        QVERIFY(fontFile.open(QIODevice::ReadOnly));
        QCOMPARE(fontFile.readAll(), QByteArrayLiteral("FONTBYTES"));
        fontFile.close();
        QCOMPARE(fixture.backend->addedSubtitleTitles.first(), u"English"_s);
        QCOMPARE(fixture.backend->addedSubtitleLanguages.first(), u"en"_s);
        QCOMPARE(fixture.backend->addedSubtitleBytes.first(), QByteArrayLiteral("[Script Info]\nTitle: sidecar\n"));
        const QString firstPath = fixture.backend->addedSubtitlePaths.first();
        QVERIFY(QFile::exists(firstPath));
        QVERIFY(signPaths.contains(u"/api/videos/video-sub/subtitle-assets/"_s + key1 + u"/sign"_s));
        QVERIFY(signPaths.contains(u"/api/videos/video-sub/subtitle-assets/f5/sign"_s));

        QVERIFY(fixture.engine.selectSubtitleTrack(-1, key2, {}, u"Dansk"_s, u"da"_s));
        QTRY_COMPARE(fixture.backend->addedSubtitlePaths.size(), 2);
        QVERIFY(signPaths.contains(u"/api/videos/video-sub/subtitle-assets/"_s + key2 + u"/sign"_s));
        QVERIFY(fixture.backend->removeSubtitleCalls >= 1);
        QVERIFY(!QFile::exists(firstPath));
        const QString secondPath = fixture.backend->addedSubtitlePaths.last();
        QVERIFY(QFile::exists(secondPath));
        QCOMPARE(fixture.backend->addedSubtitleBytes.last(), QByteArrayLiteral("WEBVTT\n\n00:01.000 --> 00:02.000\nSidecar\n"));
        QCOMPARE(fixture.backend->addedSubtitleTitles.last(), u"Dansk"_s);
        QCOMPARE(fixture.backend->addedSubtitleLanguages.last(), u"da"_s);
        QCOMPARE(fixture.backend->properties.value(u"sub-delay"_s), u"0.750"_s);

        const int removalsBeforeOff = fixture.backend->removeSubtitleCalls;
        QVERIFY(fixture.engine.selectSubtitleTrack(-1, QString()));
        QTRY_VERIFY(fixture.backend->removeSubtitleCalls > removalsBeforeOff);
        QVERIFY(!QFile::exists(secondPath));
        QVERIFY(delivery(fixture).selectedSubtitleKey.empty());
    }

    void embeddedAndSidecarSelectionsSwitchWithoutLosingEmbedded()
    {
        EngineFixture fixture;
        const QString key = sidecarKey(QChar('3'));
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            const QString path = QString::fromUtf8(request.path);
            if (path == u"/api/stream/delivery"_s) {
                const QJsonObject body = requestBody(request);
                QJsonObject answer{
                    {u"kind"_s, u"original"_s},
                    {u"url"_s, u"https://media.baander.app/media.m3u8?exp=4102444800"_s},
                    {u"requestId"_s, body.value(u"requestId"_s).toString()},
                    {u"selectedSubtitleKey"_s, body.value(u"selectedSubtitleKey"_s).toString()},
                    {u"subtitleDelivery"_s, u"independent"_s},
                };
                return jsonResponse(200, answer);
            }
            if (request.method == "POST" && path == u"/api/videos/video-sub/subtitle-assets/"_s + key + u"/sign"_s) {
                return jsonResponse(200, sidecarGrant(u"video-sub"_s, key, u"vtt"_s));
            }
            if (request.method == "GET" && path == u"/api/videos/video-sub/subtitle-assets/"_s + key) {
                return LocalHttpServer::Response{
                    200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("text/vtt")}},
                    QByteArrayLiteral("WEBVTT\n")};
            }
            return jsonResponse(404, QJsonObject{});
        });
        VideoPlaybackRequest request = videoRequest(u"video-sub"_s);
        request.selectedSubtitleKey = u"s4"_s;
        request.subtitleStreamIndex = 4;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QVERIFY(fixture.backend->selections.contains(qMakePair(u"sub"_s, 4)));

        QVERIFY(fixture.engine.selectSubtitleTrack(-1, key, {}, u"English"_s, u"en"_s));
        QTRY_COMPARE(fixture.backend->addedSubtitlePaths.size(), 1);
        QVERIFY(fixture.backend->subtitleSelections.contains(-1));
        QCOMPARE(delivery(fixture).selectedSubtitleKey, key.toStdString());
        const QString path = fixture.backend->addedSubtitlePaths.first();
        QVERIFY(QFile::exists(path));

        QVERIFY(fixture.engine.selectSubtitleTrack(4, u"s4"_s));
        QTRY_VERIFY(fixture.backend->removeSubtitleCalls >= 1);
        QVERIFY(!QFile::exists(path));
        QCOMPARE(fixture.backend->selections.last(), qMakePair(u"sub"_s, 4));
        QCOMPARE(delivery(fixture).selectedSubtitleKey, "s4");

        QVERIFY(fixture.engine.selectSubtitleTrack(-1, QString()));
        QCOMPARE(fixture.backend->subtitleSelections.last(), -1);
    }

    void aSidecarThatCannotBeShownLeavesTheVideoPlaying()
    {
        {
            EngineFixture fixture;
            const QString key = sidecarKey(QChar('6'));
            fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
                const QString path = QString::fromUtf8(request.path);
                if (path == u"/api/stream/delivery"_s) {
                    const QJsonObject body = requestBody(request);
                    return jsonResponse(200, sidecarDelivery(
                        body.value(u"requestId"_s).toString(),
                        u"https://media.baander.app/media.m3u8?exp=4102444800"_s, key));
                }
                return jsonResponse(404, QJsonObject{{u"error"_s, QJsonObject{{u"message"_s, u"unavailable"_s}}}});
            });
            QSignalSpy errors(&fixture.engine, &VideoPlaybackEngine::errorOccurred);
            QSignalSpy subtitleFailures(&fixture.engine, &VideoPlaybackEngine::subtitleFailed);
            VideoPlaybackRequest request = videoRequest(u"video-sub"_s);
            request.selectedSubtitleKey = key;
            fixture.engine.play(request);
            QTRY_COMPARE(subtitleFailures.size(), 1);
            QVERIFY2(subtitleFailures.first().first().toString().contains(u"unavailable"_s),
                     qPrintable(subtitleFailures.first().first().toString()));
            QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
            QCOMPARE(errors.size(), 0);
            QCOMPARE(delivery(fixture).subtitleDelivery, "off");
            QVERIFY(delivery(fixture).selectedSubtitleKey.empty());
        }
        {
            EngineFixture fixture;
            const QString key = sidecarKey(QChar('7'));
            fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
                const QString path = QString::fromUtf8(request.path);
                if (path == u"/api/stream/delivery"_s) {
                    const QJsonObject body = requestBody(request);
                    return jsonResponse(200, sidecarDelivery(
                        body.value(u"requestId"_s).toString(),
                        u"https://media.baander.app/media.m3u8?exp=4102444800"_s, key));
                }
                if (request.method == "POST" && path.endsWith(u"/sign"_s)) {
                    return jsonResponse(200, sidecarGrant(u"video-sub"_s, key, u"vtt"_s));
                }
                return LocalHttpServer::Response{500, {}, QByteArrayLiteral("failed")};
            });
            VideoPlaybackRequest request = videoRequest(u"video-sub"_s);
            request.selectedSubtitleKey = key;
            QSignalSpy subtitleFailures(&fixture.engine, &VideoPlaybackEngine::subtitleFailed);
            fixture.engine.play(request);
            QTRY_COMPARE(subtitleFailures.size(), 1);
            QVERIFY2(subtitleFailures.first().first().toString().contains(u"preparation failed"_s),
                     qPrintable(subtitleFailures.first().first().toString()));
            QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        }
        {
            EngineFixture fixture;
            const QString key = sidecarKey(QChar('8'));
            fixture.backend->addSubtitleResult = false;
            fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
                const QString path = QString::fromUtf8(request.path);
                if (path == u"/api/stream/delivery"_s) {
                    const QJsonObject body = requestBody(request);
                    return jsonResponse(200, sidecarDelivery(
                        body.value(u"requestId"_s).toString(),
                        u"https://media.baander.app/media.m3u8?exp=4102444800"_s, key));
                }
                if (request.method == "POST" && path.endsWith(u"/sign"_s)) {
                    return jsonResponse(200, sidecarGrant(u"video-sub"_s, key, u"vtt"_s));
                }
                if (request.method == "GET") {
                    return LocalHttpServer::Response{
                        200, {{QByteArrayLiteral("Content-Type"), QByteArrayLiteral("text/vtt")}},
                        QByteArrayLiteral("WEBVTT\n")};
                }
                return jsonResponse(404, QJsonObject{});
            });
            VideoPlaybackRequest request = videoRequest(u"video-sub"_s);
            request.selectedSubtitleKey = key;
            QSignalSpy subtitleFailures(&fixture.engine, &VideoPlaybackEngine::subtitleFailed);
            fixture.engine.play(request);
            QTRY_COMPARE(subtitleFailures.size(), 1);
            QVERIFY2(subtitleFailures.first().first().toString().contains(u"could not be loaded"_s),
                     qPrintable(subtitleFailures.first().first().toString()));
            QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        }
    }

    void presentationPlaysLoopsEndsFailsAndSuppressesProgress()
    {
        EngineFixture fixture;
        QList<QJsonObject> reports;
        fixture.engine.setProgressSender([&](const QString &, const QJsonObject &body,
                                             std::function<void(bool, const QString &)> done) {
            reports.append(body);
            if (done) done(true, {});
        });
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == u"/api/stream/delivery"_s) {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/media.m3u8?exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.backend->emitPosition(5);
        QTest::qWait(20);
        reports.clear();

        QSignalSpy ended(&fixture.engine, &VideoPlaybackEngine::presentationEnded);
        QSignalSpy failed(&fixture.engine, &VideoPlaybackEngine::presentationFailed);
        QSignalSpy finished(&fixture.engine, &VideoPlaybackEngine::finished);
        fixture.engine.playPresentation(QUrl::fromLocalFile(u"/tmp/menu.mp4"_s), false, 7);
        QTRY_COMPARE(fixture.backend->loads.size(), 2);
        QCOMPARE(fixture.engine.presentationActive(), true);
        QCOMPARE(fixture.engine.presentationSequence(), 7);
        QCOMPARE(fixture.engine.presentationLoop(), false);
        QCOMPARE(fixture.backend->loads.last().url, u"/tmp/menu.mp4"_s);
        QCOMPARE(fixture.backend->properties.value(u"loop-file"_s), u"no"_s);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        fixture.backend->emitPosition(3);
        QTest::qWait(20);
        QVERIFY(reports.isEmpty());
        fixture.backend->emitEndAt(4, u"eof"_s, 4);
        QTRY_COMPARE(ended.count(), 1);
        QCOMPARE(ended.first().at(0).toInt(), 7);
        QCOMPARE(finished.count(), 0);
        QCOMPARE(fixture.engine.state(), u"ended"_s);

        fixture.engine.playPresentation(QUrl::fromLocalFile(u"/tmp/loop.mp4"_s), true, 8);
        QTRY_COMPARE(fixture.backend->loads.size(), 3);
        QCOMPARE(fixture.backend->properties.value(u"loop-file"_s), u"inf"_s);
        QCOMPARE(fixture.engine.presentationLoop(), true);
        fixture.backend->emitEndAt(4, u"eof"_s, 4);
        QTest::qWait(20);
        QCOMPARE(ended.count(), 1);
        QCOMPARE(fixture.engine.state(), u"playing"_s);

        const int stopsBeforeFailure = fixture.backend->stopCount;
        fixture.backend->emitEndAt(1, u"error"_s, 4);
        QTRY_COMPARE(failed.count(), 1);
        QCOMPARE(failed.first().at(0).toInt(), 8);
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(fixture.engine.presentationActive(), false);
        QVERIFY(fixture.backend->stopCount > stopsBeforeFailure);

        fixture.engine.playPresentation(QUrl::fromLocalFile(u"/tmp/again.mp4"_s), false, 9);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.engine.stop();
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(fixture.engine.presentationActive(), false);
        QCOMPARE(fixture.backend->properties.value(u"loop-file"_s), u"no"_s);
    }

    void volumeMapsToOneHundredAcrossEpisodesAndIdle()
    {
        EngineFixture fixture;
        QCOMPARE(fixture.engine.volume(), 1.0);
        fixture.engine.setVolume(0.35);
        QCOMPARE(fixture.engine.volume(), 0.35);
        QCOMPARE(fixture.backend->properties.value(u"volume"_s), u"35.0000"_s);

        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        QSignalSpy volumeSpy(&fixture.engine, &VideoPlaybackEngine::volumeChanged);
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.backend->properties.value(u"volume"_s), u"35.0000"_s);

        fixture.engine.setVolume(0.5);
        QCOMPARE(volumeSpy.count(), 1);
        QCOMPARE(fixture.backend->properties.value(u"volume"_s), u"50.0000"_s);

        fixture.engine.stop();
        QTRY_COMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(fixture.engine.volume(), 0.5);

        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 2);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.backend->properties.value(u"volume"_s), u"50.0000"_s);

        fixture.engine.setVolume(2.0);
        QCOMPARE(fixture.engine.volume(), 1.0);
        QCOMPARE(fixture.backend->properties.value(u"volume"_s), u"100.0000"_s);
        fixture.engine.setVolume(-1.0);
        QCOMPARE(fixture.engine.volume(), 0.0);
        QCOMPARE(fixture.backend->properties.value(u"volume"_s), u"0.0000"_s);
        fixture.engine.stop();
    }

    void togglingRefreshRateMatchingLiveSwitchesAndRestoresTheCurrentVideo()
    {
        EngineFixture fixture;
        QStringList commands;
        const QString output = QStringLiteral(
            "Output: 1 DP-2\n\tModes: 1:3840x2160@60.00*!  2:3840x2160@23.976  3:3840x2160@24.00\n");
        fixture.engine.setRefreshRateRunner([&](const QStringList &arguments) {
            commands.append(arguments.join(QLatin1Char(' ')));
            CommandResult result;
            result.started = true;
            result.exitCode = 0;
            if (arguments == QStringList{QStringLiteral("-o")}) result.standardOutput = output;
            return result;
        });
        fixture.engine.setRefreshRateMatchingEnabled(false);
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                const QJsonObject body = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    body.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-arrival&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        VideoPlaybackRequest request = videoRequest();
        request.frameRate = 24000.0 / 1001.0;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QVERIFY(commands.isEmpty());
        QCOMPARE(fixture.engine.refreshRateSwitched(), false);

        fixture.engine.setRefreshRateMatchingEnabled(true);
        QVERIFY(commands.contains(u"output.DP-2.mode.2"_s));
        QCOMPARE(fixture.engine.refreshRateSwitched(), true);
        QCOMPARE(fixture.engine.refreshRateHz(), 23.976);

        fixture.engine.setRefreshRateMatchingEnabled(false);
        QVERIFY(commands.contains(u"output.DP-2.mode.1"_s));
        QCOMPARE(fixture.engine.refreshRateSwitched(), false);
        QCOMPARE(fixture.engine.refreshRateHz(), 0);
        fixture.engine.stop();
    }

    void aStartWaitsFromTheRequestUntilTheFirstFrame()
    {
        EngineFixture fixture;
        int signs = 0;
        bool ready = false;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            const QJsonObject body = requestBody(request);
            if (request.path == "/api/stream/delivery") return jsonResponse(200, encodedDelivery(body));
            if (request.path == "/api/stream/sign") {
                ++signs;
                return jsonResponse(200, ready ? readySign(body) : preparingSign(body, u"producing"_s));
            }
            return jsonResponse(200, QJsonObject{});
        });
        QVERIFY(fixture.engine.waiting().isEmpty());
        fixture.engine.awaitStart(90);
        const QVariantMap asked = fixture.engine.waiting();
        QCOMPARE(asked.value(u"cause"_s).toString(), u"start"_s);
        QCOMPARE(asked.value(u"target"_s).toDouble(), 90.0);
        QTest::qWait(5);
        VideoPlaybackRequest request = videoRequest();
        request.startPosition = 90;
        fixture.engine.play(request);
        QCOMPARE(fixture.engine.waiting().value(u"startedAt"_s), asked.value(u"startedAt"_s));
        QTRY_COMPARE(fixture.engine.waiting().value(u"stage"_s).toString(), u"producing"_s);

        // A seek during the start moves its target and stays one wait.
        fixture.engine.seek(120);
        QCOMPARE(fixture.engine.waiting().value(u"cause"_s).toString(), u"start"_s);
        QCOMPARE(fixture.engine.waiting().value(u"target"_s).toDouble(), 120.0);
        QCOMPARE(fixture.engine.waiting().value(u"startedAt"_s), asked.value(u"startedAt"_s));

        ready = true;
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QVERIFY(!fixture.engine.waiting().isEmpty());
        emit fixture.backend->playbackRestarted();
        QVERIFY(fixture.engine.waiting().isEmpty());

        fixture.engine.awaitStart(0);
        QVERIFY(!fixture.engine.waiting().isEmpty());
        fixture.engine.stop();
        QVERIFY(fixture.engine.waiting().isEmpty());
    }

    void theBufferedRangeIsInTitleTime()
    {
        EngineFixture fixture;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            const QJsonObject body = requestBody(request);
            if (request.path == "/api/stream/delivery") return jsonResponse(200, encodedDelivery(body));
            if (request.path == "/api/stream/sign") return jsonResponse(200, readySign(body, 490));
            return jsonResponse(200, QJsonObject{});
        });
        VideoPlaybackRequest request = videoRequest();
        request.startPosition = 500;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QCOMPARE(fixture.engine.bufferedUntil(), 0.0);
        emit fixture.backend->propertyChanged(u"demuxer-cache-time"_s, 25.0);
        QCOMPARE(fixture.engine.bufferedUntil(), 515.0);
        // mpv reports no value while it has no demuxer.
        emit fixture.backend->propertyChanged(u"demuxer-cache-time"_s, QVariant());
        QCOMPARE(fixture.engine.bufferedUntil(), 0.0);
        emit fixture.backend->propertyChanged(u"demuxer-cache-time"_s, 30.0);
        fixture.engine.seek(2000);
        QCOMPARE(fixture.engine.bufferedUntil(), 0.0);
        fixture.engine.play(request);
        QCOMPARE(fixture.backend->observed.count(u"demuxer-cache-time"_s), 1);
        QCOMPARE(fixture.backend->observed.count(u"paused-for-cache"_s), 1);
    }

    void subtitleAppearanceReturnsToThePlayersOwn()
    {
        EngineFixture fixture;
        fixture.server.setHandler([](const LocalHttpServer::Request &request) {
            return request.path == "/api/stream/delivery" ? originalDelivery(request)
                                                          : jsonResponse(404, QJsonObject{});
        });
        const QMap<QString, QString> own{{u"sub-font-size"_s, u"38"_s},
                                         {u"sub-border-style"_s, u"outline-and-shadow"_s},
                                         {u"sub-back-color"_s, u"#00000000"_s}};
        fixture.backend->properties = own;
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QCOMPARE(fixture.backend->properties.value(u"sub-font-size"_s), u"38"_s);

        fixture.engine.setSubtitleAppearance(u"large"_s, true);
        QCOMPARE(fixture.backend->properties.value(u"sub-font-size"_s), u"45"_s);
        QCOMPARE(fixture.backend->properties.value(u"sub-border-style"_s), u"background-box"_s);
        QCOMPARE(fixture.backend->properties.value(u"sub-back-color"_s), u"#CC000000"_s);
        fixture.engine.setSubtitleAppearance(u"small"_s, false);
        QCOMPARE(fixture.backend->properties.value(u"sub-font-size"_s), u"28.8"_s);
        QCOMPARE(fixture.backend->properties.value(u"sub-border-style"_s), u"outline-and-shadow"_s);
        fixture.engine.resetSubtitleAppearance();
        for (auto it = own.cbegin(); it != own.cend(); ++it) {
            QCOMPARE(fixture.backend->properties.value(it.key()), it.value());
        }
    }
};

QTEST_GUILESS_MAIN(PlaybackEngineTest)
#include "tst_playback_engine.moc"
