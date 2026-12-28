#include "sound_graph.h"

#include "baander/client/media/compressor_curve.h"
#include "playback/ffmpeg_compressor.h"

#include <QTest>

#include <cmath>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

/** Every kind of stage, with one filter instead of the ten bands. */
MusicAudioPreferences everyStage()
{
    MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
    preferences.eqMode = u"parametric"_s;
    preferences.preampDb = 2;
    preferences.filters = {{.gain = 6, .q = 1}};
    preferences.compressionEnabled = true;
    preferences.stereoEnabled = true;
    preferences.stereoWidth = 1.5;
    preferences.crossfeedEnabled = true;
    preferences.crossfeedPreset = u"heavy"_s;
    preferences.loudnessContourEnabled = true;
    preferences.masterGain = 3;
    preferences.normalizationEnabled = true;
    return preferences;
}

QStringList stagesOf(const MusicAudioPreferences &preferences)
{
    return soundGraph(preferences, std::nullopt, 48000).stages;
}

} // namespace

class EqualizerChainTest : public QObject
{
    Q_OBJECT

private slots:
    void eachStageIsAFilterOfLibavfilter()
    {
        LoudnessMeasurement measurement;
        measurement.valid = true;
        measurement.integratedLufs = -8;
        const FilterGraph graph = soundGraph(everyStage(), measurement, 48000, 20);
        const QStringList expected{
            u"volume=volume=1.25892541179"_s,
            u"biquad=a0=1:b0=1.04395308699:b1=-1.89532072394:b2=0.86772228476:a1=-1.89532072394:a2=0.91167537175:precision=f64"_s,
            // The filter's curve that comes closest to -24 dB, a ratio of 3 and a knee of 30 dB, and the make-up gain.
            u"acompressor=threshold=0.281838293126:ratio=1.40913766423:knee=7.94328234724:attack=3:release=250:detection=rms:link=average"_s,
            u"volume=volume=1.25806230469"_s,
            // The channel matrices need two channels, whatever the source has.
            u"aformat=channel_layouts=stereo"_s,
            u"pan=stereo|c0=1.25*c0-0.25*c1|c1=1.25*c1-0.25*c0"_s,
            u"pan=stereo|c0=1*c0+0.7*c1|c1=1*c1+0.7*c0"_s,
            u"volume=volume=1.3"_s,
            u"volume=volume=1.41253754462"_s,
            u"volume=volume=0.501187233627"_s,
            u"alimiter=limit=0.891251:level=0:asc=0"_s,
        };
        QCOMPARE(graph.stages, expected);
        QCOMPARE(graph.lavfi, graph.stages.join(u','));
        QCOMPARE(graph.mpvAudioFilter, u"@baander:lavfi=[%1]"_s.arg(graph.lavfi));
    }

    void theFiltersCompressorComesCloseToTheCurve_data()
    {
        QTest::addColumn<double>("threshold");
        QTest::addColumn<double>("ratio");
        QTest::addColumn<double>("knee");
        QTest::addColumn<double>("within");
        QTest::newRow("defaults") << -24.0 << 3.0 << 30.0 << 0.2;
        QTest::newRow("no knee") << -24.0 << 3.0 << 0.0 << 0.01;
        QTest::newRow("a knee the filter has") << -24.0 << 4.0 << 12.0 << 0.2;
        QTest::newRow("no compression") << -24.0 << 1.0 << 30.0 << 0.0;
        QTest::newRow("wide and strong") << -50.0 << 20.0 << 40.0 << 1.0;
    }

    void theFiltersCompressorComesCloseToTheCurve()
    {
        QFETCH(double, threshold);
        QFETCH(double, ratio);
        QFETCH(double, knee);
        QFETCH(double, within);
        const baander::client::Compressor compressor{.threshold = threshold, .ratio = ratio, .knee = knee};
        const baander::client::CompressorCurve curve(compressor);
        const FfmpegCompressor closest = FfmpegCompressor::closestTo(compressor);
        QVERIFY(closest.thresholdDb >= -60 && closest.thresholdDb <= 0);
        QVERIFY(closest.ratio >= 1 && closest.ratio <= 20.001);
        QVERIFY(closest.kneeDb >= 0 && closest.kneeDb <= 18);
        for (int level = -60; level <= 0; ++level) {
            const double difference = std::abs(closest.reductionDb(level) - curve.reductionDb(level));
            QVERIFY2(difference <= within, qPrintable(u"%1 dB at %2 dBFS"_s.arg(difference).arg(level)));
        }
    }

    void settingsOfTheSameStagesBecomeCommands()
    {
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.compressionEnabled = true;
        const QStringList before = stagesOf(preferences);
        QCOMPARE(EqualizerChain::commandsBetween(before, before), QList<FilterCommand>());

        preferences.preampDb = -6;
        preferences.compressorRatio = 8;
        const std::optional<QList<FilterCommand>> commands = EqualizerChain::commandsBetween(before, stagesOf(preferences));
        QVERIFY(commands);
        QCOMPARE(commands->first(), (FilterCommand{u"volume"_s, u"0.501187233627"_s, u"Parsed_volume_0"_s}));
        // The preamp is stage 0, the ten bands follow, the compressor is stage 11, and its make-up gain is stage 12.
        QStringList targets;
        for (const FilterCommand &command : *commands) {
            if (!targets.contains(command.target)) targets.append(command.target);
        }
        QCOMPARE(targets, (QStringList{u"Parsed_volume_0"_s, u"Parsed_acompressor_11"_s, u"Parsed_volume_12"_s}));

        // Another order, a stage more and a channel matrix need a new graph.
        MusicAudioPreferences reordered = preferences;
        reordered.chainOrder.move(1, 0);
        QVERIFY(!EqualizerChain::commandsBetween(before, stagesOf(reordered)));
        MusicAudioPreferences louder = preferences;
        louder.masterGain = 3;
        QVERIFY(!EqualizerChain::commandsBetween(before, stagesOf(louder)));
        MusicAudioPreferences wide = preferences;
        wide.stereoEnabled = true;
        const QStringList narrow = stagesOf(wide);
        wide.stereoWidth = 2;
        QVERIFY(!EqualizerChain::commandsBetween(narrow, stagesOf(wide)));
    }

    void preferencesKeepEveryFieldInQtsTypes()
    {
        MusicAudioPreferences preferences = everyStage();
        preferences.eqEnabled = false;
        preferences.bands[3] = {.gain = -2.5, .q = 1.1};
        preferences.filters.append({.enabled = false, .type = u"highshelf"_s, .frequency = 9000, .gain = -3, .q = 0.4});
        preferences.compressorThreshold = -30;
        preferences.compressorRatio = 5;
        preferences.compressorKnee = 6;
        preferences.compressorAttack = 7;
        preferences.compressorRelease = 80;
        preferences.targetLufs = -16;
        preferences.stereoMode = u"mid"_s;
        preferences.chainOrder.move(5, 0);
        preferences.preset = u"ROCK"_s;
        preferences.visualizerMode = u"waveform"_s;
        QCOMPARE(MusicAudioPreferences::fromPayload(preferences.toPayload()), preferences);
        QCOMPARE(MusicAudioPreferences::fromPayload({{u"masterGain"_s, 99}}).masterGain, 12.0);

        const PlayerPreferences player{.crossfadeEnabled = true, .crossfadeDuration = 8, .volume = 0.4, .muted = true,
                                       .replayGainEnabled = false, .repeat = u"one"_s, .shuffle = true};
        QCOMPARE(PlayerPreferences::fromPayload(player.toPayload()), player);
    }
};

QTEST_GUILESS_MAIN(EqualizerChainTest)
#include "tst_equalizer_chain.moc"
