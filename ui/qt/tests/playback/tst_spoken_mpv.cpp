#include "playback/mpv_player.h"

#include "core/bridge/qt_loop_host.h"

#include "media_http_server.h"
#include "music_fixture.h"

#include "baander/client/playback/spoken_player.h"

#include <QDataStream>
#include <QElapsedTimer>
#include <QFile>
#include <QSignalSpy>
#include <QTest>

#include <algorithm>
#include <atomic>
#include <cmath>
#include <cstring>
#include <memory>
#include <numbers>
#include <span>
#include <vector>

using namespace Qt::StringLiterals;
using namespace baander::playback;
using namespace std::chrono_literals;
namespace client = baander::client;

namespace {

/** One channel of 16 bits. */
QByteArray wavOf(double frequency, double seconds, int sampleRate = 48'000)
{
    const int frames = static_cast<int>(std::lround(seconds * sampleRate));
    QByteArray data;
    QDataStream stream(&data, QIODevice::WriteOnly);
    stream.setByteOrder(QDataStream::LittleEndian);
    stream.writeRawData("RIFF", 4);
    stream << static_cast<quint32>(36 + frames * 2);
    stream.writeRawData("WAVEfmt ", 8);
    stream << quint32{16} << quint16{1} << quint16{1} << static_cast<quint32>(sampleRate) << static_cast<quint32>(sampleRate * 2) << quint16{2} << quint16{16};
    stream.writeRawData("data", 4);
    stream << static_cast<quint32>(frames * 2);
    for (int i = 0; i < frames; ++i) stream << static_cast<qint16>(std::lround(8000 * std::sin(2 * std::numbers::pi * frequency * i / sampleRate)));
    return data;
}

std::vector<float> readSamples(const QString &path)
{
    QFile file(path);
    if (!file.open(QIODevice::ReadOnly)) return {};
    const QByteArray bytes = file.readAll();
    std::vector<float> samples(static_cast<size_t>(bytes.size()) / sizeof(float));
    std::memcpy(samples.data(), bytes.constData(), samples.size() * sizeof(float));
    return samples;
}

/** Goertzel's algorithm: the power of one frequency. */
double powerOf(std::span<const float> samples, double frequency, int sampleRate)
{
    const double coefficient = 2 * std::cos(2 * std::numbers::pi * frequency / sampleRate);
    double last = 0;
    double before = 0;
    for (const float sample : samples) before = std::exchange(last, sample + coefficient * last - before);
    return last * last + before * before - coefficient * last * before;
}

/** The longest time without a sound, in seconds. */
double longestSilence(std::span<const float> samples, int sampleRate)
{
    size_t longest = 0;
    size_t silent = 0;
    for (const float sample : samples) longest = std::max(longest, silent = std::abs(sample) < 0.001f ? silent + 1 : 0);
    return static_cast<double>(longest) / sampleRate;
}

/** Counts what it is asked to measure. */
class CountingMeasurer : public LoudnessMeasurer
{
public:
    LoudnessMeasurement measure(const QString &) override
    {
        ++asked;
        return {};
    }
    std::atomic<int> asked = 0;
};

/** The player of books on the real mpv, which writes its sound into a file as fast as it can. */
struct Book : MusicFixture
{
    explicit Book(int sampleRate = 48'000) : spoken(baander::core::appLoop(), engine.coreMusic(), authority)
    {
        engine.setLocalPlayback(true);
        engine.setLoudnessMeasurer(measurer);
        engine.setBackend(std::make_unique<MpvPlayer>());
        engine.setMpvOptionOverrides({{u"ao"_s, u"pcm"_s}, {u"ao-pcm-file"_s, output()}, {u"ao-pcm-waveheader"_s, u"no"_s},
                                      // On a slow machine mpv opens its output anew for a file, which would begin the recording again.
                                      {u"ao-pcm-append"_s, u"yes"_s},
                                      {u"audio-format"_s, u"float"_s}, {u"audio-samplerate"_s, QString::number(sampleRate)}, {u"audio-channels"_s, u"mono"_s}});
        spoken.setApiClient(&api.coreClient());
    }
    ~Book() { release(); }

    QString output() const { return directory.filePath(u"output.pcm"_s); }
    void add(const QByteArray &file, double seconds)
    {
        media.push_back(std::make_unique<MediaHttpServer>(file));
        const QString id = u"part-%1"_s.arg(media.size());
        server.urls.insert(id, media.back()->url(u"/part"_s, u"id=%1&exp=4102444800&sig=test"_s.arg(id)));
        item.files.push_back({.publicId = id.toStdString(), .start = item.duration, .duration = seconds});
        item.duration += seconds;
    }
    /** Closes the output, so that its file is whole. */
    void release() { engine.setBackend(std::make_unique<FakeMusicBackend>()); }

    client::PlaybackAuthority authority;
    client::SpokenPlayer spoken;
    client::SpokenItem item{.publicId = "book-1", .title = "The Lighthouse Keeper", .byline = {}, .coverUrl = {}, .files = {}, .chapters = {}};
    std::shared_ptr<CountingMeasurer> measurer = std::make_shared<CountingMeasurer>();
    std::vector<std::unique_ptr<MediaHttpServer>> media;
};

} // namespace

class SpokenMpvTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
        if (!MpvPlayer::available()) QSKIP("libmpv is not built into this client.", SkipAll);
    }

    void aBookPlaysToItsEndFasterAndProcessed()
    {
        Book book;
        const std::vector<double> tones{440, 660, 880};
        for (const double tone : tones) book.add(wavOf(tone, 2.4), 2.4);
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = preferences.normalizationEnabled = true;
        preferences.bands[4].gain = 4;
        book.engine.setAudioPreferences(preferences);
        QSignalSpy finished(&book.engine, &MusicEngine::playbackFinished);
        book.spoken.open(book.item, 0, 1.5, false);
        QTRY_COMPARE_WITH_TIMEOUT(finished.size(), 1, 20'000);
        QCOMPARE(book.engine.errorMessage(), QString());
        QCOMPARE(book.spoken.position(), book.item.duration);
        QCOMPARE(book.engine.outputMode(), u"processed"_s);
        QCOMPARE(book.measurer->asked.load(), 0);
        QVERIFY(book.server.plays.isEmpty());
        book.release();

        const std::vector<float> samples = readSamples(book.output());
        const double seconds = static_cast<double>(samples.size()) / 48'000;
        QVERIFY2(std::abs(seconds - book.item.duration / 1.5) < 0.1, qPrintable(QString::number(seconds)));
        QVERIFY2(longestSilence(std::span(samples).subspan(4800, samples.size() - 9600), 48'000) < 0.03,
                 qPrintable(QString::number(longestSilence(samples, 48'000))));
        for (size_t part = 0; part < tones.size(); ++part) {
            const auto middle = static_cast<size_t>((static_cast<double>(part) + 0.5) * seconds / 3 * 48'000);
            const std::span heard = std::span(samples).subspan(middle - 4800, 9600);
            // The pitch is that of the file, and not half as high again.
            QVERIFY(powerOf(heard, tones[part], 48'000) > 100 * powerOf(heard, tones[part] * 1.5, 48'000));
        }
    }

    void aPlaceInTheNextFileIsReachedAndASpeedChangesWhileItPlays()
    {
        Book book;
        for (const double tone : {440.0, 660.0}) book.add(wavOf(tone, 20), 20);
        book.engine.setMpvOptionOverrides({{u"ao"_s, u"null"_s}});
        book.spoken.open(book.item, 5, 1, true);
        QTRY_COMPARE_WITH_TIMEOUT(book.spoken.state(), client::MusicState::Paused, 8000);
        QTRY_VERIFY(!book.engine.coreMusic().isSettling());
        QCOMPARE(book.spoken.position(), 5.0);
        book.spoken.seek(23);
        book.spoken.play();
        QTRY_VERIFY_WITH_TIMEOUT(book.spoken.position() > 23.2, 8000);
        QVERIFY(book.spoken.position() < 26);
        book.spoken.setRate(3);
        QElapsedTimer clock;
        const double before = book.spoken.position();
        clock.start();
        QTRY_VERIFY_WITH_TIMEOUT(book.spoken.position() > before + 6, 8000);
        QVERIFY2(clock.elapsed() < 4000, qPrintable(QString::number(clock.elapsed())));
        QVERIFY(!book.engine.bitPerfect());
    }

    /** The folder has the files of an hour that SpokenAudioFiles::writeHours() of baander-media-metadata makes. */
    void aLongFileGoesOnAtThePlace_data()
    {
        QTest::addColumn<QString>("name");
        for (const QString &name : {u"vbr.mp3"_s, u"vbr-no-length.mp3"_s, u"cbr.mp3"_s, u"aac.m4b"_s, u"opus.opus"_s, u"flac.flac"_s}) {
            QTest::newRow(qPrintable(name)) << name;
        }
    }

    void aLongFileGoesOnAtThePlace()
    {
        QFETCH(QString, name);
        QFile file(qEnvironmentVariable("BAANDER_SPOKEN_HOURS") + u'/' + name);
        if (!qEnvironmentVariableIsSet("BAANDER_SPOKEN_HOURS") || !file.open(QIODevice::ReadOnly)) QSKIP("BAANDER_SPOKEN_HOURS names no folder with the file.");
        constexpr int kRate = 8000;
        constexpr double kPlace = 3000;
        Book book(kRate);
        book.add(file.readAll(), 3600);
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = preferences.normalizationEnabled = false;
        book.engine.setAudioPreferences(preferences);
        QElapsedTimer clock;
        clock.start();
        book.spoken.open(book.item, kPlace, 1, false);
        QTRY_VERIFY_WITH_TIMEOUT(QFile(book.output()).size() > kRate * 4 * 3, 30'000);
        const qint64 reached = clock.elapsed();
        book.release();

        const std::vector<float> samples = readSamples(book.output());
        const auto first = std::ranges::find_if(samples, [](float sample) { return std::abs(sample) > 0.01f; });
        const std::span heard(std::ranges::next(first, kRate / 5, samples.end()), static_cast<size_t>(kRate / 5));
        const auto loudest = [&heard](double lowest, double step) {
            int mark = 0;
            for (int other = 1; other < 60; ++other) {
                if (powerOf(heard, lowest + step * other, kRate) > powerOf(heard, lowest + step * mark, kRate)) mark = other;
            }
            return mark;
        };
        // One tone names the minute, and a second one the second within it.
        const int place = loudest(400, 20) * 60 + loudest(2000, 25);
        qInfo("%s: %d seconds, reached in %lld ms", qPrintable(name), place, static_cast<long long>(reached));
        QVERIFY2(std::abs(place - kPlace) <= 2, qPrintable(QString::number(place)));
    }
};

QTEST_GUILESS_MAIN(SpokenMpvTest)
#include "tst_spoken_mpv.moc"
