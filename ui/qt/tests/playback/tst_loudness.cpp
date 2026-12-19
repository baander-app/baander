#include "playback/equalizer_chain.h"
#include "playback/loudness_measure.h"

#include <QDataStream>
#include <QFile>
#include <QTemporaryDir>
#include <QTest>

#include <algorithm>
#include <cmath>
#include <vector>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

QByteArray pcm16Wav(const std::vector<float> &interleaved, int sampleRate, int channels)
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
    for (const float sample : interleaved) {
        const double clamped = std::clamp(static_cast<double>(sample), -1.0, 1.0);
        stream << static_cast<qint16>(std::lround(clamped * 32767.0));
    }
    return data;
}

std::vector<float> sine(float amplitude, double seconds, int sampleRate, int channels, double frequency = 997.0)
{
    const int frames = static_cast<int>(seconds * sampleRate);
    std::vector<float> samples(static_cast<size_t>(frames) * channels);
    for (int i = 0; i < frames; ++i) {
        const float value = static_cast<float>(amplitude * std::sin(2.0 * M_PI * frequency * i / sampleRate));
        for (int c = 0; c < channels; ++c) samples[static_cast<size_t>(i) * channels + c] = value;
    }
    return samples;
}

} // namespace

class LoudnessMeasureTest : public QObject
{
    Q_OBJECT

private slots:
    void measuresMinusEightLufsWithAudioCoreMeter()
    {
        const int rate = 48000;
        const double amplitude = std::pow(10.0, -8.0 / 20.0);
        const std::vector<float> samples = sine(static_cast<float>(amplitude), 3.0, rate, 2);
        const LoudnessMeasurement result = measureLoudnessPcm(samples.data(), static_cast<qint64>(samples.size() / 2),
                                                              rate, 2, u"s16"_s);
        QVERIFY(result.valid);
        QVERIFY2(std::abs(result.integratedLufs + 8.0) < 0.1,
                 qPrintable(u"integrated %1 LUFS"_s.arg(result.integratedLufs)));
        QVERIFY2(std::abs(result.samplePeakDbfs + 8.0) < 0.1,
                 qPrintable(u"sample peak %1 dBFS"_s.arg(result.samplePeakDbfs)));
        QVERIFY(result.truePeakDbtp >= result.samplePeakDbfs - 0.01);
        QCOMPARE(result.sampleRate, rate);
        QCOMPARE(result.channels, 2);

        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = false;
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;
        const FilterGraph graph = EqualizerChain::build(preferences, result, rate);
        QVERIFY2(std::abs(graph.normalizationGainDb + 6.0) < 0.1,
                 qPrintable(u"gain %1 dB"_s.arg(graph.normalizationGainDb)));
        QVERIFY(graph.hasLimiter);
    }

    void rejectsShortOrInvalidPcm()
    {
        const std::vector<float> shortSignal = sine(0.2f, 0.1, 48000, 2);
        QVERIFY(!measureLoudnessPcm(shortSignal.data(), static_cast<qint64>(shortSignal.size() / 2), 48000, 2).valid);
        QVERIFY(!measureLoudnessPcm(nullptr, 0, 48000, 2).valid);
    }

    void cachesMeasurementsOnTheBox()
    {
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = directory.filePath(u"loudness-cache.json"_s);
        LoudnessCache cache(path);
        QVERIFY(cache.count() == 0);
        LoudnessMeasurement measurement;
        measurement.valid = true;
        measurement.integratedLufs = -8.0;
        measurement.samplePeakDbfs = -1.0;
        measurement.truePeakDbtp = -0.8;
        measurement.sampleRate = 48000;
        measurement.channels = 2;
        measurement.sampleFormat = u"s16"_s;
        cache.store(u"song-one"_s, measurement);
        QCOMPARE(cache.count(), 1);
        QVERIFY(QFile::exists(path));

        LoudnessCache reloaded(path);
        const auto stored = reloaded.measurement(u"song-one"_s);
        QVERIFY(stored.has_value());
        QCOMPARE(stored->integratedLufs, -8.0);
        QCOMPARE(stored->samplePeakDbfs, -1.0);
        QCOMPARE(stored->sampleRate, 48000);
        QCOMPARE(stored->channels, 2);

        reloaded.remove(u"song-one"_s);
        QCOMPARE(reloaded.count(), 0);
        LoudnessCache empty(path);
        QVERIFY(!empty.measurement(u"song-one"_s).has_value());
    }

    void decodesTracksThroughExportedFfmpegWhenAvailable()
    {
        if (!FfmpegLoudnessMeasurer::available()) QSKIP("Exported FFmpeg libraries are not linked.", SkipSingle);
        QTemporaryDir directory;
        QVERIFY(directory.isValid());
        const QString path = directory.filePath(u"tone.wav"_s);
        const int rate = 48000;
        const double amplitude = std::pow(10.0, -8.0 / 20.0);
        const std::vector<float> samples = sine(static_cast<float>(amplitude), 3.0, rate, 2);
        QFile file(path);
        QVERIFY(file.open(QIODevice::WriteOnly));
        file.write(pcm16Wav(samples, rate, 2));
        file.close();

        FfmpegLoudnessMeasurer measurer;
        const LoudnessMeasurement measurement = measurer.measure(path);
        QVERIFY(measurement.valid);
        QVERIFY2(std::abs(measurement.integratedLufs + 8.0) < 0.15,
                 qPrintable(u"decoded integrated %1 LUFS"_s.arg(measurement.integratedLufs)));
        QCOMPARE(measurement.sampleRate, rate);
        QCOMPARE(measurement.channels, 2);
        QVERIFY(measurement.sampleFormat.contains(u"s16"_s));
    }
};

QTEST_GUILESS_MAIN(LoudnessMeasureTest)
#include "tst_loudness.moc"
