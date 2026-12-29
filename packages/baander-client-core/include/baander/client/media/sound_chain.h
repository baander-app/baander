#pragma once

#include "baander/client/media/sound_stage.h"

#include <cstddef>
#include <cstdint>
#include <memory>
#include <span>
#include <vector>

namespace baander::client {

/**
 * Silence for a sample that is no number or a thousand times over full scale, which only a damaged file has. A filter
 * that remembers its past would not get rid of one.
 */
float withoutDamage(float sample);

/**
 * Processes the interleaved samples of one song after another with the stages of the core, on one thread at a time.
 *
 * The chain runs `delay()` frames behind its input, which is how far a limiter looks ahead. It holds the first ones
 * back and end() writes them, so each song has as many frames as before. The filters go on in the song that follows. A
 * jump needs a new chain.
 */
class SoundChain
{
public:
    /**
     * `opposite` has the number of the channel on the other side of each one. One in the middle has its own number.
     * The sound has one limiter at most, as its last stage.
     */
    SoundChain(std::span<const SoundStage> sound, int sampleRate, std::vector<std::uint8_t> opposite);
    ~SoundChain();
    SoundChain(SoundChain &&) noexcept;
    SoundChain &operator=(SoundChain &&) noexcept;

    /** Fades to this sound within a tenth of a second. */
    void set(std::span<const SoundStage> sound);

    int sampleRate() const;
    std::size_t channels() const;
    /** In frames. */
    std::size_t delay() const;

    /**
     * Reads whole frames and answers how many it wrote, which are no more. The output may be where the input is.
     * Integers are cut off at full scale, and floats are not.
     */
    std::size_t process(std::span<const std::int16_t> input, std::int16_t *output);
    std::size_t process(std::span<const float> input, float *output);

    /** Writes the frames that the song still lacks, at most `delay()`, and answers how many. */
    std::size_t end(std::int16_t *output);
    std::size_t end(float *output);

private:
    struct State;
    template<class Sample>
    std::size_t run(std::span<const Sample> input, Sample *output);
    template<class Sample>
    std::size_t finish(Sample *output);

    std::unique_ptr<State> state_;
};

} // namespace baander::client
