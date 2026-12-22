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

quint16 crc(const QByteArray &data, int bits, quint16 polynomial)
{
    quint32 value = 0;
    for (const char byte : data) {
        value ^= static_cast<quint32>(static_cast<quint8>(byte)) << (bits - 8);
        for (int bit = 0; bit < 8; ++bit) value = (value << 1) ^ ((value >> (bits - 1)) & 1 ? polynomial : 0u);
    }
    return static_cast<quint16>(value & ((1u << bits) - 1));
}

/** One FLAC frame of uncompressed 16-bit samples at 48 kHz, with the same sound on the first two channels only. */
QByteArray flacFrame(int number, int channels, const std::vector<float> &sound)
{
    QByteArray frame;
    QDataStream stream(&frame, QIODevice::WriteOnly);
    // A blocksize of its own (0111) at 48 kHz (1010), then the channels and 16 bits a sample (100).
    stream << quint16(0xFFF8) << quint8(0x7A) << quint8((channels - 1) << 4 | 0x08);
    stream << quint8(number) << quint16(sound.size() - 1);
    stream << quint8(crc(frame, 8, 0x07));
    for (int channel = 0; channel < channels; ++channel) {
        stream << quint8(0x02);
        for (const float sample : sound) stream << qint16(channel < 2 ? std::lround(sample * 32767.0f) : 0);
    }
    stream << crc(frame, 16, 0x8005);
    return frame;
}

/** A FLAC file whose header says stereo and whose second half is in 5.1. */
QByteArray flacThatWidens(const std::vector<float> &sound, int blockSize)
{
    const int frames = static_cast<int>(sound.size()) / blockSize;
    QByteArray file("fLaC");
    QDataStream stream(&file, QIODevice::Append);
    // One STREAMINFO block: block sizes, unknown frame sizes, then rate, channels, bits and length, and no checksum.
    stream << quint32(0x80000022) << quint16(blockSize) << quint16(blockSize) << quint32(0) << quint16(0);
    stream << (quint64(48000) << 44 | quint64(1) << 41 | quint64(15) << 36 | quint64(frames) * quint64(blockSize)) << quint64(0) << quint64(0);
    for (int number = 0; number < frames; ++number) {
        const auto start = sound.begin() + number * blockSize;
        file += flacFrame(number, number < frames / 2 ? 2 : 6, {start, start + blockSize});
    }
    return file;
}

} // namespace

class LoudnessMeasureTest : public QObject
{
    Q_OBJECT

private slots:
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

    void aFileThatChangesItsChannelsIsMeasuredWhole()
    {
        if (!FfmpegLoudnessMeasurer::available()) QSKIP("Exported FFmpeg libraries are not linked.", SkipSingle);
        QTemporaryDir directory;
        QFile file(directory.filePath(u"wider.flac"_s));
        QVERIFY(file.open(QIODevice::WriteOnly));
        file.write(flacThatWidens(sine(static_cast<float>(std::pow(10.0, -8.0 / 20.0)), 4.0, 48000, 1), 4096));
        file.close();

        const LoudnessMeasurement measurement = FfmpegLoudnessMeasurer().measure(file.fileName());
        QVERIFY(measurement.valid);
        QCOMPARE(measurement.channels, 2);
        QVERIFY2(std::abs(measurement.integratedLufs + 8.0) < 0.15,
                 qPrintable(u"decoded integrated %1 LUFS"_s.arg(measurement.integratedLufs)));
    }
};

QTEST_GUILESS_MAIN(LoudnessMeasureTest)
#include "tst_loudness.moc"
