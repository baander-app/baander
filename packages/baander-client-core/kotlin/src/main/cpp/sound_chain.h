#pragma once

#include "baander_client.h"

#include "limiter.h"

#include <array>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <span>
#include <variant>
#include <vector>

namespace baander::sound {

inline constexpr int kMostChannels = AAC_LIMITER_MAX_CHANNELS;

/** The sound stages of the core in their order, on interleaved samples at full scale 1. */
class Stages
{
public:
    Stages(std::span<const baander_sound_stage> sound, int sampleRate, int channels);

    /** In place. */
    void run(std::span<double> samples);
    bool isEmpty() const { return stages_.empty(); }

    /** Takes over how loud the sound has been lately, so that a compressor does not begin with its attack again. */
    void follow(const Stages &earlier);

private:
    struct Gain
    {
        double factor;
        void run(std::span<double> samples, std::size_t channels);
    };

    struct Biquad
    {
        double b0, b1, b2, a1, a2;
        std::array<std::array<double, 2>, kMostChannels> state{};
        void run(std::span<double> samples, std::size_t channels);
        template<std::size_t Count>
        void run(std::span<double> samples, std::size_t channel, std::size_t channels);
    };

    /** In natural logarithms of the amplitude. */
    struct Compressor
    {
        double kneeStart, kneeWidth;
        /** What the output loses for each step that the input is above the threshold. */
        double slope;
        double attack, release;
        /** The mean square of the level, which rises with the attack and falls with the release. */
        double power = 0;
        void run(std::span<double> samples, std::size_t channels);
    };

    struct ChannelMatrix
    {
        double direct, cross;
        void run(std::span<double> samples, std::size_t channels);
    };

    struct Limiter
    {
        double limit;
        /** One. It is too large for the other stages to have its size. */
        std::vector<AacLimiter> gain;
        void run(std::span<double> samples, std::size_t channels);
    };

    using Stage = std::variant<Gain, Biquad, Compressor, ChannelMatrix, Limiter>;
    static Stage stageOf(const baander_sound_stage &stage, int sampleRate, int channels);

    std::size_t channels_;
    std::vector<Stage> stages_;
};

/**
 * Processes one stream of 16-bit samples, on one thread at a time. A change of the sound fades from the old stages
 * to the new ones. A limiter looks 5 ms ahead, so its output is that much later than its input.
 */
class SoundChain
{
public:
    SoundChain(std::span<const baander_sound_stage> sound, int sampleRate, int channels);

    void set(std::span<const baander_sound_stage> sound);

    /** Reads whole frames and writes as many. */
    void process(std::span<const std::int16_t> input, std::int16_t *output);

private:
    struct Change
    {
        Stages stages;
        std::size_t frames = 0;
    };

    void begin();
    void fade(std::span<double> samples);

    int sampleRate_;
    std::size_t channels_;
    std::vector<baander_sound_stage> sound_;
    Stages running_;
    std::optional<Change> change_;
    /** The sound was set once more during a change, and the latest one follows it. */
    bool changedAgain_ = false;
};

} // namespace baander::sound
