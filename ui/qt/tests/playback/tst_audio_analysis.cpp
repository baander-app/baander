#include "playback/audio_analysis.h"

#include <QScopeGuard>
#include <QSignalSpy>
#include <QTest>

#include <algorithm>
#include <clocale>
#include <cmath>
#include <limits>
#include <numbers>
#include <string>
#include <thread>
#include <vector>

#if BAANDER_QT_HAVE_FFMPEG
extern "C" {
#include <libavutil/channel_layout.h>
}
#endif

using namespace baander::playback;

#if BAANDER_QT_HAVE_FFMPEG
namespace {

/** A tone with this RMS level in dBFS on each channel, in the blocks that decoders give. */
void feed(const SampleListener &listener, int frequency, double seconds, double from, double level, int rate = 48000, int channels = 2)
{
    const double amplitude = std::numbers::sqrt2 * std::pow(10.0, level / 20);
    const int frames = static_cast<int>(std::lround(seconds * rate));
    std::vector<float> samples;
    for (int frame = 0; frame < frames; ++frame) {
        const auto sample = static_cast<float>(amplitude * std::sin(2 * std::numbers::pi * frequency * frame / rate));
        samples.insert(samples.end(), static_cast<std::size_t>(channels), sample);
    }
    std::span<const float> rest(samples);
    for (int frame = 0; !rest.empty(); frame += 1152) {
        const auto block = rest.first(std::min<std::size_t>(rest.size(), 1152 * static_cast<std::size_t>(channels)));
        listener(block, from + static_cast<double>(frame) / rate);
        rest = rest.subspan(block.size());
    }
}

const AVChannelLayout kStereo = AV_CHANNEL_LAYOUT_STEREO;

} // namespace
#endif

class AudioAnalysisTest : public QObject
{
    Q_OBJECT

private slots:
    void initTestCase()
    {
#if !BAANDER_QT_HAVE_FFMPEG
        QSKIP("FFmpeg is not built into this client.", SkipAll);
#endif
    }

#if BAANDER_QT_HAVE_FFMPEG
    void theLanguageOfTheComputerChangesNothing()
    {
        const std::string before = std::setlocale(LC_ALL, nullptr);
        const auto restore = qScopeGuard([&before] { std::setlocale(LC_ALL, before.c_str()); });
        // With a decimal comma and, on macOS, an order of letters in which `c` lies between `A` and `Z`.
        if (std::setlocale(LC_ALL, "da_DK.UTF-8") == nullptr) QSKIP("This computer has no Danish.");
        AudioAnalysis analysis;
        QObject viewer;
        analysis.watch(&viewer);
        QVERIFY(analysis.tap()(48000, kStereo));
    }

    void aToneOf1KhzPeaksInThe1KhzBand()
    {
        AudioAnalysis analysis;
        QObject viewer;
        analysis.watch(&viewer);
        const auto listener = analysis.tap()(48000, kStereo);
        QVERIFY(listener);
        // mpv hands the samples over on a thread of its own.
        std::thread([&listener] { feed(listener, 1000, 2, 0, -21.07); }).join();
        const qsizetype reference = AudioAnalysis::frequencies().indexOf(1000.0);
        const auto band = [&analysis, reference](int distance) { return analysis.bands().at(reference + distance); };
        QTRY_VERIFY(std::abs(band(0) + 18.06) < 0.2);
        QVERIFY(band(-1) < band(0) - 10 && band(1) < band(0) - 10);
        const QList<double> bands = analysis.bands();
        QCOMPARE(std::ranges::max_element(bands) - bands.begin(), reference);
        // A sine's RMS is 3 dB below its peak, and equal channels have no side.
        QVERIFY(std::abs(analysis.leftDb() + 21.07) < 0.2);
        QVERIFY(std::abs(analysis.rightDb() + 21.07) < 0.2);
        QVERIFY(std::abs(analysis.midDb() + 21.07) < 0.2);
        QCOMPARE(analysis.sideDb(), AudioAnalysis::kFloorDb);
        QVERIFY(std::abs(analysis.correlation() - 1.0) < 0.01);
        // BS.1770 counts both channels, so a stereo sine reads 3 dB above its RMS; K-weighting is flat at 1 kHz.
        QVERIFY(std::abs(analysis.momentaryLufs() + 18.06) < 0.5);
    }

    void aSongOfAnyFormatIsMeasured()
    {
        const AVChannelLayout mono = AV_CHANNEL_LAYOUT_MONO;
        const AVChannelLayout surround = AV_CHANNEL_LAYOUT_5POINT1;
        for (const auto &[rate, layout] : {std::pair{44100, &mono}, {96000, &surround}}) {
            AudioAnalysis analysis;
            QObject viewer;
            analysis.watch(&viewer);
            const auto listener = analysis.tap()(rate, *layout);
            QVERIFY(listener);
            feed(listener, 1000, 1, 0, -20, rate, layout->nb_channels);
            QTRY_VERIFY(analysis.leftDb() > -30);
        }
    }

    void framesWaitForThePlayhead()
    {
        AudioAnalysis analysis;
        QObject viewer;
        analysis.watch(&viewer);
        double playhead = 9.9;
        analysis.setPlayhead([&playhead] { return playhead; });
        const auto listener = analysis.tap()(48000, kStereo);
        // The loudness is measured in blocks of 100 ms.
        feed(listener, 1000, 0.2, 10.0, -20);
        feed(listener, 1000, 0.2, 10.2, -30);
        QTest::qWait(80);
        QCOMPARE(analysis.leftDb(), AudioAnalysis::kFloorDb);
        playhead = 10.1;
        QTRY_VERIFY(std::abs(analysis.leftDb() + 20) < 0.1);
        playhead = 10.3;
        QTRY_VERIFY(std::abs(analysis.leftDb() + 30) < 0.1);

        // After a jump back the frames of the old position are not shown.
        feed(listener, 1000, 0.2, 10.4, -40);
        playhead = 1.1;
        feed(analysis.tap()(48000, kStereo), 1000, 0.2, 1.0, -10);
        QTRY_VERIFY(std::abs(analysis.leftDb() + 10) < 0.1);
        analysis.reset();
        QCOMPARE(analysis.leftDb(), AudioAnalysis::kFloorDb);
    }

    void whatArrivesAfterTheLastViewerIsNotShown()
    {
        SampleListener listener;
        {
            AudioAnalysis analysis;
            QObject viewer;
            analysis.watch(&viewer);
            listener = analysis.tap()(48000, kStereo);
            analysis.unwatch(&viewer);
            feed(listener, 1000, 0.2, 0, -20);
            QTest::qWait(60);
            QCOMPARE(analysis.leftDb(), AudioAnalysis::kFloorDb);
        }
        // mpv may have a block more for an analysis that is gone.
        feed(listener, 1000, 0.2, 0.2, -20);
        QCoreApplication::processEvents();
    }
#endif

    void onlyAViewerKeepsItRunning()
    {
        AudioAnalysis analysis;
        QSignalSpy changed(&analysis, &AudioAnalysis::watchedChanged);
        QVERIFY(!analysis.isWatched());
        QObject first;
        analysis.watch(&first);
        {
            QObject second;
            analysis.watch(&second);
            analysis.watch(&second);
            QCOMPARE(changed.count(), 1);
        }
        QVERIFY(analysis.isWatched());
        analysis.unwatch(&first);
        QVERIFY(!analysis.isWatched());
        QCOMPARE(changed.count(), 2);
    }
};

QTEST_GUILESS_MAIN(AudioAnalysisTest)
#include "tst_audio_analysis.moc"
