#include "playback/video_playback_engine.h"

#include "core/api_client.h"
#include "core/file_key_store.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QTemporaryDir>
#include <QTest>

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
        emit fileLoaded();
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

    double position() const override { return position_; }
    double duration() const override { return duration_; }
    bool isPaused() const override { return paused_; }
    QVariantList tracks() const override { return trackList; }
    QString propertyString(const QString &) const override { return {}; }
    double propertyDouble(const QString &, double fallback) const override { return fallback; }

    void emitPosition(double position)
    {
        position_ = position;
        emit positionChanged(position);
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
    int initializeCount = 0;
    int stopCount = 0;
    bool selectResult = true;
    QList<LoadCall> loads;
    QList<QPair<QString, int>> selections;
    QList<int> subtitleSelections;
    QVariantList trackList;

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
        engine.setMpvOptionOverrides({{QStringLiteral("vo"), QStringLiteral("null")},
                                      {QStringLiteral("ao"), QStringLiteral("null")}});
        OutputCapabilities capabilities;
        capabilities.compositorColorManagement = true;
        capabilities.vulkan = true;
        engine.setOutputCapabilities(capabilities);
    }
};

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

} // namespace

class PlaybackEngineTest : public QObject
{
    Q_OBJECT

private slots:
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
        QCOMPARE(fixture.backend->initializedOptions.value(u"demuxer-max-bytes"_s), u"1073741824"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"wayland-app-id"_s), u"app.baander"_s);
        QCOMPARE(fixture.backend->initializedOptions.value(u"target-colorspace-hint"_s), u"yes"_s);
        QVERIFY(capturedDelivery.value(u"videoCodecs"_s).toArray().contains(u"hevc"_s));
        QVERIFY(capturedDelivery.value(u"videoCodecs"_s).toArray().contains(u"av1"_s));
        QVERIFY(capturedDelivery.value(u"audioCodecs"_s).toArray().contains(u"truehd"_s));
        QVERIFY(capturedDelivery.value(u"audioCodecs"_s).toArray().contains(u"dts"_s));
        QCOMPARE(capturedDelivery.value(u"supportsHdr"_s).toBool(), true);
        QCOMPARE(capturedDelivery.value(u"maxBitDepth"_s).toInt(), 10);
        QCOMPARE(capturedDelivery.value(u"selectsTracksInFile"_s).toBool(), true);
    }

    void discTitleRequestsSourceQualityTier()
    {
        EngineFixture fixture;
        QJsonObject capturedDelivery;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                capturedDelivery = requestBody(request);
                return jsonResponse(200, deliveryAnswer(
                    capturedDelivery.value(u"requestId"_s).toString(),
                    u"https://media.baander.app/api/stream/video?id=video-title&sig=sig&exp=4102444800"_s));
            }
            return jsonResponse(404, QJsonObject{});
        });
        VideoPlaybackRequest request = videoRequest(u"video-title"_s);
        request.discTitle = true;
        request.audioStreamIndex = 2;
        fixture.engine.play(request);
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QCOMPARE(capturedDelivery.value(u"qualityTier"_s).toString(), u"source"_s);
        QCOMPARE(capturedDelivery.value(u"audioStreamIndex"_s).toInt(), 2);
        QCOMPARE(capturedDelivery.value(u"selectsTracksInFile"_s).toBool(), true);
        QVERIFY(capturedDelivery.value(u"passthroughAudioCodecs"_s).toArray().contains(u"truehd"_s));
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

    void signedUrlExpiryDuringPauseRenegotiatesAtSamePosition()
    {
        EngineFixture fixture;
        QDateTime now = QDateTime::fromMSecsSinceEpoch(1000);
        fixture.engine.setClock([&] { return now; });
        int deliveryRequests = 0;
        QStringList requestIds;
        bool urlExpiresInQuestion = false;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                ++deliveryRequests;
                const QJsonObject body = requestBody(request);
                requestIds.append(body.value(u"requestId"_s).toString());
                const QString url = deliveryRequests == 1
                    ? u"https://media.baander.app/api/stream/video?id=video-arrival&sig=old&exp=100"_s
                    : u"https://media.baander.app/api/stream/video?id=video-arrival&sig=new&exp=1000"_s;
                Q_UNUSED(urlExpiresInQuestion);
                return jsonResponse(200, deliveryAnswer(body.value(u"requestId"_s).toString(), url));
            }
            return jsonResponse(404, QJsonObject{});
        });
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);

        fixture.backend->emitPosition(42);
        fixture.engine.pause();
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        now = QDateTime::fromMSecsSinceEpoch(200000);
        fixture.engine.checkDeliveryExpiry();
        QTRY_COMPARE(fixture.backend->loads.size(), 2);
        QTRY_COMPARE(fixture.engine.state(), u"paused"_s);

        QCOMPARE(deliveryRequests, 2);
        QCOMPARE(requestIds.size(), 2);
        QCOMPARE(requestIds.at(0), requestIds.at(1));
        const FakeMediaBackend::LoadCall second = fixture.backend->loads.at(1);
        QVERIFY(second.url.contains(u"sig=new"_s));
        QCOMPARE(second.start, 42.0);
        QCOMPARE(second.paused, true);
        QCOMPARE(fixture.engine.position(), 42.0);
    }

    void encodedStreamSignsAndRenegotiatesAtSamePositionWhenItEnds()
    {
        EngineFixture fixture;
        QJsonObject firstDeliverySelection{
            {u"container"_s, u"mp4"_s}, {u"transport"_s, u"hls"_s},
            {u"videoStreamIndex"_s, 0}, {u"audioStreamIndex"_s, 2},
        };
        int deliveries = 0;
        int signs = 0;
        QList<QJsonObject> deliveryBodies;
        QList<QJsonObject> signBodies;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == "/api/stream/delivery") {
                ++deliveries;
                const QJsonObject body = requestBody(request);
                deliveryBodies.append(body);
                return jsonResponse(200, QJsonObject{
                    {u"kind"_s, u"encoded"_s},
                    {u"url"_s, QJsonValue::Null},
                    {u"requestId"_s, body.value(u"requestId"_s).toString()},
                    {u"jobId"_s, u"job-%1"_s.arg(deliveries)},
                    {u"selection"_s, firstDeliverySelection},
                });
            }
            if (request.path == "/api/stream/sign") {
                ++signs;
                const QJsonObject body = requestBody(request);
                signBodies.append(body);
                const QString job = u"job-%1"_s.arg(signs);
                return jsonResponse(200, QJsonObject{
                    {u"url"_s, u"https://cdn.baander.app/api/transcode/video-arrival/master.m3u8?set=%1&exp=4102444800&sig=%2"_s.arg(signs).arg(signs)},
                    {u"requestId"_s, body.value(u"requestId"_s).toString()},
                    {u"jobId"_s, job},
                    {u"jobIds"_s, QJsonArray{job}},
                    {u"sessionId"_s, u"session-%1"_s.arg(signs)},
                    {u"generation"_s, 1},
                    {u"revision"_s, 0},
                    {u"position"_s, body.value(u"position"_s).toDouble()},
                    {u"startTime"_s, 0},
                    {u"duration"_s, 3600},
                    {u"ready"_s, true},
                    {u"status"_s, u"running"_s},
                    {u"renditionSet"_s, u"set-%1.1"_s.arg(signs)},
                });
            }
            return jsonResponse(404, QJsonObject{});
        });

        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(deliveries, 1);
        QCOMPARE(signs, 1);
        const QJsonObject firstSign = signBodies.first();
        QCOMPARE(firstSign.value(u"path"_s).toString(), u"/api/transcode/video-arrival/master.m3u8"_s);
        QCOMPARE(firstSign.value(u"requestId"_s).toString(), u"11111111-1111-4111-8111-111111111111"_s);
        QCOMPARE(firstSign.value(u"position"_s).toDouble(), 0.0);
        QCOMPARE(firstSign.value(u"status"_s).toString(), u"running"_s);
        QVERIFY(!firstSign.contains(u"refresh"_s));

        fixture.backend->emitPosition(120);
        fixture.backend->emitEndAt(120, u"eof"_s, 3600);
        QTRY_COMPARE(fixture.backend->loads.size(), 2);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(deliveries, 2);
        QCOMPARE(signs, 2);
        QCOMPARE(deliveryBodies.at(0).value(u"requestId"_s).toString(),
                 deliveryBodies.at(1).value(u"requestId"_s).toString());
        const QJsonObject secondSign = signBodies.at(1);
        QCOMPARE(secondSign.value(u"position"_s).toDouble(), 120.0);
        QCOMPARE(secondSign.value(u"status"_s).toString(), u"running"_s);
        QVERIFY(fixture.backend->loads.at(1).url.contains(u"set=2"_s));
        QCOMPARE(fixture.backend->loads.at(1).start, 120.0);
        QCOMPARE(fixture.engine.position(), 120.0);
    }

    void reportsProgressOnPauseSeekAndEndThroughTheEngine()
    {
        EngineFixture fixture;
        QList<QJsonObject> reports;
        fixture.engine.setProgressSender([&](const QString &, const QJsonObject &body,
                                             std::function<void(bool, const QString &)> done) {
            reports.append(body);
            done(true, {});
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
        fixture.engine.play(videoRequest());
        QTRY_COMPARE(fixture.backend->loads.size(), 1);
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        fixture.backend->emitPosition(15);
        fixture.engine.seek(40);
        QCOMPARE(fixture.engine.position(), 40.0);
        fixture.backend->emitPosition(40);
        fixture.engine.pause();
        fixture.backend->emitEndAt(40, u"eof"_s, 120);
        QTRY_COMPARE(reports.size(), 3);
        QCOMPARE(reports.at(0).value(u"action"_s).toString(), u"seek"_s);
        QCOMPARE(reports.at(0).value(u"positionSeconds"_s).toDouble(), 40.0);
        QCOMPARE(reports.at(1).value(u"action"_s).toString(), u"pause"_s);
        QCOMPARE(reports.at(1).value(u"positionSeconds"_s).toDouble(), 40.0);
        QCOMPARE(reports.at(2).value(u"action"_s).toString(), u"end"_s);
        QCOMPARE(reports.at(2).value(u"positionSeconds"_s).toDouble(), 120.0);
    }
};

QTEST_GUILESS_MAIN(PlaybackEngineTest)
#include "tst_playback_engine.moc"
