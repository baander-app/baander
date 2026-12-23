#include "playback/mpv_player.h"
#include "playback/music_engine.h"

#include "media_http_server.h"
#include "music_fixture.h"
#include "sound_graph.h"

#include <QDataStream>
#include <QDateTime>
#include <QElapsedTimer>
#include <QFile>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>

#include <algorithm>
#include <cmath>
#include <cstring>
#include <functional>
#include <memory>
#include <vector>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

QByteArray makeWav(const std::vector<qint16> &interleaved, int sampleRate, int channels)
{
    QByteArray data;
    QDataStream stream(&data, QIODevice::WriteOnly);
    stream.setByteOrder(QDataStream::LittleEndian);
    const quint32 dataSize = static_cast<quint32>(interleaved.size() * 2);
    stream.writeRawData("RIFF", 4);
    stream << static_cast<quint32>(36 + dataSize);
    stream.writeRawData("WAVE", 4);
    stream.writeRawData("fmt ", 4);
    stream << static_cast<quint32>(16);
    stream << static_cast<quint16>(1);
    stream << static_cast<quint16>(channels);
    stream << static_cast<quint32>(sampleRate);
    stream << static_cast<quint32>(sampleRate * channels * 2);
    stream << static_cast<quint16>(channels * 2);
    stream << static_cast<quint16>(16);
    stream.writeRawData("data", 4);
    stream << dataSize;
    for (const qint16 sample : interleaved) stream << sample;
    return data;
}

QByteArray constantWav(qint16 value, int frames, int sampleRate = 48000)
{
    std::vector<qint16> samples(static_cast<size_t>(frames) * 2, value);
    return makeWav(samples, sampleRate, 2);
}

struct Tone
{
    QByteArray wav;
    double inputRms = 0;
    double inputPeak = 0;
};

Tone sineWav(double amplitude, double frequency, double seconds, int sampleRate = 48000)
{
    const int frames = static_cast<int>(seconds * sampleRate);
    std::vector<qint16> samples(static_cast<size_t>(frames) * 2);
    double sumSquares = 0;
    double peak = 0;
    for (int i = 0; i < frames; ++i) {
        const double raw = amplitude * std::sin(2.0 * M_PI * frequency * i / sampleRate);
        const qint16 sample = static_cast<qint16>(std::lround(std::clamp(raw, -1.0, 1.0) * 32767.0));
        samples[static_cast<size_t>(i) * 2] = sample;
        samples[static_cast<size_t>(i) * 2 + 1] = sample;
        const double decoded = static_cast<double>(sample) / 32768.0;
        sumSquares += decoded * decoded * 2;
        peak = std::max(peak, std::abs(decoded));
    }
    Tone tone;
    tone.wav = makeWav(samples, sampleRate, 2);
    tone.inputRms = std::sqrt(sumSquares / (static_cast<double>(frames) * 2));
    tone.inputPeak = peak;
    return tone;
}

std::vector<float> readFloatPcm(const QString &path, int *channels = nullptr, int *rate = nullptr)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly)) return {};
    const QByteArray bytes = file.readAll();
    if (channels != nullptr) *channels = 2;
    if (rate != nullptr) *rate = 48000;
    std::vector<float> samples(static_cast<size_t>(bytes.size() / 4));
    for (size_t i = 0; i < samples.size(); ++i) {
        float value = 0;
        std::memcpy(&value, bytes.constData() + i * 4, 4);
        samples[i] = value;
    }
    return samples;
}

std::vector<qint16> readS16Pcm(const QString &path)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly)) return {};
    const QByteArray bytes = file.readAll();
    std::vector<qint16> samples(static_cast<size_t>(bytes.size() / 2));
    for (size_t i = 0; i < samples.size(); ++i) {
        qint16 value = 0;
        std::memcpy(&value, bytes.constData() + i * 2, 2);
        samples[i] = value;
    }
    return samples;
}

double rmsOf(const std::vector<float> &samples, int startFrame, int endFrame, int channels, int startChannel = 0)
{
    double sum = 0;
    int count = 0;
    for (int frame = startFrame; frame < endFrame; ++frame) {
        for (int channel = 0; channel < channels; ++channel) {
            const size_t index = static_cast<size_t>(frame) * channels + channel;
            if (index >= samples.size()) break;
            if (channel != startChannel && startChannel >= 0) continue;
            const double value = samples[index];
            sum += value * value;
            ++count;
        }
    }
    return count > 0 ? std::sqrt(sum / count) : 0;
}

double peakOf(const std::vector<float> &samples)
{
    double peak = 0;
    for (const float sample : samples) peak = std::max(peak, static_cast<double>(std::abs(sample)));
    return peak;
}

QMap<QString, QString> pcmOptions(const QString &path, const QString &filter = {})
{
    QMap<QString, QString> options;
    options.insert(QStringLiteral("config"), QStringLiteral("no"));
    options.insert(QStringLiteral("vo"), QStringLiteral("null"));
    options.insert(QStringLiteral("vid"), QStringLiteral("no"));
    options.insert(QStringLiteral("idle"), QStringLiteral("yes"));
    options.insert(QStringLiteral("ao"), QStringLiteral("pcm"));
    options.insert(QStringLiteral("ao-pcm-file"), path);
    options.insert(QStringLiteral("ao-pcm-waveheader"), QStringLiteral("no"));
    if (!filter.isEmpty()) options.insert(QStringLiteral("af"), filter);
    return options;
}

bool playToEnd(MpvPlayer &player, const QString &url, int timeoutMs = 8000)
{
    bool ended = false;
    QObject::connect(&player, &MediaBackend::endFile, &player, [&ended](const QString &reason) {
        if (reason == QStringLiteral("eof")) ended = true;
    });
    if (!player.load(url, 0, false)) return false;
    QElapsedTimer timer;
    timer.start();
    while (!ended && timer.elapsed() < timeoutMs) {
        QCoreApplication::processEvents(QEventLoop::AllEvents, 20);
        QTest::qWait(5);
    }
    return ended;
}

} // namespace

class MusicMpvTest : public QObject
{
    Q_OBJECT

private slots:
    void equalizerChainRendersExpectedResponseInMpv()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const Tone tone = sineWav(0.25, 1000.0, 1.0);
        MediaHttpServer media(tone.wav);
        const QString output = directory.filePath(u"eq.pcm"_s);

        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = true;
        preferences.eqMode = u"graphic"_s;
        preferences.bands[5].gain = 6.0;
        preferences.bands[5].q = 1.0;
        const FilterGraph graph = soundGraph(preferences, std::nullopt, 48000);
        QMap<QString, QString> options = pcmOptions(output, graph.mpvAudioFilter);
        options.insert(QStringLiteral("audio-format"), QStringLiteral("float"));

        auto player = std::make_unique<MpvPlayer>();
        QString error;
        QVERIFY2(player->initialize(options, &error), qPrintable(error));
        QVERIFY(playToEnd(*player, media.url()));
        player.reset();

        const std::vector<float> samples = readFloatPcm(output);
        QVERIFY(!samples.empty());
        const double outputRms = rmsOf(samples, 48000 / 2, 48000 * 9 / 10, 2, 0);
        const double expectedRms = tone.inputRms * std::pow(10.0, 6.0 / 20.0);
        const double measuredGainDb = 20.0 * std::log10(outputRms / tone.inputRms);
        QVERIFY2(std::abs(measuredGainDb - 6.0) < 0.1,
                 qPrintable(u"measured gain %1 dB (expected %2 dB rms %3, expected %4)"_s
                                .arg(measuredGainDb).arg(6.0).arg(outputRms).arg(expectedRms)));
    }

    void customProcessingChainRunsInMpv()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const Tone tone = sineWav(0.08, 997.0, 1.0);
        MediaHttpServer media(tone.wav);
        const QString output = directory.filePath(u"custom.pcm"_s);

        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = true;
        preferences.bands[5].gain = 2.0;
        preferences.compressionEnabled = true;
        preferences.compressorThreshold = -18;
        preferences.compressorRatio = 4;
        preferences.compressorKnee = 30;
        preferences.compressorAttack = 5;
        preferences.compressorRelease = 120;
        preferences.stereoEnabled = true;
        preferences.stereoWidth = 0.6;
        preferences.stereoMode = u"normal"_s;
        preferences.crossfeedEnabled = true;
        preferences.crossfeedPreset = u"normal"_s;
        preferences.loudnessContourEnabled = true;
        preferences.masterGain = -2.0;
        preferences.chainOrder = {u"compressor"_s, u"eq"_s, u"stereo"_s, u"crossfeed"_s,
                                  u"masterGain"_s, u"loudness"_s};
        const FilterGraph graph = soundGraph(preferences, std::nullopt, 48000, 20.0);
        QVERIFY(graph.lavfi.contains(u"acompressor="_s));
        QVERIFY(graph.lavfi.contains(u"pan=stereo"_s));
        QVERIFY(graph.lavfi.contains(u"volume=1.3"_s));
        QVERIFY(graph.lavfi.contains(u"volume=0.794328234724"_s));
        QVERIFY(graph.lavfi.indexOf(u"acompressor="_s) < graph.lavfi.indexOf(u"biquad="_s));

        QMap<QString, QString> options = pcmOptions(output, graph.mpvAudioFilter);
        options.insert(QStringLiteral("audio-format"), QStringLiteral("float"));
        auto player = std::make_unique<MpvPlayer>();
        QString error;
        QVERIFY2(player->initialize(options, &error), qPrintable(error));
        QVERIFY(playToEnd(*player, media.url()));
        player.reset();

        const std::vector<float> samples = readFloatPcm(output);
        QVERIFY(!samples.empty());
        QVERIFY(peakOf(samples) < 1.0);
        const double outputRms = rmsOf(samples, 48000 / 2, 48000 * 9 / 10, 2, 0);
        QVERIFY(outputRms > 0.01);
    }

    void normalizationGainMinusSixDbKeepsPeaksBelowFullScale()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const Tone tone = sineWav(std::pow(10.0, -8.0 / 20.0), 997.0, 2.0);
        MediaHttpServer media(tone.wav);
        const QString output = directory.filePath(u"norm.pcm"_s);

        const int rate = 48000;
        // The loudness of the tone on both channels.
        LoudnessMeasurement measurement;
        measurement.valid = true;
        measurement.integratedLufs = -8;

        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = false;
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;
        const FilterGraph graph = soundGraph(preferences, measurement, rate);

        QMap<QString, QString> options = pcmOptions(output, graph.mpvAudioFilter);
        options.insert(QStringLiteral("audio-format"), QStringLiteral("float"));
        auto player = std::make_unique<MpvPlayer>();
        QString error;
        QVERIFY2(player->initialize(options, &error), qPrintable(error));
        QVERIFY(playToEnd(*player, media.url()));
        player.reset();

        const std::vector<float> samples = readFloatPcm(output);
        QVERIFY(!samples.empty());
        const double outputRms = rmsOf(samples, 48000 / 2, 48000 * 17 / 10, 2, 0);
        const double measuredGainDb = 20.0 * std::log10(outputRms / tone.inputRms);
        QVERIFY2(std::abs(measuredGainDb + 6) < 0.1, qPrintable(u"measured %1 dB, expected -6 dB"_s.arg(measuredGainDb)));
        QVERIFY2(peakOf(samples) < 1.0, qPrintable(u"peak %1 dBFS"_s.arg(20 * std::log10(peakOf(samples)))));

        // The limiter also guards a boosted hot signal below 0 dBFS.
        const QString hotOutput = directory.filePath(u"hot.pcm"_s);
        MediaHttpServer hotMedia(sineWav(0.8, 997.0, 1.0).wav);
        MusicAudioPreferences hotPrefs = MusicAudioPreferences::defaults();
        hotPrefs.eqEnabled = false;
        hotPrefs.normalizationEnabled = true;
        hotPrefs.targetLufs = measurement.integratedLufs;
        hotPrefs.masterGain = 6.0;
        const FilterGraph hotGraph = soundGraph(hotPrefs, measurement, rate);
        QMap<QString, QString> hotOptions = pcmOptions(hotOutput, hotGraph.mpvAudioFilter);
        hotOptions.insert(QStringLiteral("audio-format"), QStringLiteral("float"));
        player = std::make_unique<MpvPlayer>();
        QVERIFY2(player->initialize(hotOptions, &error), qPrintable(error));
        QVERIFY(playToEnd(*player, hotMedia.url()));
        player.reset();
        const std::vector<float> hotSamples = readFloatPcm(hotOutput);
        QVERIFY(!hotSamples.empty());
        QVERIFY2(peakOf(hotSamples) < 1.0,
                 qPrintable(u"hot peak %1 dBFS"_s.arg(20 * std::log10(peakOf(hotSamples)))));
    }

    void gaplessTwoTracksJoinWithoutInsertedSilenceInMpvOutput()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const int frames = 24000; // 0.5 s at 48 kHz
        MediaHttpServer media1(constantWav(8192, frames));
        MediaHttpServer media2(constantWav(4096, frames));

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

        const QString capture = directory.filePath(u"gapless.pcm"_s);
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == QStringLiteral("/api/user/audio-preferences/")
                || request.path == QStringLiteral("/api/user/player-preferences/")) {
                return noContent();
            }
            if (request.path == QStringLiteral("/api/stream/delivery")) {
                const QJsonObject body = QJsonDocument::fromJson(request.body).object();
                const QString id = body.value(QStringLiteral("id")).toString();
                const QString url = id == QStringLiteral("song-1")
                    ? media1.url(QStringLiteral("/track"), QStringLiteral("id=song-1&exp=4102444800&sig=test"))
                    : media2.url(QStringLiteral("/track"), QStringLiteral("id=song-2&exp=4102444800&sig=test"));
                return jsonResponse(200, QJsonObject{
                    {QStringLiteral("kind"), QStringLiteral("original")},
                    {QStringLiteral("url"), url},
                    {QStringLiteral("requestId"), QJsonValue::Null},
                });
            }
            return jsonResponse(404, QJsonObject{});
        });

        PlaybackQueue queue;
        MusicEngine engine;
        engine.setQueue(&queue);
        engine.setApiClient(&api);
        engine.setLoudnessCachePath(directory.filePath(u"loudness.json"_s));
        engine.setLoudnessMeasurer(std::make_shared<NullMeasurer>());
        engine.setMpvOptionOverrides({
            {QStringLiteral("ao"), QStringLiteral("pcm")},
            {QStringLiteral("ao-pcm-file"), capture},
            {QStringLiteral("ao-pcm-waveheader"), QStringLiteral("no")},
        });
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = false;
        preferences.normalizationEnabled = false;
        engine.setAudioPreferences(preferences);
        QSignalSpy finishedSpy(&engine, &MusicEngine::playbackFinished);
        const QVariantList tracks{
            QVariantMap{{u"publicId"_s, u"song-1"_s}, {u"title"_s, u"One"_s}},
            QVariantMap{{u"publicId"_s, u"song-2"_s}, {u"title"_s, u"Two"_s}},
        };
        QVERIFY(queue.startPlaylist(u"album"_s, u"Album"_s, tracks));
        QTRY_VERIFY_WITH_TIMEOUT(finishedSpy.count() >= 1, 8000);
        engine.stop();
        QTest::qWait(100);
        QCoreApplication::processEvents();

        const std::vector<qint16> samples = readS16Pcm(capture);
        QCOMPARE(samples.size(), static_cast<size_t>(frames * 4));
        QCOMPARE(samples[static_cast<size_t>(frames - 1) * 2], static_cast<qint16>(8192));
        QCOMPARE(samples[static_cast<size_t>(frames) * 2], static_cast<qint16>(4096));
        QCOMPARE(samples.back(), static_cast<qint16>(4096));
        int silentFrames = 0;
        for (int i = 0; i < frames * 2; ++i) {
            if (samples[static_cast<size_t>(i) * 2] == 0) ++silentFrames;
        }
        QCOMPARE(silentFrames, 0);
    }

    void aPartysTrackSettlesWhilePausedAndFollowsTheSpeedInMpv()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        MusicFixture fixture;
        fixture.server.encodedIds = {u"song-1"_s};
        fixture.server.encodedBody = constantWav(1000, 48000 * 12);
        fixture.engine.setBackend(std::make_unique<MpvPlayer>());
        fixture.engine.setLocalPlayback(true);
        fixture.engine.setMpvOptionOverrides({{QStringLiteral("ao"), QStringLiteral("null")}});
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = false;
        preferences.normalizationEnabled = false;
        fixture.engine.setAudioPreferences(preferences);

        const auto settlesAt = [&fixture](double position) {
            return QTest::qWaitFor([&fixture] { return !fixture.engine.isSettling(); }, 5000)
                   && fixture.engine.state() == u"paused"_s && std::abs(fixture.engine.playhead() - position) < 0.05;
        };
        fixture.engine.loadPartyTrack(u"party-1"_s, musicTrack(u"song-1"_s, u"One"_s, 12), 3);
        QVERIFY(settlesAt(3));
        fixture.engine.seek(5);
        QVERIFY(fixture.engine.isSettling());
        QVERIFY(settlesAt(5));

        fixture.engine.setSpeed(1.5);
        fixture.engine.resume();
        QTRY_VERIFY(fixture.engine.playhead() > 5.2);
        const double from = fixture.engine.playhead();
        QElapsedTimer clock;
        clock.start();
        QTest::qWait(2000);
        const double speed = (fixture.engine.playhead() - from) * 1000.0 / static_cast<double>(clock.elapsed());
        QVERIFY2(std::abs(speed - 1.5) < 0.1, qPrintable(QString::number(speed)));
        fixture.engine.setBackend(std::make_unique<FakeMusicBackend>());
    }

    void encodedTracksPlayFromTheClientInMpv()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        const int frames = 48000;
        std::vector<qint16> ramp(static_cast<size_t>(frames) * 2);
        for (size_t i = 0; i < ramp.size(); ++i) ramp[i] = static_cast<qint16>(i / 2 % 20000 + 1);

        // The second round starts in the middle, which the engine can do only with the whole track.
        for (const double start : {0.0, 0.5}) {
            MusicFixture fixture;
            fixture.server.encodedIds = {u"song-1"_s};
            fixture.server.encodedBody = makeWav(ramp, 48000, 2);
            const QString capture = fixture.directory.filePath(u"encoded.pcm"_s);
            fixture.engine.setBackend(std::make_unique<MpvPlayer>());
            fixture.engine.setLocalPlayback(true);
            fixture.engine.setMpvOptionOverrides({{u"ao"_s, u"pcm"_s}, {u"ao-pcm-file"_s, capture},
                                                  {u"ao-pcm-waveheader"_s, u"no"_s}});
            MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
            preferences.eqEnabled = false;
            preferences.normalizationEnabled = false;
            fixture.engine.setAudioPreferences(preferences);
            QSignalSpy finished(&fixture.engine, &MusicEngine::playbackFinished);
            QVERIFY(fixture.queue.startPlaylist(u"album"_s, u"Album"_s, {musicTrack(u"song-1"_s, u"One"_s, 1)}));
            if (start > 0) fixture.engine.seek(start);
            QTRY_COMPARE_WITH_TIMEOUT(finished.size(), 1, 8000);
            QCOMPARE(fixture.engine.errorMessage(), QString());
            fixture.engine.setBackend(std::make_unique<FakeMusicBackend>());

            const std::vector<qint16> samples = readS16Pcm(capture);
            const auto first = ramp.begin() + static_cast<qsizetype>(start * frames) * 2;
            QCOMPARE(samples.size(), static_cast<size_t>(ramp.end() - first));
            QVERIFY(std::equal(samples.begin(), samples.end(), first));
        }
    }

    void aStationWhoseAddressIsAPlaylistFilePlaysInMpv()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        MediaHttpServer sound(constantWav(1000, 48000 * 20));
        const QByteArray address = sound.url(u"/live.wav"_s).toUtf8();
        const auto stationAt = [](const QString &url) {
            return QVariantMap{{u"publicId"_s, u"st-1"_s}, {u"name"_s, u"Radio One"_s}, {u"streams"_s, QVariantList{QVariantMap{{u"url"_s, url}}}}};
        };
        MusicFixture fixture;
        fixture.engine.setBackend(std::make_unique<MpvPlayer>());
        RadioPlayer &radio = *fixture.engine.radio();
        for (const auto &[path, playlist] : {std::pair{u"/listen.m3u"_s, QByteArray("#EXTM3U\n#EXTINF:-1,Radio One\n" + address + '\n')},
                                             {u"/listen.pls"_s, QByteArray("[playlist]\nNumberOfEntries=1\nFile1=" + address + '\n')}}) {
            MediaHttpServer list(playlist);
            QCOMPARE(radio.play(stationAt(list.url(path))), QString());
            QTRY_COMPARE_WITH_TIMEOUT(radio.state(), u"playing"_s, 8000);
            radio.stop();
            QCOMPARE(radio.state(), QString());
        }
        MediaHttpServer empty(QByteArray("#EXTM3U\n"));
        QCOMPARE(radio.play(stationAt(empty.url(u"/listen.m3u"_s))), QString());
        QTRY_COMPARE_WITH_TIMEOUT(radio.state(), u"failed"_s, 8000);
        fixture.engine.setBackend(std::make_unique<FakeMusicBackend>());
    }

    void bitPerfectIndicatorAndProcessedSwitchWithNullOutput()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        MediaHttpServer media(sineWav(0.25, 440.0, 2.0).wav);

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
        server.setHandler([&](const LocalHttpServer::Request &request) {
            if (request.path == QStringLiteral("/api/user/audio-preferences/")
                || request.path == QStringLiteral("/api/user/player-preferences/")) {
                return noContent();
            }
            if (request.path == QStringLiteral("/api/stream/delivery")) {
                return jsonResponse(200, QJsonObject{
                    {u"kind"_s, u"original"_s},
                    {u"url"_s, media.url(QStringLiteral("/track"), QStringLiteral("id=song-1&exp=4102444800&sig=test"))},
                    {u"requestId"_s, QJsonValue::Null},
                });
            }
            return jsonResponse(404, QJsonObject{});
        });

        PlaybackQueue queue;
        MusicEngine engine;
        engine.setQueue(&queue);
        engine.setApiClient(&api);
        engine.setLoudnessCachePath(directory.filePath(u"loudness.json"_s));
        engine.setLoudnessMeasurer(std::make_shared<NullMeasurer>());
        engine.setMpvOptionOverrides({{QStringLiteral("ao"), QStringLiteral("null")}});
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = false;
        preferences.normalizationEnabled = false;
        engine.setAudioPreferences(preferences);
        QVERIFY(queue.startPlaylist(u"album"_s, u"Album"_s,
                                    {QVariantMap{{u"publicId"_s, u"song-1"_s}, {u"title"_s, u"One"_s}}}));
        QTRY_COMPARE_WITH_TIMEOUT(engine.state(), u"playing"_s, 5000);
        QTRY_VERIFY_WITH_TIMEOUT(engine.bitPerfect(), 5000);
        QCOMPARE(engine.outputMode(), u"bit-perfect"_s);
        QVERIFY(engine.filterGraph().isEmpty());

        MusicAudioPreferences equalized = preferences;
        equalized.eqEnabled = true;
        equalized.bands[0].gain = 4;
        engine.setAudioPreferences(equalized);
        QTRY_COMPARE(engine.outputMode(), u"processed"_s);
        QVERIFY(!engine.bitPerfect());
        QVERIFY(engine.filterGraph().contains(u"biquad="_s));
        engine.stop();
    }

    void theNextEntryStartsFromTheFilterPropertyAndFollowsAChangeAsItLoads()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        const Tone tone = sineWav(0.1, 1000.0, 1.5);
        MediaHttpServer media(tone.wav);
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        const FilterGraph from = soundGraph(preferences, std::nullopt, 48000);
        preferences.bands[5].gain = 9;
        const FilterGraph to = soundGraph(preferences, std::nullopt, 48000);
        const auto commands = EqualizerChain::commandsBetween(from.stages, to.stages);
        QVERIFY(commands.has_value());
        const auto metered = [](const FilterGraph &graph) {
            return graph.mpvAudioFilter
                + u",@meter:lavfi=[astats=metadata=1:reset=1:measure_perchannel=none:measure_overall=RMS_level]"_s;
        };

        MpvPlayer player;
        QString error;
        QVERIFY2(player.initialize({{u"config"_s, u"no"_s}, {u"vo"_s, u"null"_s}, {u"vid"_s, u"no"_s},
                                    {u"idle"_s, u"yes"_s}, {u"ao"_s, u"null"_s}, {u"gapless-audio"_s, u"yes"_s},
                                    {u"af"_s, metered(from)}}, &error), qPrintable(error));
        const double input = 20.0 * std::log10(tone.inputRms);
        const auto gain = [&player, input] {
            return player.property(u"af-metadata/meter"_s).toMap().value(u"lavfi.astats.Overall.RMS_level"_s).toDouble() - input;
        };
        const auto send = [&player, &commands] {
            return std::ranges::all_of(*commands, [&player](const FilterCommand &command) {
                return player.command({u"af-command"_s, u"baander"_s, command.key, command.value, command.target});
            });
        };
        int loaded = 0;
        connect(&player, &MediaBackend::fileLoaded, &player, [&] {
            // mpv may refuse commands until the first audio arrives; the engine then sets the property.
            if (++loaded == 3 && !send()) player.setPropertyString(u"af"_s, metered(to));
        });
        QVERIFY(player.load(media.url(), 0, false));
        QVERIFY(player.command({u"loadfile"_s, media.url(), u"append"_s}));
        QVERIFY(player.command({u"loadfile"_s, media.url(), u"append"_s}));
        QTRY_VERIFY(std::abs(gain()) < 0.2);
        QVERIFY(send());
        QTRY_VERIFY(std::abs(gain() - 9) < 0.2);
        QTRY_COMPARE(loaded, 2);
        QTest::qWait(500);
        QVERIFY2(std::abs(gain()) < 0.2, qPrintable(QString::number(gain())));
        QTRY_COMPARE(loaded, 3);
        QTest::qWait(500);
        QVERIFY2(std::abs(gain() - 9) < 0.2, qPrintable(QString::number(gain())));
        player.stop();
    }

    void commandsToTheRunningFiltersSoundLikeANewGraph()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipSingle);
        const Tone tone = sineWav(0.25, 1000.0, 20.0);
        MediaHttpServer media(tone.wav);
        const auto metered = [](const FilterGraph &graph) {
            return graph.mpvAudioFilter
                + u",@meter:lavfi=[astats=metadata=1:reset=1:measure_perchannel=none:measure_overall=RMS_level]"_s;
        };
        MusicAudioPreferences before = MusicAudioPreferences::defaults();
        before.eqEnabled = true;
        before.eqMode = u"graphic"_s;
        before.compressionEnabled = true;
        before.compressorThreshold = 0;
        MusicAudioPreferences after = before;
        after.preampDb = -3;
        after.bands[5].gain = 9;
        after.compressorThreshold = -30;
        after.compressorRatio = 6;
        const FilterGraph from = soundGraph(before, std::nullopt, 48000);
        const FilterGraph to = soundGraph(after, std::nullopt, 48000);

        MpvPlayer player;
        QString error;
        QVERIFY2(player.initialize({{u"config"_s, u"no"_s}, {u"vo"_s, u"null"_s}, {u"vid"_s, u"no"_s},
                                    {u"idle"_s, u"yes"_s}, {u"ao"_s, u"null"_s}, {u"af"_s, metered(from)}}, &error),
                 qPrintable(error));
        const auto level = [&player] {
            return player.property(u"af-metadata/meter"_s).toMap().value(u"lavfi.astats.Overall.RMS_level"_s).toDouble();
        };
        const double input = 20.0 * std::log10(tone.inputRms);
        QVERIFY(player.load(media.url(), 0, false));
        QTRY_VERIFY2(std::abs(level() - input) < 0.1, qPrintable(QString::number(level())));

        const auto commands = EqualizerChain::commandsBetween(from.stages, to.stages);
        QVERIFY(commands.has_value());
        for (const FilterCommand &command : *commands) {
            QVERIFY2(player.command({u"af-command"_s, u"baander"_s, command.key, command.value, command.target}, &error),
                     qPrintable(command.key + u' ' + error));
        }
        // The compressor settles within its release time.
        QTRY_VERIFY(std::abs(level() - input) > 3);
        QTest::qWait(1000);
        const double commanded = level();
        QVERIFY(player.setPropertyString(u"af"_s, metered(to)));
        QTest::qWait(1500);
        QVERIFY2(std::abs(level() - commanded) < 0.1, qPrintable(u"%1 against %2"_s.arg(commanded).arg(level())));
        player.stop();
    }
};

QTEST_GUILESS_MAIN(MusicMpvTest)
#include "tst_music_mpv.moc"
