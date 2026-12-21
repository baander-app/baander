#include "playback/music_engine.h"

#include "core/api_client.h"
#include "core/file_key_store.h"
#include "core/playback_queue.h"

#include "../core/local_http_server.h"

#include <QDateTime>
#include <QFile>
#include <QJsonArray>
#include <QJsonDocument>
#include <QJsonObject>
#include <QMutex>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QThread>
#include <QWaitCondition>

#include <cmath>
#include <memory>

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
        loads.append(LoadCall{url, startSeconds, paused});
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

    bool selectTrackByStreamIndex(const QString &, int) override { return true; }
    bool selectSubtitleTrack(int) override { return true; }
    double position() const override { return position_; }
    double duration() const override { return duration_; }
    bool isPaused() const override { return paused_; }
    QVariantList tracks() const override { return {}; }
    QString propertyString(const QString &name) const override
    {
        return properties.value(name).toString();
    }
    double propertyDouble(const QString &name, double fallback) const override
    {
        bool ok = false;
        const double value = properties.value(name).toDouble(&ok);
        return ok ? value : fallback;
    }

    bool setPropertyString(const QString &name, const QString &value) override
    {
        propertyWrites.append({name, value});
        if (name == QStringLiteral("volume")) properties.insert(name, value.toDouble());
        else properties.insert(name, value);
        emit propertyChanged(name, properties.value(name));
        return true;
    }

    bool command(const QStringList &arguments, QString *error) override
    {
        commands.append(arguments);
        if (error) error->clear();
        if (arguments.size() >= 4 && arguments.at(0) == QStringLiteral("loadfile")) {
            if (arguments.at(2) == QStringLiteral("append")) {
                playlistUrls.append(arguments.value(1));
                properties.insert(QStringLiteral("playlist-count"), playlistUrls.size());
                return true;
            }
        }
        if (!commandsSucceed) return false;
        return true;
    }

    bool observeProperty(const QString &) override { return true; }

    QVariant property(const QString &name) const override
    {
        return properties.value(name);
    }

    void emitDuration(double duration)
    {
        duration_ = duration;
        emit durationChanged(duration_);
    }

    void emitPosition(double position)
    {
        position_ = position;
        emit positionChanged(position_);
    }

    void emitAdvance(double nextDuration = 0)
    {
        if (playlistPos + 1 < playlistUrls.size()) {
            ++playlistPos;
            properties.insert(QStringLiteral("playlist-pos"), playlistPos);
            emit endFile(QStringLiteral("eof"));
            position_ = 0;
            if (nextDuration > 0) {
                duration_ = nextDuration;
                emit durationChanged(duration_);
            }
            emit fileLoaded();
        }
    }

    void emitFinished()
    {
        properties.insert(QStringLiteral("playlist-pos"), -1);
        emit endFile(QStringLiteral("eof"));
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

    void setVolume(double volume)
    {
        properties.insert(QStringLiteral("volume"), volume);
        emit propertyChanged(QStringLiteral("volume"), volume);
    }

    QMap<QString, QString> initializedOptions;
    int initializeCount = 0;
    int stopCount = 0;
    bool commandsSucceed = true;
    QList<LoadCall> loads;
    QList<QStringList> commands;
    QList<QPair<QString, QString>> propertyWrites;
    QList<QString> playlistUrls;
    int playlistPos = 0;
    QMap<QString, QVariant> properties;

    QList<double> volumeHistory() const
    {
        QList<double> history;
        for (const auto &write : propertyWrites) {
            if (write.first == QStringLiteral("volume")) history.append(write.second.toDouble());
        }
        return history;
    }

    QList<QStringList> afCommands() const
    {
        QList<QStringList> result;
        for (const QStringList &command : commands) {
            if (!command.isEmpty() && command.first() == QStringLiteral("af-command")) result.append(command);
        }
        return result;
    }

private:
    double position_ = 0;
    double duration_ = 0;
    bool paused_ = false;
};

class NullMeasurer : public LoudnessMeasurer
{
public:
    LoudnessMeasurement measure(const QString &) override { return {}; }
};

class ControllableMeasurer : public LoudnessMeasurer
{
public:
    LoudnessMeasurement measure(const QString &url) override
    {
        QMutexLocker locker(&mutex);
        measuredUrl = url;
        thread = QThread::currentThread();
        started = true;
        condition.wakeAll();
        while (!released) condition.wait(&mutex);
        LoudnessMeasurement measurement;
        measurement.valid = true;
        measurement.integratedLufs = -8.0;
        measurement.samplePeakDbfs = -1.0;
        measurement.truePeakDbtp = -0.8;
        measurement.sampleRate = 48000;
        measurement.channels = 2;
        measurement.sampleFormat = QStringLiteral("s16");
        return measurement;
    }

    void waitUntilStarted()
    {
        QMutexLocker locker(&mutex);
        while (!started) condition.wait(&mutex, 5000);
    }

    void release()
    {
        QMutexLocker locker(&mutex);
        released = true;
        condition.wakeAll();
    }

    QMutex mutex;
    QWaitCondition condition;
    bool started = false;
    bool released = false;
    QString measuredUrl;
    QThread *thread = nullptr;
};

struct MusicFixture
{
    QTemporaryDir directory;
    FileKeyStore keys;
    LocalHttpServer server;
    ApiClient api;
    PlaybackQueue queue;
    MusicEngine engine;
    FakeMusicBackend *mainBackend = nullptr;
    FakeMusicBackend *secondaryBackend = nullptr;
    QList<QString> deliveryIds;

    explicit MusicFixture(bool withSecondHandle = false)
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

        auto mainFake = std::make_unique<FakeMusicBackend>();
        mainBackend = mainFake.get();
        engine.setQueue(&queue);
        engine.setBackend(std::move(mainFake));
        engine.setLoudnessCachePath(directory.filePath(u"loudness.json"_s));
        engine.setLoudnessMeasurer(std::make_shared<NullMeasurer>());
        if (withSecondHandle) {
            auto secondFake = std::make_unique<FakeMusicBackend>();
            secondaryBackend = secondFake.get();
            engine.setCrossfadeBackend(std::move(secondFake));
        }
        engine.setMpvOptionOverrides({
            {QStringLiteral("ao"), QStringLiteral("null")},
        });
        server.setHandler([this](const LocalHttpServer::Request &request) {
            if (request.path == QStringLiteral("/api/user/audio-preferences/")
                || request.path == QStringLiteral("/api/user/player-preferences/")) {
                return noContent();
            }
            if (request.path == QStringLiteral("/api/stream/delivery")) {
                const QJsonObject body = QJsonDocument::fromJson(request.body).object();
                const QString id = body.value(QStringLiteral("id")).toString();
                deliveryIds.append(id);
                return jsonResponse(200, QJsonObject{
                    {QStringLiteral("kind"), QStringLiteral("original")},
                    {QStringLiteral("url"), QStringLiteral("https://media.baander.app/api/stream/original/track?id=%1&exp=4102444800&sig=test").arg(id)},
                    {QStringLiteral("requestId"), QJsonValue::Null},
                });
            }
            return jsonResponse(404, QJsonObject{{QStringLiteral("error"), QStringLiteral("not_found")}});
        });
        engine.setApiClient(&api);
    }

    QVariantList twoTracks() const
    {
        return {
            QVariantMap{{QStringLiteral("publicId"), QStringLiteral("song-1")}, {QStringLiteral("title"), QStringLiteral("One")}},
            QVariantMap{{QStringLiteral("publicId"), QStringLiteral("song-2")}, {QStringLiteral("title"), QStringLiteral("Two")}},
        };
    }

    QVariantList threeTracks() const
    {
        QVariantList tracks = twoTracks();
        tracks.append(QVariantMap{{QStringLiteral("publicId"), QStringLiteral("song-3")},
                                  {QStringLiteral("title"), QStringLiteral("Three")}});
        return tracks;
    }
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

class MusicEngineTest : public QObject
{
    Q_OBJECT

private slots:
    void insertAfterCurrentAndAddToQueueEditTheQueueInPlace()
    {
        MusicFixture fixture;
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.queue.currentIndex(), 0);

        const QVariantMap inserted{{u"publicId"_s, u"song-3"_s}, {u"title"_s, u"Three"_s}};
        QVERIFY(fixture.engine.insertAfterCurrent({inserted}));
        QCOMPARE(fixture.queue.queue().size(), 3);
        QCOMPARE(fixture.queue.currentIndex(), 0);
        QCOMPARE(fixture.queue.queue().at(1).toMap().value(u"publicId"_s).toString(), u"song-3"_s);
        QCOMPARE(fixture.queue.queue().at(2).toMap().value(u"publicId"_s).toString(), u"song-2"_s);
        QCOMPARE(fixture.queue.currentTrack().value(u"publicId"_s).toString(), u"song-1"_s);
        QCOMPARE(fixture.engine.state(), u"playing"_s);

        const QVariantMap duplicate{{u"publicId"_s, u"song-2"_s}, {u"title"_s, u"Two"_s}};
        const QVariantMap appended{{u"publicId"_s, u"song-4"_s}, {u"title"_s, u"Four"_s}};
        QVERIFY(fixture.engine.addToQueue({duplicate, appended}));
        QCOMPARE(fixture.queue.queue().size(), 4);
        QCOMPARE(fixture.queue.queue().at(3).toMap().value(u"publicId"_s).toString(), u"song-4"_s);
        QCOMPARE(fixture.queue.currentIndex(), 0);
        QVERIFY(fixture.engine.addToQueue({duplicate, appended}));
        QCOMPARE(fixture.queue.queue().size(), 4);

        MusicFixture empty;
        QVERIFY(empty.engine.insertAfterCurrent({inserted}));
        QCOMPARE(empty.queue.queue().size(), 1);
        QCOMPARE(empty.queue.currentIndex(), 0);
        QCOMPARE(empty.queue.currentTrack().value(u"publicId"_s).toString(), u"song-3"_s);
    }

    void processedAndBitPerfectIndicatorFollowSettingsAndFormats()
    {
        MusicFixture fixture;
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = true;
        preferences.bands[0].gain = 4;
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        QVERIFY(fixture.queue.startPlaylist(u"playlist-1"_s, u"Mix"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        QVERIFY(!fixture.engine.bitPerfect());
        QVERIFY(fixture.engine.filterGraph().contains(u"biquad="_s));
        QCOMPARE(fixture.mainBackend->initializedOptions.value(u"audio-exclusive"_s), u"no"_s);
        QVERIFY(!fixture.mainBackend->initializedOptions.contains(u"audio-spdif"_s));
        QVERIFY(fixture.mainBackend->initializedOptions.value(u"af"_s).contains(u"biquad="_s));

        // Turning equalizer, normalisation and crossfade off switches to the exclusive
        // bit-perfect path once the output format matches the source.
        fixture.engine.setPlayerPreferences(PlayerPreferences::defaults());
        fixture.engine.setAudioPreferences(transparentPreferences());
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        QVERIFY(fixture.engine.bitPerfect());
        QVERIFY(fixture.engine.filterGraph().isEmpty());
        auto hasWrite = [](const FakeMusicBackend *backend, const QString &name, const QString &value) {
            for (const auto &write : backend->propertyWrites) {
                if (write.first == name && write.second == value) return true;
            }
            return false;
        };
        QVERIFY(hasWrite(fixture.mainBackend, u"audio-exclusive"_s, u"yes"_s));
        QVERIFY(hasWrite(fixture.mainBackend, u"af"_s, QString()));

        fixture.mainBackend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 44100, 2);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        fixture.mainBackend->setAudioFormat(u"s16"_s, 48000, 2, u"s16"_s, 48000, 2);
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        fixture.mainBackend->setVolume(90);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        fixture.mainBackend->setVolume(100);
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        fixture.engine.stop();
    }

    void customDspStagesStayProcessedAndLoudnessContourTracksVolume()
    {
        MusicFixture fixture;
        MusicAudioPreferences preferences = transparentPreferences();
        preferences.compressionEnabled = true;
        preferences.compressorThreshold = -18;
        preferences.compressorRatio = 4;
        preferences.stereoEnabled = true;
        preferences.stereoWidth = 1.5;
        preferences.crossfeedEnabled = true;
        preferences.crossfeedPreset = u"heavy"_s;
        preferences.masterGain = 1.5;
        preferences.chainOrder = {u"compressor"_s, u"stereo"_s, u"crossfeed"_s,
                                  u"eq"_s, u"masterGain"_s, u"loudness"_s};
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        QVERIFY(!fixture.engine.bitPerfect());
        const QString graph = fixture.engine.filterGraph();
        QVERIFY(graph.contains(u"acompressor="_s));
        QVERIFY(graph.contains(u"pan=stereo"_s));
        QVERIFY(graph.contains(u"volume=1.18850222744"_s));
        QVERIFY(fixture.engine.audioPreferences().chainOrder.first() == u"compressor"_s);
        QCOMPARE(fixture.engine.unavailableSettings(), QStringList());

        MusicAudioPreferences contour = transparentPreferences();
        contour.loudnessContourEnabled = true;
        fixture.engine.setAudioPreferences(contour);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=1"_s));
        fixture.engine.setVolume(0.2);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=1.3"_s));
        bool loudnessCommand = false;
        for (const QStringList &command : fixture.mainBackend->afCommands()) {
            if (command.size() >= 5 && command.at(2) == u"volume"_s
                && command.at(4) == u"volume"_s
                && std::abs(command.at(3).toDouble() - 1.3) < 1e-6) {
                loudnessCommand = true;
            }
        }
        QVERIFY(loudnessCommand);
        fixture.engine.setVolume(1.0);
        fixture.engine.setAudioPreferences(transparentPreferences());
        QTRY_COMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        QVERIFY(fixture.engine.filterGraph().isEmpty());
        fixture.engine.stop();
    }

    void playsRadioStreamDirectlyWithoutClearingTheQueue()
    {
        MusicFixture fixture;
        QVERIFY(fixture.queue.startPlaylist(u"playlist-1"_s, u"Mix"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const int loadsBefore = fixture.mainBackend->loads.size();
        QVERIFY(fixture.engine.playRadioStream(u"https://radio.baander.app/stream"_s,
                                               u"Radio One"_s, u"station-1"_s));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.mainBackend->loads.size(), loadsBefore + 1);
        QCOMPARE(fixture.mainBackend->loads.last().url, u"https://radio.baander.app/stream"_s);
        QVERIFY(fixture.engine.isRadioActive());
        QCOMPARE(fixture.engine.radioStationId(), u"station-1"_s);
        QCOMPARE(fixture.engine.currentTrack().value(QStringLiteral("title")).toString(), u"Radio One"_s);
        QVERIFY(fixture.engine.currentTrack().value(QStringLiteral("isRadio")).toBool());
        QCOMPARE(fixture.engine.currentIndex(), -1);
        QVERIFY(fixture.queue.hasQueue());
        QVERIFY(!fixture.queue.isPlaying());

        fixture.engine.pause();
        QCOMPARE(fixture.engine.state(), u"paused"_s);
        fixture.engine.resume();
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        fixture.engine.next();
        QCOMPARE(fixture.queue.currentIndex(), 0);
        fixture.engine.stopRadioStream();
        QCOMPARE(fixture.engine.state(), u"idle"_s);
        QVERIFY(!fixture.engine.isRadioActive());
        QVERIFY(fixture.queue.hasQueue());
    }

    void queuesTracksIntoMpvPlaylistWithPrefetchAndAdvancesTheQueue()
    {
        MusicFixture fixture;
        fixture.engine.setAudioPreferences(transparentPreferences());
        QVERIFY(fixture.queue.startPlaylist(u"album-1"_s, u"Album"_s, fixture.threeTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_COMPARE(fixture.mainBackend->playlistUrls.size(), 3);
        QCOMPARE(fixture.mainBackend->loads.size(), 1);
        QVERIFY(fixture.mainBackend->loads.first().url.contains(u"id=song-1"_s));
        QVERIFY(fixture.mainBackend->playlistUrls.at(1).contains(u"id=song-2"_s));
        QVERIFY(fixture.mainBackend->playlistUrls.at(2).contains(u"id=song-3"_s));
        QVERIFY(fixture.mainBackend->initializedOptions.value(u"prefetch-playlist"_s) == u"yes"_s);
        QVERIFY(fixture.mainBackend->initializedOptions.value(u"gapless-audio"_s) == u"weak"_s
                || fixture.mainBackend->initializedOptions.value(u"gapless-audio"_s) == u"yes"_s);
        int appendCommands = 0;
        for (const QStringList &command : fixture.mainBackend->commands) {
            if (command.size() >= 5 && command.at(0) == u"loadfile"_s && command.at(2) == u"append"_s) {
                ++appendCommands;
                QCOMPARE(command.at(3), u"-1"_s);
                QCOMPARE(command.at(4), u"start=0.000"_s);
            }
        }
        QCOMPARE(appendCommands, 2);

        fixture.mainBackend->emitAdvance(180);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.engine.currentTrack().value(u"title"_s).toString(), u"Two"_s);
        fixture.mainBackend->emitAdvance(200);
        QCOMPARE(fixture.queue.currentIndex(), 2);
        QCOMPARE(fixture.engine.currentIndex(), 2);
        QSignalSpy finishedSpy(&fixture.engine, &MusicEngine::playbackFinished);
        fixture.mainBackend->emitFinished();
        QTRY_COMPARE(fixture.engine.state(), u"idle"_s);
        QCOMPARE(finishedSpy.count(), 1);
        QVERIFY(!fixture.queue.isPlaying());
    }

    void unmeasuredTrackStartsAtZeroDbThenAppliesMeasuredGainInWorkerThread()
    {
        MusicFixture fixture;
        auto measurer = std::make_shared<ControllableMeasurer>();
        fixture.engine.setLoudnessMeasurer(measurer);
        MusicAudioPreferences preferences = transparentPreferences();
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);

        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.normalizationGainDb(), 0.0);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=1"_s));
        QVERIFY(fixture.engine.filterGraph().contains(u"alimiter="_s));

        measurer->waitUntilStarted();
        QVERIFY(measurer->thread != QThread::currentThread());
        QVERIFY(measurer->measuredUrl.contains(u"id=song-1"_s));
        QSignalSpy measuredSpy(&fixture.engine, &MusicEngine::loudnessMeasured);
        measurer->release();
        QTRY_VERIFY(measuredSpy.count() >= 1);
        QTRY_VERIFY(std::abs(fixture.engine.normalizationGainDb() + 6.0) < 0.05);
        QVERIFY(fixture.engine.filterGraph().contains(u"volume=0.501187"_s));

        bool volumeCommand = false;
        for (const QStringList &command : fixture.mainBackend->afCommands()) {
            if (command.size() >= 5 && command.at(2) == u"volume"_s && command.at(4) == u"volume"_s) {
                QVERIFY(std::abs(command.at(3).toDouble() - std::pow(10.0, -6.0 / 20.0)) < 0.001);
                volumeCommand = true;
            }
        }
        QVERIFY2(volumeCommand, "normalization gain was not pushed to the live volume filter");
        QVERIFY(QFile::exists(fixture.directory.filePath(u"loudness.json"_s)));
        fixture.engine.stop();
    }

    void usesCachedMeasurementWithoutStartingTheWorkerAgain()
    {
        MusicFixture fixture;
        auto measurer = std::make_shared<ControllableMeasurer>();
        fixture.engine.setLoudnessMeasurer(measurer);
        MusicAudioPreferences preferences = transparentPreferences();
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;
        fixture.engine.setAudioPreferences(preferences);
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        const QVariantList singleTrack{fixture.twoTracks().first()};
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, singleTrack));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        measurer->waitUntilStarted();
        measurer->release();
        QTRY_VERIFY(std::abs(fixture.engine.normalizationGainDb() + 6.0) < 0.05);
        fixture.engine.stop();

        auto secondMeasurer = std::make_shared<ControllableMeasurer>();
        fixture.engine.setLoudnessMeasurer(secondMeasurer);
        fixture.queue.clear();
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, singleTrack));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QTRY_VERIFY(std::abs(fixture.engine.normalizationGainDb() + 6.0) < 0.05);
        QVERIFY(!secondMeasurer->started);
        fixture.engine.stop();
    }

    void fiveSecondCrossfadeStartsSecondHandleAndRampsBothVolumes()
    {
        MusicFixture fixture(true);
        QDateTime now = QDateTime::fromMSecsSinceEpoch(10000);
        fixture.engine.setClock([&now] { return now; });
        MusicAudioPreferences audio = transparentPreferences();
        fixture.engine.setAudioPreferences(audio);
        PlayerPreferences player = PlayerPreferences::defaults();
        player.crossfadeEnabled = true;
        player.crossfadeDuration = 5.0;
        fixture.engine.setPlayerPreferences(player);
        fixture.mainBackend->setAudioFormat(u"s16"_s);

        QSignalSpy readySpy(&fixture.engine, &MusicEngine::trackReady);
        QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        const auto nextReady = [&readySpy] {
            for (const QList<QVariant> &args : readySpy) {
                if (args.value(0).toString() == u"song-2"_s) return true;
            }
            return false;
        };
        QTRY_VERIFY_WITH_TIMEOUT(nextReady(), 5000);
        fixture.mainBackend->emitDuration(10.0);
        fixture.mainBackend->emitPosition(4.9);
        QVERIFY(!fixture.engine.crossfadeActive());
        fixture.mainBackend->emitPosition(5.0);
        QVERIFY(fixture.engine.crossfadeActive());
        QCOMPARE(fixture.secondaryBackend->loads.size(), 1);
        QVERIFY(fixture.secondaryBackend->loads.first().url.contains(u"id=song-2"_s));
        QCOMPARE(fixture.mainBackend->volumeHistory().last(), 100.0);
        QCOMPARE(fixture.secondaryBackend->volumeHistory().last(), 0.0);

        now = now.addMSecs(2500);
        fixture.engine.tickCrossfade();
        QVERIFY(std::abs(fixture.mainBackend->volumeHistory().last() - 50.0) < 0.01);
        QVERIFY(std::abs(fixture.secondaryBackend->volumeHistory().last() - 50.0) < 0.01);

        now = now.addMSecs(2500);
        fixture.engine.tickCrossfade();
        QVERIFY(!fixture.engine.crossfadeActive());
        QCOMPARE(fixture.engine.currentIndex(), 1);
        QCOMPARE(fixture.queue.currentIndex(), 1);
        QVERIFY(fixture.mainBackend->stopCount >= 1);
        QCOMPARE(fixture.mainBackend->volumeHistory().last(), 100.0);
        QCOMPARE(fixture.secondaryBackend->volumeHistory().last(), 100.0);
        QCOMPARE(fixture.engine.state(), u"playing"_s);
        fixture.engine.stop();
    }


    void applyAudioPreferencesPayloadUpdatesEngineLocallyWithoutHttp()
    {
        MusicFixture fixture;
        QTRY_VERIFY(fixture.server.requests().size() >= 2);
        fixture.engine.setAudioPreferences(transparentPreferences());
        fixture.mainBackend->setAudioFormat(u"s16"_s);
        QVERIFY(fixture.queue.startPlaylist(u"playlist-1"_s, u"Mix"_s, fixture.twoTracks()));
        QTRY_COMPARE(fixture.engine.state(), u"playing"_s);
        QCOMPARE(fixture.engine.outputMode(), u"bit-perfect"_s);
        QVERIFY(fixture.engine.bitPerfect());
        QVERIFY(fixture.engine.filterGraph().isEmpty());

        QJsonObject payload = transparentPreferences().toPayload();
        payload.insert(u"enabled"_s, true);
        payload.insert(u"eqMode"_s, u"graphic"_s);
        QJsonArray bands;
        for (int i = 0; i < 10; ++i) {
            bands.append(QJsonObject{{u"gain"_s, i == 0 ? 4 : 0}, {u"q"_s, 0.7}});
        }
        payload.insert(u"bands"_s, bands);
        payload.insert(u"normalizationEnabled"_s, true);
        payload.insert(u"targetLufs"_s, -16);
        const QVariantMap map = payload.toVariantMap();

        const auto audioPreferenceRequests = [&fixture] {
            int count = 0;
            for (const LocalHttpServer::Request &request : fixture.server.requests()) {
                if (request.path == QByteArrayLiteral("/api/user/audio-preferences/")) ++count;
            }
            return count;
        };
        const int audioRequestsBefore = audioPreferenceRequests();
        QVERIFY(fixture.engine.metaObject()->indexOfMethod("applyAudioPreferencesPayload(QVariantMap)") >= 0);
        QSignalSpy changedSpy(&fixture.engine, &MusicEngine::preferencesChanged);
        QVERIFY(fixture.engine.applyAudioPreferencesPayload(map));
        QCOMPARE(changedSpy.count(), 1);
        QVERIFY(fixture.engine.audioPreferences().eqEnabled);
        QCOMPARE(fixture.engine.audioPreferences().bands.first().gain, 4.0);
        QVERIFY(fixture.engine.audioPreferences().normalizationEnabled);
        QCOMPARE(fixture.engine.audioPreferences().targetLufs, -16.0);
        QVERIFY(fixture.engine.filterGraph().contains(u"biquad="_s));
        QCOMPARE(fixture.engine.outputMode(), u"processed"_s);
        QVERIFY(!fixture.engine.bitPerfect());
        QCOMPARE(audioPreferenceRequests(), audioRequestsBefore);

        QVERIFY(!fixture.engine.applyAudioPreferencesPayload({}));
        QCOMPARE(fixture.engine.audioPreferences().bands.first().gain, 4.0);
        QCOMPARE(fixture.engine.audioPreferences().targetLufs, -16.0);
        QCOMPARE(audioPreferenceRequests(), audioRequestsBefore);
        fixture.engine.stop();
    }

    void loadsPreferencesFromTheServer()
    {
        MusicFixture fixture;
        fixture.server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == QStringLiteral("/api/user/audio-preferences/")) {
                QJsonObject payload = transparentPreferences().toPayload();
                payload.insert(u"enabled"_s, true);
                payload.insert(u"eqMode"_s, u"graphic"_s);
                QJsonArray bands;
                for (int i = 0; i < 10; ++i) {
                    bands.append(QJsonObject{{u"gain"_s, i == 0 ? 4 : 0}, {u"q"_s, 0.7}});
                }
                payload.insert(u"bands"_s, bands);
                payload.insert(u"normalizationEnabled"_s, true);
                payload.insert(u"targetLufs"_s, -16);
                return jsonResponse(200, QJsonObject{{u"payload"_s, payload}, {u"version"_s, 3}});
            }
            if (request.path == QStringLiteral("/api/user/player-preferences/")) {
                return jsonResponse(200, QJsonObject{
                    {u"payload"_s, QJsonObject{
                        {u"shuffle"_s, false}, {u"repeat"_s, u"off"_s}, {u"volume"_s, 0.8},
                        {u"muted"_s, false}, {u"crossfadeEnabled"_s, true}, {u"crossfadeDuration"_s, 5},
                        {u"replayGainEnabled"_s, false}, {u"replayGainMode"_s, u"track"_s},
                        {u"replayGainPreAmp"_s, 0}}},
                    {u"version"_s, 2},
                });
            }
            if (request.path == QStringLiteral("/api/stream/delivery")) return jsonResponse(200, QJsonObject{});
            return jsonResponse(404, QJsonObject{});
        });
        QSignalSpy loadedSpy(&fixture.engine, &MusicEngine::preferencesLoaded);
        fixture.engine.refreshPreferences();
        QTRY_VERIFY(loadedSpy.count() >= 1);
        QVERIFY(fixture.engine.audioPreferences().eqEnabled);
        QCOMPARE(fixture.engine.audioPreferences().bands.first().gain, 4.0);
        QVERIFY(fixture.engine.audioPreferences().normalizationEnabled);
        QCOMPARE(fixture.engine.audioPreferences().targetLufs, -16.0);
        QVERIFY(fixture.engine.playerPreferences().crossfadeEnabled);
        QCOMPARE(fixture.engine.playerPreferences().crossfadeDuration, 5.0);
        QVERIFY(fixture.engine.unavailableSettings().isEmpty());
    }
};

QTEST_GUILESS_MAIN(MusicEngineTest)
#include "tst_music_engine.moc"
