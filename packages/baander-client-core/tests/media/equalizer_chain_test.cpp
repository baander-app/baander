#include "baander/client/media/compressor_curve.h"
#include "baander/client/media/equalizer_chain.h"

#include <doctest/doctest.h>

#include <cmath>
#include <limits>
#include <utility>

using namespace baander::client;

namespace {

AudioPreferences rock()
{
    constexpr std::array<double, 10> kGains{4, 3, 1, -1, -2, 0, 1, 3, 4, 4};
    AudioPreferences preferences;
    for (std::size_t band = 0; band < kGains.size(); ++band) preferences.bands[band].gain = kGains[band];
    return preferences;
}

AudioPreferences parametric()
{
    AudioPreferences preferences;
    preferences.equalizerMode = EqualizerMode::Parametric;
    preferences.preampDb = -3;
    preferences.filters = {{.shape = FilterShape::LowShelf, .frequency = 1234, .gain = 6, .q = 0.3},
                           {.shape = FilterShape::Peaking, .frequency = 1234, .gain = 6, .q = 1.4},
                           {.enabled = false, .frequency = 500, .gain = 12, .q = 1},
                           {.shape = FilterShape::HighShelf, .frequency = 6700, .gain = -4, .q = 0.8}};
    return preferences;
}

AudioPreferences normalized()
{
    AudioPreferences preferences;
    preferences.equalizerEnabled = false;
    preferences.normalizationEnabled = true;
    preferences.targetLufs = -14;
    return preferences;
}

Loudness loudnessOf(double lufs)
{
    return {.integratedLufs = lufs, .samplePeakDbfs = -1, .truePeakDbtp = -0.8, .sampleRate = 48000, .channels = 2, .sampleFormat = {}};
}

std::vector<SoundStage> stagesOf(const AudioPreferences &preferences, double volume = 100)
{
    return soundStages(preferences, std::nullopt, 48000, volume);
}

} // namespace

TEST_CASE("the response is that of the web player")
{
    // From createResponseEvaluator() in ui/web/src/features/equalizer/services/filter-response.ts.
    constexpr std::array<std::pair<double, double>, 8> kGraphic{
        {{20, 4.055892}, {31.5, 3.508728}, {63, 3.551033}, {250, -1.020300}, {1000, -0.069898}, {4000, 5.071975}, {12000, 3.313706}, {19000, 3.919421}}};
    for (const auto &[frequency, expected] : kGraphic) {
        CAPTURE(frequency);
        CHECK(equalizerResponseDb(rock(), frequency, 48000) == doctest::Approx(expected).epsilon(1e-5));
    }
    constexpr std::array<std::pair<double, double>, 7> kParametric{
        {{20, 2.993604}, {100, 2.850377}, {600, 1.961086}, {1234, 6.022414}, {3000, -0.445315}, {10000, -6.480270}, {18000, -6.997463}}};
    for (const auto &[frequency, expected] : kParametric) {
        CAPTURE(frequency);
        CHECK(equalizerResponseDb(parametric(), frequency, 44100) == doctest::Approx(expected).epsilon(1e-5));
    }
}

TEST_CASE("an equalizer that is off does nothing")
{
    AudioPreferences preferences = parametric();
    preferences.equalizerEnabled = false;
    CHECK(equalizerResponseDb(preferences, 1000, 48000) == 0);
    CHECK(stagesOf(preferences) == std::vector<SoundStage>{Gain{1}});
}

TEST_CASE("a filter above the highest frequency of the source stays below it")
{
    const EqualizerFilter filter{.frequency = 20'000, .gain = 6, .q = 1};
    CHECK(biquad(filter, 8000) == biquad({.frequency = 4000 * 0.999, .gain = 6, .q = 1}, 8000));
}

TEST_CASE("an unknown sample rate counts as 48 kHz")
{
    const EqualizerFilter filter{.gain = 6};
    for (const double rate : {0.0, -1.0, std::numeric_limits<double>::quiet_NaN(), std::numeric_limits<double>::infinity()}) {
        CHECK(biquad(filter, rate) == biquad(filter, 48000));
    }
}

TEST_CASE("the normalisation is the target minus the loudness")
{
    CHECK(normalizationGainDb(normalized(), loudnessOf(-8)) == -6);
    CHECK(normalizationGainDb(normalized(), loudnessOf(-17)) == 3);
    // The boost ends at twice the amplitude.
    CHECK(normalizationGainDb(normalized(), loudnessOf(-40)) == doctest::Approx(6.0206).epsilon(1e-5));
    AudioPreferences quiet = normalized();
    quiet.targetLufs = -40;
    CHECK(normalizationGainDb(quiet, loudnessOf(-8)) == -20);

    CHECK(normalizationGainDb(normalized(), std::nullopt) == 0);
    CHECK(normalizationGainDb(normalized(), loudnessOf(-60)) == 0);
    CHECK(normalizationGainDb(AudioPreferences(), loudnessOf(-8)) == 0);
}

TEST_CASE("the normalisation ends in a limiter below full scale, also without a loudness")
{
    const double halved = std::get<Gain>(soundStages(normalized(), loudnessOf(-8), 48000, 100)[0]).factor;
    CHECK(halved == doctest::Approx(0.501187));
    CHECK(soundStages(normalized(), std::nullopt, 48000, 100) == std::vector<SoundStage>{Gain{1}, Limiter{0.891251}});
}

TEST_CASE("the stages follow the member's order between the preamp and the normalisation")
{
    AudioPreferences preferences;
    preferences.equalizerMode = EqualizerMode::Parametric;
    preferences.preampDb = 20;
    preferences.filters = {{.gain = 3}, {.enabled = false}, {.gain = -3}};
    preferences.compressionEnabled = true;
    preferences.compressorThreshold = -18;
    preferences.compressorKnee = 30;
    preferences.stereoEnabled = true;
    preferences.stereoWidth = 0.5;
    preferences.crossfeedEnabled = true;
    preferences.crossfeedLevel = CrossfeedLevel::Heavy;
    preferences.loudnessContourEnabled = true;
    preferences.masterGain = -20;
    preferences.normalizationEnabled = true;
    preferences.order = {SoundStep::Stereo, SoundStep::MasterGain, SoundStep::Equalizer,
                         SoundStep::Crossfeed, SoundStep::Compressor, SoundStep::LoudnessContour};
    CHECK(stagesOf(preferences, 25) == std::vector<SoundStage>{
              Gain{10},
              ChannelMatrix{.direct = 0.75, .cross = 0.25},
              Gain{0.1},
              biquad(preferences.filters[0], 48000),
              biquad(preferences.filters[2], 48000),
              ChannelMatrix{.direct = 1, .cross = 0.7},
              Compressor{.threshold = -18, .ratio = 3, .knee = 30, .attack = 3, .release = 250},
              Gain{std::pow(10.0, CompressorCurve({.threshold = -18, .ratio = 3, .knee = 30}).makeUpDb() / 20)},
              Gain{1.25},
              Gain{1},
              Limiter{0.891251},
          });
}

TEST_CASE("the parts of the stereo image")
{
    AudioPreferences preferences;
    preferences.equalizerEnabled = false;
    preferences.stereoEnabled = true;
    preferences.stereoWidth = 2;
    const auto matrix = [&preferences](StereoMode mode) {
        preferences.stereoMode = mode;
        return std::get<ChannelMatrix>(stagesOf(preferences)[0]);
    };
    CHECK(matrix(StereoMode::Normal) == ChannelMatrix{.direct = 1.5, .cross = -0.5});
    CHECK(matrix(StereoMode::Mid) == ChannelMatrix{.direct = 0.5, .cross = 0.5});
    CHECK(matrix(StereoMode::Side) == ChannelMatrix{.direct = 0.5, .cross = -0.5});
}

TEST_CASE("the loudness contour lifts the sound below half the volume")
{
    AudioPreferences preferences;
    preferences.equalizerEnabled = false;
    preferences.loudnessContourEnabled = true;
    const auto factor = [&preferences](double volume) { return std::get<Gain>(stagesOf(preferences, volume)[0]).factor; };
    CHECK(factor(100) == 1);
    CHECK(factor(50) == 1);
    CHECK(factor(20) == doctest::Approx(1.3));
    CHECK(factor(0) == 1.5);
}
