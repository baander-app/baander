#include "playback/mpv_player.h"
#include "playback/music_engine.h"

#include "media_http_server.h"
#include "music_fixture.h"

#include "baander/client/media/equalizer_chain.h"
#include "baander/client/media/sound_chain.h"

#include <QDataStream>
#include <QDateTime>
#include <QElapsedTimer>
#include <QFile>
#include <QJsonDocument>
#include <QJsonObject>
#include <QSignalSpy>
#include <QTemporaryDir>
#include <QTest>
#include <QTimer>

#include <algorithm>
#include <cmath>
#include <cstring>
#include <functional>
#include <memory>
#include <numbers>
#include <tuple>
#include <utility>
#include <vector>

using namespace Qt::StringLiterals;
using namespace baander::core;
using namespace baander::playback;

namespace {

/** The mask has a bit for each speaker, in the order of the channels. */
QByteArray makeWav(const std::vector<qint16> &interleaved, int sampleRate, int channels, quint32 speakers = 0)
{
    QByteArray data;
    QDataStream stream(&data, QIODevice::WriteOnly);
    stream.setByteOrder(QDataStream::LittleEndian);
    const quint32 dataSize = static_cast<quint32>(interleaved.size() * 2);
    stream.writeRawData("RIFF", 4);
    const quint32 formatSize = speakers == 0 ? 16 : 40;
    stream << static_cast<quint32>(20 + formatSize + dataSize);
    stream.writeRawData("WAVE", 4);
    stream.writeRawData("fmt ", 4);
    stream << formatSize;
    stream << static_cast<quint16>(speakers == 0 ? 1 : 0xFFFE);
    stream << static_cast<quint16>(channels);
    stream << static_cast<quint32>(sampleRate);
    stream << static_cast<quint32>(sampleRate * channels * 2);
    stream << static_cast<quint16>(channels * 2);
    stream << static_cast<quint16>(16);
    if (speakers != 0) {
        stream << static_cast<quint16>(22) << static_cast<quint16>(16) << speakers << static_cast<quint16>(1);
        stream.writeRawData("\x00\x00\x00\x00\x10\x00\x80\x00\x00\xAA\x00\x38\x9B\x71", 14);
    }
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

/** A tone of the same phase on each channel, which is quieter the higher the number of the channel is. */
std::vector<qint16> toneSamples(double amplitude, double frequency, int frames, int sampleRate = 48000, int channels = 2)
{
    std::vector<qint16> samples;
    samples.reserve(static_cast<size_t>(frames) * channels);
    for (int i = 0; i < frames; ++i) {
        const double value = 32767.0 * amplitude * std::sin(2.0 * std::numbers::pi * frequency * i / sampleRate);
        for (int channel = 0; channel < channels; ++channel) samples.push_back(static_cast<qint16>(std::lround(value / (1 + channel))));
    }
    return samples;
}

std::vector<float> readFloatPcm(const QString &path)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly)) return {};
    const QByteArray bytes = file.readAll();
    std::vector<float> samples(static_cast<size_t>(bytes.size() / 4));
    std::memcpy(samples.data(), bytes.constData(), samples.size() * 4);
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

using Sound = std::vector<baander::client::SoundStage>;

struct Song
{
    std::vector<qint16> samples;
    Sound sound;
};

/** Every kind of stage, on a sound that the compressor and the limiter turn down. */
Sound everyStage(double sampleRate = 48000)
{
    baander::client::AudioPreferences preferences;
    preferences.bands[1].gain = 6;
    preferences.bands[8].gain = -4;
    preferences.compressionEnabled = preferences.stereoEnabled = preferences.crossfeedEnabled = preferences.normalizationEnabled = true;
    preferences.masterGain = 3;
    return baander::client::soundStages(preferences, std::nullopt, sampleRate, 100);
}

/** What a chain makes of the songs, one after the other. */
std::vector<float> chained(const std::vector<Song> &songs, int sampleRate = 48000, std::vector<std::uint8_t> opposite = {1, 0})
{
    baander::client::SoundChain chain(songs.front().sound, sampleRate, std::move(opposite));
    std::vector<float> all;
    for (const Song &song : songs) {
        chain.set(song.sound);
        std::vector<float> samples;
        samples.reserve(song.samples.size() + chain.delay() * chain.channels());
        for (const qint16 sample : song.samples) samples.push_back(static_cast<float>(sample) / 32768);
        size_t frames = chain.process(std::span<const float>(samples), samples.data());
        samples.resize(song.samples.size() + chain.delay() * chain.channels());
        frames += chain.end(samples.data() + frames * chain.channels());
        all.insert(all.end(), samples.begin(), samples.begin() + static_cast<std::ptrdiff_t>(frames * chain.channels()));
    }
    return all;
}

/** More than the output into a file takes while it is paused, 65536 frames. A shorter first song would end before it is let go. */
constexpr int kLong = 90'000;

/** Plays songs into a file, as fast as mpv can. */
class Render
{
public:
    explicit Render(const std::vector<Song> &songs, int sampleRate = 48000, int channels = 2, const QMap<QString, QString> &options = {}, quint32 speakers = 0)
    {
        QMap<QString, QString> all{{u"ao"_s, u"pcm"_s}, {u"ao-pcm-file"_s, path()}, {u"ao-pcm-waveheader"_s, u"no"_s}, {u"audio-format"_s, u"float"_s}};
        all.insert(options);
        player.setOptionOverrides(all);
        auto mpv = std::make_unique<MpvPlayer>();
        backend = mpv.get();
        player.setBackend(std::move(mpv));
        player.setHandlers({.started = [this](baander::client::ItemId id) { started = id; },
                            .ended = [this](baander::client::ItemId id, baander::client::PlayerEnd) { ended = id; }});
        for (const Song &song : songs) {
            const QString file = directory.filePath(u"%1.wav"_s.arg(++last));
            QFile wav(file);
            if (wav.open(QIODevice::WriteOnly)) wav.write(makeWav(song.samples, sampleRate, channels, speakers));
            items.push_back({.id = last, .url = file.toStdString(), .sound = song.sound});
        }
    }

    /** Holds the first song until the others stand behind it. */
    bool open()
    {
        if (!player.open(items.front(), true)) return false;
        return std::ranges::all_of(items.begin() + 1, items.end(), [this](const auto &item) { return player.append(item); });
    }

    std::vector<float> play()
    {
        player.setPaused(started, false);
        // A song ends when mpv has decoded it, and the file is whole when its output is closed.
        const auto isWritten = [this] { return ended == last && backend->propertyString(u"current-ao"_s).isEmpty(); };
        return QTest::qWaitFor(isWritten, 20'000) ? readFloatPcm(path()) : std::vector<float>();
    }

    std::vector<float> openAndPlay()
    {
        if (!open() || !QTest::qWaitFor([this] { return started == 1; })) return {};
        return play();
    }

    QString path() const { return directory.filePath(u"output.pcm"_s); }

    QTemporaryDir directory;
    MpvMusicPlayer player;
    MpvPlayer *backend = nullptr;
    std::vector<baander::client::PlayerItem> items;
    baander::client::ItemId last = 0;
    baander::client::ItemId started = 0;
    baander::client::ItemId ended = 0;
};

/** The largest step from one sample of a channel to the next. */
double largestStep(std::span<const float> samples, size_t channels = 2)
{
    double most = 0;
    for (size_t i = channels; i < samples.size(); ++i) most = std::max(most, std::abs(double{samples[i]} - samples[i - channels]));
    return most;
}

double peakOf(std::span<const float> samples)
{
    double peak = 0;
    for (const float sample : samples) peak = std::max(peak, std::abs(double{sample}));
    return peak;
}

} // namespace

class MusicMpvTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipAll);
    }

    void mpvPlaysWhatTheSoundChainMakes()
    {
        using namespace baander::client;
        for (const int rate : {44100, 48000}) {
            const std::vector<qint16> tone = toneSamples(0.8, 210, kLong, rate);
            const Sound all = everyStage(rate);
            std::vector<Sound> sounds{all, {}};
            for (const SoundStage &stage : all) sounds.push_back({stage});
            for (const Sound &sound : sounds) {
                Render render({{tone, sound}}, rate);
                const std::vector<float> output = render.openAndPlay();
                QCOMPARE(output.size(), tone.size());
                const std::vector<float> expected = chained({{tone, sound}}, rate);
                QVERIFY2(output == expected, qPrintable(describeSound(sound).join(u", "_s)));
            }
        }
    }

    void surroundSoundKeepsItsChannels_data()
    {
        QTest::addColumn<quint32>("speakers");
        QTest::addColumn<QByteArray>("opposite");
        // Front, centre, low frequencies, back, back centre and side are the bits 0x3, 0x4, 0x8, 0x30, 0x100 and 0x600.
        QTest::newRow("quad") << 0x33u << QByteArray("\1\0\3\2", 4);
        QTest::newRow("4.0") << 0x107u << QByteArray("\1\0\2\3", 4);
        QTest::newRow("5.1") << 0x3Fu << QByteArray("\1\0\2\3\5\4", 6);
        QTest::newRow("6.1") << 0x70Fu << QByteArray("\1\0\2\3\4\6\5", 7);
        QTest::newRow("7.1") << 0x63Fu << QByteArray("\1\0\2\3\5\4\7\6", 8);
    }

    void surroundSoundKeepsItsChannels()
    {
        QFETCH(quint32, speakers);
        QFETCH(QByteArray, opposite);
        const int channels = static_cast<int>(opposite.size());
        const std::vector<Song> songs{{toneSamples(0.5, 300, kLong, 48000, channels), everyStage()}};
        Render render(songs, 48000, channels, {{u"audio-channels"_s, QString::fromUtf8(QTest::currentDataTag())}}, speakers);
        QVERIFY(render.openAndPlay() == chained(songs, 48000, {opposite.begin(), opposite.end()}));
    }

    void songsCutFromOnePieceStayOnePiece()
    {
        // The second cut is a song shorter than what the limiter looks ahead.
        const std::vector<qint16> whole = toneSamples(0.2, 60, kLong + 30'000);
        const auto part = [&whole](int from, int to) { return std::vector<qint16>(whole.begin() + 2 * from, whole.begin() + 2 * to); };
        baander::client::AudioPreferences preferences;
        preferences.bands[1].gain = 9;
        preferences.normalizationEnabled = true;
        const Sound sound = baander::client::soundStages(preferences, std::nullopt, 48000, 100);
        const std::vector<float> uncut = Render({{whole, sound}}).openAndPlay();
        QCOMPARE(uncut.size(), whole.size());
        Render cut({{part(0, kLong + 1), sound}, {part(kLong + 1, kLong + 101), sound}, {part(kLong + 101, kLong + 30'000), sound}});
        QVERIFY(cut.openAndPlay() == uncut);

        // The limiter takes 10 dB, and the join has no step that the tone has not.
        Sound loud = sound;
        loud.front() = baander::client::Gain{.factor = 6};
        const std::vector<Song> songs{{part(0, kLong), loud}, {part(kLong, kLong + 30'000), loud}};
        const std::vector<float> limited = Render(songs).openAndPlay();
        QCOMPARE(limited.size(), whole.size());
        QVERIFY(peakOf(limited) <= 0.8913);
        QVERIFY(largestStep(std::span(limited).subspan(2 * kLong - 1000, 2000)) <= 1.05 * largestStep(std::span(limited).first(2 * kLong - 1000)));
        QVERIFY(limited == chained(songs));
    }

    void eachSongBeginsWithItsOwnSound()
    {
        const std::vector<qint16> constant(2 * kLong, 16'384);
        const std::vector<Song> songs{{constant, {baander::client::Gain{.factor = 0.5}}}, {constant, {baander::client::Gain{.factor = 0.25}}}};
        const std::vector<float> output = Render(songs).openAndPlay();
        QCOMPARE(output.size(), 2 * constant.size());
        QCOMPARE(output[constant.size() - 1], 0.25f);
        // It goes over to the other one within a tenth of a second.
        QVERIFY(output[constant.size() + 2 * 2400] < 0.2f);
        QCOMPARE(output[constant.size() + 2 * 5100], 0.125f);
        QVERIFY(largestStep(output) < 0.0001);
    }

    void aSoundThatChangesWhileItPlaysLosesNothingAndMakesNoClick()
    {
        // About a minute, which mpv plays within a second.
        const std::vector<qint16> tone = toneSamples(0.1, 220, 48'000 * 60);
        const auto shelf = [](double gain) {
            baander::client::AudioPreferences preferences;
            preferences.bands[3].gain = gain;
            Sound sound = baander::client::soundStages(preferences, std::nullopt, 48000, 100);
            if (gain > 0) {
                sound.insert(sound.begin(), baander::client::ChannelMatrix{.direct = 0.7, .cross = 0.3});
                sound.push_back(baander::client::Limiter{.limit = 0.8});
            }
            return sound;
        };
        Render render({{tone, shelf(0)}});
        QVERIFY(render.open());
        QTRY_COMPARE(render.started, 1);
        int changes = 0;
        QTimer slider;
        connect(&slider, &QTimer::timeout, &slider, [&] { render.player.setSound(1, shelf(++changes % 2 == 0 ? -11 : 11)); });
        slider.start(2);
        const std::vector<float> output = render.play();
        QVERIFY2(changes > 1, qPrintable(QString::number(changes)));
        QCOMPARE(output.size(), tone.size());
        QVERIFY(peakOf(output) > 0.15);
        // The loudest tone's own step, four times as loud as the input.
        QVERIFY2(largestStep(output) < 4 * 0.1 * 2 * std::numbers::pi * 220 / 48000, qPrintable(QString::number(largestStep(output))));
    }

    void aJumpBeginsWithTheSoundOfNow()
    {
        const std::vector<qint16> constant(2 * 48'000 * 4, 16'384);
        Render render({{constant, {baander::client::Gain{.factor = 0.5}}}});
        QVERIFY(render.open());
        QTRY_COMPARE(render.started, 1);
        render.player.setSound(1, {baander::client::Gain{.factor = 0.25}});
        render.player.seek(1, 3);
        // mpv filters ahead of the output while it is paused, so the file has a part from before the jump.
        const std::vector<float> output = render.play();
        QVERIFY(output.size() >= 2 * 48'000);
        QVERIFY(std::ranges::all_of(std::span(output).last(2 * 48'000), [](float sample) { return sample == 0.125f; }));
    }

    void aStationBehindAPlaylistFileHasItsSound()
    {
        const std::vector<qint16> constant(2 * kLong, 16'384);
        Render render({{constant, {baander::client::Gain{.factor = 0.5}}}});
        const QString list = render.directory.filePath(u"station.m3u"_s);
        QFile file(list);
        QVERIFY(file.open(QIODevice::WriteOnly));
        file.write("#EXTM3U\n" + QByteArray::fromStdString(render.items.front().url) + '\n');
        file.close();
        render.items.front().url = list.toStdString();
        const std::vector<float> output = render.openAndPlay();
        QCOMPARE(output.size(), constant.size());
        QVERIFY(std::ranges::all_of(output, [](float sample) { return sample == 0.25f; }));
    }

    void aFilterEndsWithTheSongThatGotIt()
    {
        const std::vector<qint16> constant(48'000, 16'384);
        const Sound half{baander::client::Gain{.factor = 0.5}};
        // In real time, so that a song still plays when it says that it has begun.
        Render render({{constant, {}}, {constant, half}, {constant, {}}}, 48000, 2, {{u"ao"_s, u"null"_s}});
        render.player.setExclusive(true);
        QVERIFY(render.player.open(render.items[0], true));
        QTRY_COMPARE(render.started, 1);
        QVERIFY(render.backend->propertyString(u"af"_s).isEmpty());
        // Processing goes on during the first song and off behind the second.
        render.player.setExclusive(false);
        render.player.setSound(1, half);
        QVERIFY(render.backend->propertyString(u"af"_s).contains(u"baander_sound"_s));
        QVERIFY(render.player.append(render.items[1]));
        QStringList filters;
        connect(render.backend, &MediaBackend::fileLoaded, render.backend, [&] { filters.append(render.backend->propertyString(u"af"_s)); });
        connect(render.backend, &MediaBackend::endFile, render.backend, [&] { filters.append(u"end"_s); });
        render.player.setPaused(1, false);
        QTRY_COMPARE(render.ended, 2);
        QVERIFY(render.backend->propertyString(u"af"_s).isEmpty());
        render.player.setExclusive(true);
        QVERIFY(render.player.open(render.items[2], false));
        QTRY_COMPARE(render.ended, 3);
        QCOMPARE(filters.size(), 5);
        QVERIFY(filters[1].contains(u"baander_sound"_s));
        QCOMPARE(filters[3], QString());
    }

    void theSpectrumGoesOnInTheNextSongAndTouchesNoSample()
    {
        const std::vector<Song> songs{{toneSamples(0.25, 1000, kLong), everyStage()}, {toneSamples(0.25, 1000, kLong), everyStage()}};
        QObject viewer;
        Render watched(songs);
        watched.player.analysis().watch(&viewer);
        QVERIFY(watched.openAndPlay() == chained(songs));

        Render heard(songs, 48000, 2, {{u"ao"_s, u"null"_s}});
        heard.player.analysis().watch(&viewer);
        heard.player.analysis().setPlayhead([] { return 1e9; });
        QVERIFY(heard.open());
        QTRY_COMPARE(heard.started, 1);
        heard.player.setPaused(1, false);
        QTRY_COMPARE(heard.started, 2);
        heard.player.analysis().reset();
        QTRY_VERIFY(heard.player.analysis().leftDb() > -30);
        QTRY_COMPARE(heard.ended, 2);
    }

    void theSpectrumComesAndGoesBesideTheSound()
    {
        const std::vector<Song> songs{{toneSamples(0.25, 220, 48'000 * 60), everyStage()}};
        Render render(songs);
        QVERIFY(render.open());
        QTRY_COMPARE(render.started, 1);
        QObject viewer;
        int changes = 0;
        QTimer viewing;
        connect(&viewing, &QTimer::timeout, &viewing, [&] {
            if (++changes % 2 == 1) render.player.analysis().watch(&viewer);
            else render.player.analysis().unwatch(&viewer);
        });
        viewing.start(5);
        const std::vector<float> output = render.play();
        QVERIFY2(changes > 1, qPrintable(QString::number(changes)));
        QCOMPARE(output.size(), songs.front().samples.size());
        QVERIFY(output == chained(songs));
    }

    void songsThatCloseWhileTheyPlayLetGoOfTheirSound()
    {
        const std::vector<qint16> tone = toneSamples(0.25, 440, 48'000 * 10);
        Render render({{tone, everyStage()}, {tone, everyStage()}, {tone, everyStage()}}, 48000, 2, {{u"ao"_s, u"null"_s}});
        baander::client::ItemId id = 0;
        for (int round = 0; round < 8; ++round) {
            for (auto &item : render.items) item.id = ++id;
            QVERIFY(render.player.open(render.items[0], false));
            QVERIFY(render.player.append(render.items[1]));
            QTRY_COMPARE(render.started, render.items[0].id);
            QVERIFY(render.player.openBeside(render.items[2]));
            QTRY_COMPARE(render.started, render.items[2].id);
            QTest::qWait(20);
            for (const auto &item : render.items) render.player.setSound(item.id, {});
            render.player.seek(render.items[2].id, 5);
            render.player.close(render.items[0].id);
            QTest::qWait(20);
            render.player.close(render.items[2].id);
        }
    }

    void gaplessTwoTracksJoinWithoutInsertedSilenceInMpvOutput()
    {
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
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        MediaHttpServer media(makeWav(toneSamples(0.25, 440, 96'000), 48000, 2));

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
        QVERIFY(engine.soundStages().isEmpty());

        MusicAudioPreferences equalized = preferences;
        equalized.eqEnabled = true;
        equalized.bands[0].gain = 4;
        engine.setAudioPreferences(equalized);
        QTRY_COMPARE(engine.outputMode(), u"processed"_s);
        QVERIFY(!engine.bitPerfect());
        QCOMPARE(engine.soundStages().size(), 11);
        engine.stop();
    }
};

QTEST_GUILESS_MAIN(MusicMpvTest)
#include "tst_music_mpv.moc"
