#include "baander/client/media/equalizer_chain.h"

#include "baander/client/media/compressor_curve.h"

#include <algorithm>
#include <cmath>
#include <iterator>
#include <numbers>

namespace baander::client {

namespace {

constexpr std::array<double, 10> kBandFrequencies{31.5, 63, 125, 250, 500, 1000, 2000, 4000, 8000, 16000};
constexpr double kLargestBoostDb = 6.020599913279624; // 20 * log10(2)
constexpr double kSilenceLufs = -60;
constexpr double kLimit = 0.891251; // -1 dBFS

double factorOf(double decibels)
{
    return std::pow(10.0, decibels / 20.0);
}

double usableRate(double sampleRate)
{
    return std::isfinite(sampleRate) && sampleRate > 0 ? sampleRate : 48000.0;
}

/** The enabled filters, or the bands of the graphic equalizer as filters. */
std::vector<EqualizerFilter> filtersInUse(const AudioPreferences &preferences)
{
    std::vector<EqualizerFilter> filters;
    if (!preferences.equalizerEnabled) return filters;
    if (preferences.equalizerMode == EqualizerMode::Parametric) {
        std::ranges::copy_if(preferences.filters, std::back_inserter(filters), &EqualizerFilter::enabled);
        return filters;
    }
    for (std::size_t band = 0; band < kBandFrequencies.size(); ++band) {
        const FilterShape shape = band == 0                              ? FilterShape::LowShelf
                                  : band == kBandFrequencies.size() - 1 ? FilterShape::HighShelf
                                                                        : FilterShape::Peaking;
        const auto [gain, q] = preferences.bands[band];
        filters.push_back({.enabled = true, .shape = shape, .frequency = kBandFrequencies[band], .gain = gain, .q = q});
    }
    return filters;
}

double responseDb(const Biquad &filter, double frequency, double sampleRate)
{
    const double omega = 2.0 * std::numbers::pi * frequency / usableRate(sampleRate);
    const auto power = [omega](double c0, double c1, double c2) {
        const double real = c0 + c1 * std::cos(omega) + c2 * std::cos(2.0 * omega);
        const double imaginary = c1 * std::sin(omega) + c2 * std::sin(2.0 * omega);
        return real * real + imaginary * imaginary;
    };
    return 10.0 * std::log10(power(filter.b0, filter.b1, filter.b2) / power(1.0, filter.a1, filter.a2));
}

ChannelMatrix stereoMatrix(const AudioPreferences &preferences)
{
    const double mid = preferences.stereoMode == StereoMode::Side ? 0.0 : 1.0;
    const double side = preferences.stereoMode == StereoMode::Mid    ? 0.0
                        : preferences.stereoMode == StereoMode::Side ? 1.0
                                                                     : preferences.stereoWidth;
    return {.direct = (mid + side) / 2.0, .cross = (mid - side) / 2.0};
}

double crossfeedAmount(CrossfeedLevel level)
{
    switch (level) {
    case CrossfeedLevel::Light: return 0.2;
    case CrossfeedLevel::Heavy: return 0.7;
    case CrossfeedLevel::Normal: break;
    }
    return 0.4;
}

/** The ear hears less at a low volume, so the contour lifts the sound below half of it. */
double contourFactor(double volumePercent)
{
    return 1.0 + std::max(0.0, (50.0 - std::clamp(volumePercent, 0.0, 100.0)) / 100.0);
}

} // namespace

Biquad biquad(const EqualizerFilter &filter, double sampleRate)
{
    sampleRate = usableRate(sampleRate);
    const double frequency = std::min(filter.frequency, sampleRate / 2.0 * 0.999);
    const double omega = 2.0 * std::numbers::pi * frequency / sampleRate;
    const double cosine = std::cos(omega);
    const double a = std::pow(10.0, filter.gain / 40.0);
    const double alpha = std::sin(omega) / (2.0 * std::max(filter.q, 1e-6));
    const double beta = 2.0 * std::sqrt(a) * alpha;
    const auto normalized = [](double b0, double b1, double b2, double a0, double a1, double a2) {
        return Biquad{.b0 = b0 / a0, .b1 = b1 / a0, .b2 = b2 / a0, .a1 = a1 / a0, .a2 = a2 / a0};
    };
    switch (filter.shape) {
    case FilterShape::LowShelf:
        return normalized(a * (a + 1.0 - (a - 1.0) * cosine + beta),
                          2.0 * a * (a - 1.0 - (a + 1.0) * cosine),
                          a * (a + 1.0 - (a - 1.0) * cosine - beta),
                          a + 1.0 + (a - 1.0) * cosine + beta,
                          -2.0 * (a - 1.0 + (a + 1.0) * cosine),
                          a + 1.0 + (a - 1.0) * cosine - beta);
    case FilterShape::HighShelf:
        return normalized(a * (a + 1.0 + (a - 1.0) * cosine + beta),
                          -2.0 * a * (a - 1.0 + (a + 1.0) * cosine),
                          a * (a + 1.0 + (a - 1.0) * cosine - beta),
                          a + 1.0 - (a - 1.0) * cosine + beta,
                          2.0 * (a - 1.0 - (a + 1.0) * cosine),
                          a + 1.0 - (a - 1.0) * cosine - beta);
    case FilterShape::Peaking: break;
    }
    return normalized(1.0 + alpha * a, -2.0 * cosine, 1.0 - alpha * a, 1.0 + alpha / a, -2.0 * cosine, 1.0 - alpha / a);
}

double equalizerResponseDb(const AudioPreferences &preferences, double frequency, double sampleRate)
{
    double gain = preferences.equalizerEnabled ? preferences.preampDb : 0.0;
    for (const EqualizerFilter &filter : filtersInUse(preferences)) gain += responseDb(biquad(filter, sampleRate), frequency, sampleRate);
    return gain;
}

double normalizationGainDb(const AudioPreferences &preferences, const std::optional<Loudness> &loudness)
{
    if (!preferences.normalizationEnabled || !loudness || loudness->integratedLufs <= kSilenceLufs) return 0;
    return std::clamp(preferences.targetLufs - loudness->integratedLufs, -20.0, kLargestBoostDb);
}

std::vector<SoundStage> soundStages(const AudioPreferences &preferences, const std::optional<Loudness> &loudness,
                                    double sampleRate, double volumePercent)
{
    std::vector<SoundStage> stages;
    if (preferences.equalizerEnabled) stages.push_back(Gain{factorOf(preferences.preampDb)});
    for (const SoundStep step : preferences.order) {
        switch (step) {
        case SoundStep::Equalizer:
            for (const EqualizerFilter &filter : filtersInUse(preferences)) stages.push_back(biquad(filter, sampleRate));
            break;
        case SoundStep::Compressor: {
            if (!preferences.compressionEnabled) break;
            const Compressor compressor{.threshold = preferences.compressorThreshold,
                                        .ratio = preferences.compressorRatio,
                                        .knee = preferences.compressorKnee,
                                        .attack = preferences.compressorAttack,
                                        .release = preferences.compressorRelease};
            stages.push_back(compressor);
            stages.push_back(Gain{factorOf(CompressorCurve(compressor).makeUpDb())});
            break;
        }
        case SoundStep::Stereo:
            if (preferences.stereoEnabled) stages.push_back(stereoMatrix(preferences));
            break;
        case SoundStep::Crossfeed:
            if (preferences.crossfeedEnabled) stages.push_back(ChannelMatrix{.direct = 1, .cross = crossfeedAmount(preferences.crossfeedLevel)});
            break;
        case SoundStep::LoudnessContour:
            if (preferences.loudnessContourEnabled) stages.push_back(Gain{contourFactor(volumePercent)});
            break;
        case SoundStep::MasterGain:
            if (std::abs(preferences.masterGain) > 1e-9) stages.push_back(Gain{factorOf(preferences.masterGain)});
            break;
        }
    }
    if (preferences.normalizationEnabled) {
        stages.push_back(Gain{factorOf(normalizationGainDb(preferences, loudness))});
        stages.push_back(Limiter{kLimit});
    }
    if (stages.empty()) stages.push_back(Gain{});
    return stages;
}

} // namespace baander::client
