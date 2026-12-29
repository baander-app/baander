#include "baander/client/media/sound_chain.h"

#include "baander/client/media/compressor_curve.h"

#include <limiter.h>

#include <algorithm>
#include <array>
#include <cmath>
#include <optional>
#include <ranges>
#include <type_traits>
#include <utility>

namespace baander::client {

namespace {

constexpr double kFullScale = 32768;
/** Frames in one turn of the stages. */
constexpr std::size_t kTurn = 256;

/** The filters of a changed sound begin without a past. They have settled before much of them is heard. */
constexpr double kFadeSeconds = 0.1;

// It recovers by the same number of decibels in each millisecond.
constexpr int kLimiterAttackMs = 5;
constexpr int kLimiterReleaseMs = 200;

/** Shorter at the rates of DSD, for which the limiter has no room. */
int attackAt(int sampleRate)
{
    int milliseconds = kLimiterAttackMs;
    while (aac_limiter_lookahead(sampleRate, milliseconds) > AAC_LIMITER_MAX_LOOKAHEAD) --milliseconds;
    return milliseconds;
}

std::size_t delayAt(int sampleRate)
{
    return static_cast<std::size_t>(std::max(1LL, aac_limiter_lookahead(sampleRate, attackAt(sampleRate))));
}

struct GainStage
{
    double factor;

    void run(std::span<double> samples, std::size_t) const
    {
        for (double &sample : samples) sample *= factor;
    }
};

struct BiquadStage
{
    Biquad filter;
    std::vector<std::array<double, 2>> state;

    void run(std::span<double> samples, std::size_t channels)
    {
        // Each sample waits for the one before it, and a second channel fits into the time of the first.
        std::size_t channel = 0;
        for (; channel + 1 < channels; channel += 2) run<2>(samples, channel, channels);
        if (channel < channels) run<1>(samples, channel, channels);
    }

    template<std::size_t Count>
    void run(std::span<double> samples, std::size_t channel, std::size_t channels)
    {
        const auto [b0, b1, b2, a1, a2] = filter;
        std::array<std::array<double, 2>, Count> now;
        std::ranges::copy_n(state.begin() + static_cast<std::ptrdiff_t>(channel), Count, now.begin());
        for (std::size_t frame = channel; frame < samples.size(); frame += channels) {
            for (std::size_t i = 0; i < Count; ++i) {
                auto &[first, second] = now[i];
                const double in = samples[frame + i];
                const double out = b0 * in + first;
                first = (b1 * in + second) - a1 * out;
                second = b2 * in - a2 * out;
                samples[frame + i] = out;
            }
        }
        std::ranges::copy(now, state.begin() + static_cast<std::ptrdiff_t>(channel));
    }
};

struct CompressorStage
{
    CompressorCurve curve;
    /** The square of the level from which on it compresses. */
    double quiet;
    double attack, release;
    /** The mean square of the level, which rises with the attack and falls with the release. */
    double power = 0;

    void run(std::span<double> samples, std::size_t channels)
    {
        for (std::size_t i = 0; i < samples.size(); i += channels) {
            const std::span<double> frame = samples.subspan(i, channels);
            double level = 0;
            for (const double sample : frame) level += std::abs(sample);
            level /= static_cast<double>(channels);
            const double square = level * level;
            power += (square - power) * (square > power ? attack : release);
            if (power <= quiet) continue;
            const double gain = curve.factor(std::sqrt(power));
            for (double &sample : frame) sample *= gain;
        }
    }
};

struct MatrixStage
{
    ChannelMatrix matrix;
    std::vector<std::uint8_t> opposite;
    std::vector<double> before;

    void run(std::span<double> samples, std::size_t channels)
    {
        for (std::size_t i = 0; i < samples.size(); i += channels) {
            const std::span<double> frame = samples.subspan(i, channels);
            std::ranges::copy(frame, before.begin());
            for (std::size_t channel = 0; channel < channels; ++channel) {
                frame[channel] = matrix.direct * before[channel] + matrix.cross * before[opposite[channel]];
            }
        }
    }
};

/** Gives back the samples of `delay` frames ago. */
struct DelayStage
{
    std::vector<double> ring;
    std::size_t at = 0;

    void run(std::span<double> samples, std::size_t)
    {
        for (double &sample : samples) {
            std::swap(sample, ring[at]);
            if (++at == ring.size()) at = 0;
        }
    }
};

/** Holds every frame below the limit by the gain that Audio Core's limiter has for the largest sample of each one. */
struct LimiterStage
{
    double limit;
    DelayStage delay;
    DelayStage peaks;
    /** One. It is too large for the other stages to have its size. */
    std::vector<AacLimiter> limiter;
    /** The gain of the last frame. */
    double gain = 1;
    /**
     * The end of a song was written without the song behind it, with other gains than here. From the first frame of
     * that song on, the gain goes over from the last one of the end.
     */
    double from = 1;
    std::size_t joining = 0;

    void run(std::span<double> samples, std::size_t channels)
    {
        const std::size_t frames = samples.size() / channels;
        std::array<double, kTurn> peak;
        std::array<float, kTurn> limited;
        for (std::size_t i = 0; i < frames; ++i) {
            const auto size = [](double sample) { return std::abs(sample); };
            // Silence has a gain too.
            peak[i] = static_cast<float>(std::max(1e-30, std::ranges::max(samples.subspan(i * channels, channels) | std::views::transform(size)) / limit));
            limited[i] = static_cast<float>(peak[i]);
        }
        aac_limiter_process(limiter.data(), limited.data(), static_cast<int>(frames));
        peaks.run(std::span(peak).first(frames), 1);
        delay.run(samples, channels);
        for (std::size_t i = 0; i < frames; ++i) {
            // The limiter begins with a delay line of zeros.
            gain = peak[i] > 0 ? limited[i] / peak[i] : 1;
            if (joining > 0) gain = joined(peak[i]);
            for (double &sample : samples.subspan(i * channels, channels)) sample = std::clamp(sample * gain, -limit, limit);
        }
    }

    double joined(double peak)
    {
        const std::size_t frames = peaks.ring.size();
        // The end of the song before comes out once more, and nobody hears it.
        if (joining-- > frames) return gain;
        const double share = 1 - static_cast<double>(joining) / static_cast<double>(frames);
        return std::min(from + share * (gain - from), peak > 1 ? 1 / peak : 1);
    }
};

/** The stages in their order, on samples at full scale 1. Whatever they are, their output is as late as a limiter's. */
class Stages
{
public:
    Stages(std::span<const SoundStage> sound, int sampleRate, const std::vector<std::uint8_t> &opposite) : channels_(opposite.size())
    {
        stages_.reserve(sound.size() + 1);
        for (const SoundStage &stage : sound) {
            stages_.push_back(std::visit([&](const auto &kind) { return stageOf(kind, sampleRate, opposite); }, stage));
        }
        if (!std::ranges::any_of(stages_, [](const Stage &stage) { return std::holds_alternative<LimiterStage>(stage); })) {
            stages_.push_back(delayOf(sampleRate, channels_));
        }
    }

    /** In place, a turn at most. */
    void run(std::span<double> samples)
    {
        for (Stage &stage : stages_) {
            std::visit([this, samples](auto &kind) { kind.run(samples, channels_); }, stage);
        }
    }

    /** Takes over how loud the sound has been lately, so that a compressor does not begin with its attack again. */
    void follow(const Stages &earlier)
    {
        const CompressorStage *const before = earlier.find<CompressorStage>();
        CompressorStage *const now = find<CompressorStage>();
        if (before != nullptr && now != nullptr) now->power = before->power;
    }

    /** `end` has written the end of the song, and the next frames are those of the song behind it. */
    void join(const Stages &end)
    {
        LimiterStage *const limiter = find<LimiterStage>();
        if (limiter == nullptr) return;
        const LimiterStage *const last = end.find<LimiterStage>();
        limiter->from = last != nullptr ? last->gain : 1;
        limiter->joining = 2 * limiter->peaks.ring.size();
    }

private:
    using Stage = std::variant<GainStage, BiquadStage, CompressorStage, MatrixStage, DelayStage, LimiterStage>;

    static DelayStage delayOf(int sampleRate, std::size_t channels)
    {
        return {.ring = std::vector<double>(delayAt(sampleRate) * channels)};
    }

    static Stage stageOf(const Gain &gain, int, const std::vector<std::uint8_t> &) { return GainStage{.factor = gain.factor}; }

    static Stage stageOf(const Biquad &filter, int, const std::vector<std::uint8_t> &opposite)
    {
        return BiquadStage{.filter = filter, .state = std::vector<std::array<double, 2>>(opposite.size())};
    }

    static Stage stageOf(const Compressor &compressor, int sampleRate, const std::vector<std::uint8_t> &)
    {
        const auto share = [sampleRate](double milliseconds) { return std::min(1.0, 4000 / (milliseconds * sampleRate)); };
        return CompressorStage{.curve = CompressorCurve(compressor),
                               .quiet = std::pow(10.0, compressor.threshold / 10),
                               .attack = share(compressor.attack),
                               .release = share(compressor.release)};
    }

    static Stage stageOf(const ChannelMatrix &matrix, int, const std::vector<std::uint8_t> &opposite)
    {
        return MatrixStage{.matrix = matrix, .opposite = opposite, .before = std::vector<double>(opposite.size())};
    }

    static Stage stageOf(const Limiter &limiter, int sampleRate, const std::vector<std::uint8_t> &opposite)
    {
        // A step of 16-bit samples, so that rounding lifts none above the limit.
        LimiterStage stage{.limit = std::floor(limiter.limit * kFullScale) / kFullScale,
                           .delay = delayOf(sampleRate, opposite.size()),
                           .peaks = delayOf(sampleRate, 1),
                           .limiter = std::vector<AacLimiter>(1)};
        aac_limiter_init(stage.limiter.data(), 1, sampleRate, attackAt(sampleRate), kLimiterReleaseMs);
        return stage;
    }

    template<class Kind>
    const Kind *find() const
    {
        for (const Stage &stage : stages_) {
            if (const Kind *const found = std::get_if<Kind>(&stage)) return found;
        }
        return nullptr;
    }
    template<class Kind>
    Kind *find() { return const_cast<Kind *>(std::as_const(*this).find<Kind>()); }

    std::size_t channels_;
    std::vector<Stage> stages_;
};

double load(float sample)
{
    return withoutDamage(sample);
}

double load(std::int16_t sample)
{
    return sample / kFullScale;
}

void store(double sample, float &output)
{
    output = static_cast<float>(sample);
}

void store(double sample, std::int16_t &output)
{
    output = static_cast<std::int16_t>(std::lrint(std::clamp(sample * kFullScale, -kFullScale, kFullScale - 1)));
}

} // namespace

float withoutDamage(float sample)
{
    // It is false for what is no number.
    return std::abs(sample) < 1000 ? sample : 0;
}

struct SoundChain::State
{
    struct Change
    {
        Stages stages;
        std::size_t frames = 0;
    };

    State(std::span<const SoundStage> stages, int rate, std::vector<std::uint8_t> sides)
        : sampleRate(rate)
        , opposite(std::move(sides))
        , delay(delayAt(rate))
        , sound(stages.begin(), stages.end())
        , running(stages, rate, opposite)
        , held(delay)
        , work(kTurn * opposite.size())
        , changed(kTurn * opposite.size())
    {
    }

    void begin()
    {
        change.emplace(Stages(sound, sampleRate, opposite));
        change->stages.follow(running);
    }

    void run(std::span<double> samples)
    {
        if (!change) return running.run(samples);
        const std::span<double> other = std::span(changed).first(samples.size());
        std::ranges::copy(samples, other.begin());
        running.run(samples);
        change->stages.run(other);
        const std::size_t channels = opposite.size();
        double share = 0;
        for (std::size_t i = 0; i < samples.size(); i += channels) {
            // The first samples have to come through its delay.
            const std::size_t heard = std::max(change->frames++, delay) - delay;
            const double time = std::min(1.0, static_cast<double>(heard) / (kFadeSeconds * sampleRate));
            share = time * time * (3 - 2 * time);
            for (std::size_t channel = i; channel < i + channels; ++channel) samples[channel] += share * (other[channel] - samples[channel]);
        }
        if (share < 1) return;
        running = std::move(change->stages);
        change.reset();
        if (std::exchange(changedAgain, false)) begin();
    }

    /** Runs a turn of `work` and answers how many of its samples belong to the song and where they begin. */
    std::span<const double> turn(std::size_t samples)
    {
        const std::span<double> all = std::span(work).first(samples);
        run(all);
        const std::size_t channels = opposite.size();
        const std::size_t early = std::min(held, samples / channels);
        held -= early;
        return all.subspan(early * channels);
    }

    void join(const State &end)
    {
        running.join(end.running);
        if (change) change->stages.join(end.change ? end.change->stages : end.running);
        held = delay;
    }

    int sampleRate;
    std::vector<std::uint8_t> opposite;
    std::size_t delay;
    std::vector<SoundStage> sound;
    Stages running;
    std::optional<Change> change;
    /** The sound was set once more during a change, and the latest one follows it. */
    bool changedAgain = false;
    /** The frames that come out before the first one of the song. */
    std::size_t held;
    std::vector<double> work;
    std::vector<double> changed;
};

SoundChain::SoundChain(std::span<const SoundStage> sound, int sampleRate, std::vector<std::uint8_t> opposite)
    : state_(std::make_unique<State>(sound, sampleRate, std::move(opposite)))
{
}

SoundChain::~SoundChain() = default;
SoundChain::SoundChain(SoundChain &&) noexcept = default;
SoundChain &SoundChain::operator=(SoundChain &&) noexcept = default;

void SoundChain::set(std::span<const SoundStage> sound)
{
    if (std::ranges::equal(sound, state_->sound)) return;
    state_->sound.assign(sound.begin(), sound.end());
    if (state_->change) state_->changedAgain = true;
    else state_->begin();
}

int SoundChain::sampleRate() const
{
    return state_->sampleRate;
}

std::size_t SoundChain::channels() const
{
    return state_->opposite.size();
}

std::size_t SoundChain::delay() const
{
    return state_->delay;
}

template<class Sample>
std::size_t SoundChain::run(std::span<const Sample> input, Sample *output)
{
    Sample *at = output;
    while (!input.empty()) {
        const std::span<const Sample> turn = input.first(std::min(input.size(), state_->work.size()));
        input = input.subspan(turn.size());
        std::ranges::transform(turn, state_->work.begin(), [](Sample sample) { return load(sample); });
        for (const double sample : state_->turn(turn.size())) store(sample, *at++);
    }
    return static_cast<std::size_t>(at - output) / channels();
}

template<class Sample>
std::size_t SoundChain::finish(Sample *output)
{
    // The chain itself goes on in the song that follows.
    State end(*state_);
    // Otherwise the limiter of a third sound could be the one that join() finds here.
    end.changedAgain = false;
    Sample *at = output;
    for (std::size_t left = delay() * channels(); left > 0;) {
        const std::size_t samples = std::min(left, end.work.size());
        left -= samples;
        std::ranges::fill(end.work, 0);
        for (const double sample : end.turn(samples)) store(sample, *at++);
    }
    state_->join(end);
    return static_cast<std::size_t>(at - output) / channels();
}

std::size_t SoundChain::process(std::span<const std::int16_t> input, std::int16_t *output)
{
    return run(input, output);
}

std::size_t SoundChain::process(std::span<const float> input, float *output)
{
    return run(input, output);
}

std::size_t SoundChain::end(std::int16_t *output)
{
    return finish(output);
}

std::size_t SoundChain::end(float *output)
{
    return finish(output);
}

} // namespace baander::client
