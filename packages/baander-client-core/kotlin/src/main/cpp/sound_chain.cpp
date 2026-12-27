#include "sound_chain.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::sound {

namespace {

constexpr double kFullScale = 32768;
/** Frames in one turn of the stages. */
constexpr std::size_t kTurn = 256;

/** The filters of a changed sound begin without a past. They have settled before much of them is heard. */
constexpr double kFadeSeconds = 0.1;

// The Qt client has the `alimiter` of FFmpeg, which recovers from any reduction within 50 ms. This one recovers by the
// same number of decibels in each millisecond, and 20 dB in 200 ms comes closest to it.
constexpr int kLimiterAttackMs = 5;
constexpr int kLimiterReleaseMs = 200;

/** The channel on the other side of each one, in Android's order. The middle ones are their own. */
constexpr std::uint8_t kOpposite[kMostChannels][kMostChannels] = {
    {0},
    {1, 0},
    {1, 0, 2},
    {1, 0, 3, 2},
    {1, 0, 2, 4, 3},
    {1, 0, 2, 3, 5, 4},
    {1, 0, 2, 3, 5, 4, 6},
    {1, 0, 2, 3, 5, 4, 7, 6},
};

} // namespace

Stages::Stages(std::span<const baander_sound_stage> sound, int sampleRate, int channels) : channels_(static_cast<std::size_t>(channels))
{
    stages_.reserve(sound.size());
    for (const baander_sound_stage &stage : sound) stages_.push_back(stageOf(stage, sampleRate, channels));
}

Stages::Stage Stages::stageOf(const baander_sound_stage &stage, int sampleRate, int channels)
{
    const auto &values = stage.values;
    switch (stage.kind) {
    case BAANDER_SOUND_BIQUAD:
        return Biquad{.b0 = values[0], .b1 = values[1], .b2 = values[2], .a1 = values[3], .a2 = values[4]};
    case BAANDER_SOUND_COMPRESSOR: {
        // The Qt client hands the knee to FFmpeg's `acompressor`, where it is a factor of at most 8 around the threshold.
        const double width = std::log(std::clamp(values[2], 1.0, 8.0));
        const auto share = [sampleRate](double milliseconds) { return std::min(1.0, 4000 / (milliseconds * sampleRate)); };
        return Compressor{.kneeStart = values[0] * std::log(10.0) / 20 - width / 2,
                          .kneeWidth = width,
                          .slope = 1 / values[1] - 1,
                          .attack = share(values[3]),
                          .release = share(values[4])};
    }
    case BAANDER_SOUND_CHANNEL_MATRIX: return ChannelMatrix{.direct = values[0], .cross = values[1]};
    case BAANDER_SOUND_LIMITER: {
        // A step of the 16-bit output, so that rounding lifts no sample above the limit.
        Limiter limiter{.limit = std::floor(values[0] * kFullScale) / kFullScale, .gain = std::vector<AacLimiter>(1)};
        aac_limiter_init(limiter.gain.data(), channels, sampleRate, kLimiterAttackMs, kLimiterReleaseMs);
        return limiter;
    }
    default: return Gain{.factor = values[0]};
    }
}

void Stages::run(std::span<double> samples)
{
    for (Stage &stage : stages_) {
        std::visit([this, samples](auto &kind) { kind.run(samples, channels_); }, stage);
    }
}

void Stages::follow(const Stages &earlier)
{
    const auto isCompressor = [](const Stage &stage) { return std::holds_alternative<Compressor>(stage); };
    const auto before = std::ranges::find_if(earlier.stages_, isCompressor);
    const auto now = std::ranges::find_if(stages_, isCompressor);
    if (before == earlier.stages_.end() || now == stages_.end()) return;
    std::get<Compressor>(*now).power = std::get<Compressor>(*before).power;
}

void Stages::Gain::run(std::span<double> samples, std::size_t)
{
    for (double &sample : samples) sample *= factor;
}

void Stages::Biquad::run(std::span<double> samples, std::size_t channels)
{
    // Each sample waits for the one before it, and a second channel fits into the time of the first.
    std::size_t channel = 0;
    for (; channel + 1 < channels; channel += 2) run<2>(samples, channel, channels);
    if (channel < channels) run<1>(samples, channel, channels);
}

template<std::size_t Count>
void Stages::Biquad::run(std::span<double> samples, std::size_t channel, std::size_t channels)
{
    const auto [c0, c1, c2, d1, d2] = std::array{b0, b1, b2, a1, a2};
    std::array<std::array<double, 2>, Count> now;
    std::ranges::copy_n(state.begin() + static_cast<std::ptrdiff_t>(channel), Count, now.begin());
    for (std::size_t frame = channel; frame < samples.size(); frame += channels) {
        for (std::size_t i = 0; i < Count; ++i) {
            auto &[first, second] = now[i];
            const double in = samples[frame + i];
            const double out = c0 * in + first;
            first = (c1 * in + second) - d1 * out;
            second = c2 * in - d2 * out;
            samples[frame + i] = out;
        }
    }
    std::ranges::copy(now, state.begin() + static_cast<std::ptrdiff_t>(channel));
}

void Stages::Compressor::run(std::span<double> samples, std::size_t channels)
{
    const double quiet = std::exp(2 * kneeStart);
    for (std::size_t i = 0; i < samples.size(); i += channels) {
        const std::span<double> frame = samples.subspan(i, channels);
        double level = 0;
        for (const double sample : frame) level += std::abs(sample);
        level /= static_cast<double>(channels);
        const double square = level * level;
        power += (square - power) * (square > power ? attack : release);
        if (power <= quiet) continue;
        const double above = std::log(power) / 2 - kneeStart;
        const double gain = std::exp(slope * (above < kneeWidth ? above * above / (2 * kneeWidth) : above - kneeWidth / 2));
        for (double &sample : frame) sample *= gain;
    }
}

void Stages::ChannelMatrix::run(std::span<double> samples, std::size_t channels)
{
    const auto &opposite = kOpposite[channels - 1];
    std::array<double, kMostChannels> before;
    for (std::size_t i = 0; i < samples.size(); i += channels) {
        const std::span<double> frame = samples.subspan(i, channels);
        std::ranges::copy(frame, before.begin());
        for (std::size_t channel = 0; channel < channels; ++channel) {
            frame[channel] = direct * before[channel] + cross * before[opposite[channel]];
        }
    }
}

void Stages::Limiter::run(std::span<double> samples, std::size_t channels)
{
    std::array<float, kTurn * kMostChannels> scaled;
    std::ranges::transform(samples, scaled.begin(), [this](double sample) { return static_cast<float>(sample / limit); });
    aac_limiter_process(gain.data(), scaled.data(), static_cast<int>(samples.size() / channels));
    std::ranges::transform(std::span(scaled).first(samples.size()), samples.begin(), [this](float sample) { return sample * limit; });
}

SoundChain::SoundChain(std::span<const baander_sound_stage> sound, int sampleRate, int channels)
    : sampleRate_(sampleRate)
    , channels_(static_cast<std::size_t>(channels))
    , sound_(sound.begin(), sound.end())
    , running_(sound, sampleRate, channels)
{
}

void SoundChain::set(std::span<const baander_sound_stage> sound)
{
    sound_.assign(sound.begin(), sound.end());
    if (change_) changedAgain_ = true;
    else begin();
}

void SoundChain::begin()
{
    change_.emplace(Stages(sound_, sampleRate_, static_cast<int>(channels_)));
    change_->stages.follow(running_);
}

void SoundChain::fade(std::span<double> samples)
{
    std::array<double, kTurn * kMostChannels> copy;
    const std::span<double> changed = std::span(copy).first(samples.size());
    std::ranges::copy(samples, changed.begin());
    running_.run(samples);
    change_->stages.run(changed);
    double share = 0;
    for (std::size_t i = 0; i < samples.size(); i += channels_) {
        const double time = std::min(1.0, static_cast<double>(change_->frames++) / (kFadeSeconds * sampleRate_));
        share = time * time * (3 - 2 * time);
        for (std::size_t channel = i; channel < i + channels_; ++channel) samples[channel] += share * (changed[channel] - samples[channel]);
    }
    if (share < 1) return;
    running_ = std::move(change_->stages);
    change_.reset();
    if (std::exchange(changedAgain_, false)) begin();
}

void SoundChain::process(std::span<const std::int16_t> input, std::int16_t *output)
{
    if (!change_ && running_.isEmpty()) {
        std::ranges::copy(input, output);
        return;
    }
    std::array<double, kTurn * kMostChannels> work;
    while (!input.empty()) {
        const std::span<const std::int16_t> turn = input.first(std::min(input.size(), kTurn * channels_));
        const std::span<double> samples = std::span(work).first(turn.size());
        input = input.subspan(turn.size());
        std::ranges::transform(turn, samples.begin(), [](std::int16_t sample) { return sample / kFullScale; });
        if (change_) fade(samples);
        else running_.run(samples);
        output = std::ranges::transform(samples, output, [](double sample) {
            return static_cast<std::int16_t>(std::lrint(std::clamp(sample * kFullScale, -kFullScale, kFullScale - 1)));
        }).out;
    }
}

} // namespace baander::sound
