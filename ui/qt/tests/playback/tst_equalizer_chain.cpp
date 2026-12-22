#include "playback/equalizer_chain.h"

#include <QTest>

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
    return EqualizerChain::build(preferences, std::nullopt, 48000).stages;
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
        const FilterGraph graph = EqualizerChain::build(everyStage(), measurement, 48000, 20);
        QCOMPARE(graph.normalizationGainDb, -6.0);
        const QStringList expected{
            u"volume=volume=1.25892541179"_s,
            u"biquad=a0=1:b0=1.04395308699:b1=-1.89532072394:b2=0.86772228476:a1=-1.89532072394:a2=0.91167537175:precision=f64"_s,
            // The knee of 30 dB is wider than the filter's widest.
            u"acompressor=threshold=0.063095734448:ratio=3:knee=8:attack=3:release=250:detection=rms:link=average"_s,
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

    void settingsOfTheSameStagesBecomeCommands()
    {
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.compressionEnabled = true;
        const QStringList before = stagesOf(preferences);
        QCOMPARE(EqualizerChain::commandsBetween(before, before), QList<FilterCommand>());

        preferences.preampDb = -6;
        preferences.compressorRatio = 8;
        // The preamp is stage 0, the ten bands follow, and the compressor is stage 11.
        const QList<FilterCommand> expected{{u"volume"_s, u"0.501187233627"_s, u"Parsed_volume_0"_s},
                                            {u"ratio"_s, u"8"_s, u"Parsed_acompressor_11"_s}};
        QCOMPARE(EqualizerChain::commandsBetween(before, stagesOf(preferences)), expected);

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
