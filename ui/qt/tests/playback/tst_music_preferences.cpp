#include "baander/client/media/equalizer_chain.h"
#include "playback/music_preferences.h"
#include "playback/sound_filter.h"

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

} // namespace

class MusicPreferencesTest : public QObject
{
    Q_OBJECT

private slots:
    void eachStageHasALineOfText()
    {
        const auto stages = baander::client::soundStages(everyStage().toCore(), std::nullopt, 48000, 100);
        const QStringList expected{
            u"Gain: +2.0 dB"_s,
            u"Filter: 1.043953 -1.895321 0.867722 / -1.895321 0.911675"_s,
            u"Compressor: -24.0 dB, 3.0:1, knee 30 dB, 3 ms, 250 ms"_s,
            u"Gain: +2.0 dB"_s,
            u"Channels: 1.250 of each, -0.250 of the opposite one"_s,
            u"Channels: 1.000 of each, 0.700 of the opposite one"_s,
            u"Gain: +0.0 dB"_s,
            u"Gain: +3.0 dB"_s,
            u"Gain: +0.0 dB"_s,
            u"Limiter: -1.0 dB"_s,
        };
        QCOMPARE(describeSound(stages), expected);
        QCOMPARE(describeSound({}), QStringList());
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

QTEST_GUILESS_MAIN(MusicPreferencesTest)
#include "tst_music_preferences.moc"
