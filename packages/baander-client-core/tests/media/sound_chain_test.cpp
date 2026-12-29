#include "baander/client/media/sound_chain.h"

#include "baander/client/media/compressor_curve.h"
#include "baander/client/media/equalizer_chain.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <cmath>
#include <limits>
#include <numbers>
#include <ranges>

using namespace baander::client;

namespace {

using Samples = std::vector<std::int16_t>;
using Sound = std::vector<SoundStage>;
using Sides = std::vector<std::uint8_t>;

constexpr int kRate = 48'000;

double decibels(double factor)
{
    return 20 * std::log10(factor);
}

/** The same tone on every channel, at this part of full scale. */
Samples tone(double frequency, double level, int frames, int channels = 2, int rate = kRate)
{
    Samples samples;
    for (int frame = 0; frame < frames; ++frame) {
        const double value = level * 32768 * std::sin(2 * std::numbers::pi * frequency * frame / rate);
        const auto sample = static_cast<std::int16_t>(std::lrint(std::clamp(value, -32768.0, 32767.0)));
        samples.insert(samples.end(), static_cast<std::size_t>(channels), sample);
    }
    return samples;
}

/** Pairs of channels, and one in the middle at the end when their number is odd. */
Sides pairsOf(int channels)
{
    Sides sides;
    for (int channel = 0; channel < channels; ++channel) sides.push_back(static_cast<std::uint8_t>((channel ^ 1) < channels ? channel ^ 1 : channel));
    return sides;
}

/** Hands the samples over in the uneven parts that decoders give, and returns what the chain has written by then. */
template<class Sample>
std::vector<Sample> feed(SoundChain &chain, std::span<const Sample> samples)
{
    std::vector<Sample> written(samples.size());
    std::size_t frames = 0;
    for (std::size_t part = 1; !samples.empty(); part = part % 1500 + 331) {
        const std::size_t count = std::min(samples.size(), part * chain.channels());
        frames += chain.process(samples.first(count), written.data() + frames * chain.channels());
        samples = samples.subspan(count);
    }
    written.resize(frames * chain.channels());
    return written;
}

Samples feed(SoundChain &chain, const Samples &samples)
{
    return feed(chain, std::span(samples));
}

/** A whole song. */
template<class Sample>
std::vector<Sample> play(SoundChain &chain, std::span<const Sample> samples)
{
    std::vector<Sample> written = feed(chain, samples);
    std::vector<Sample> end(chain.delay() * chain.channels());
    end.resize(chain.end(end.data()) * chain.channels());
    written.insert(written.end(), end.begin(), end.end());
    return written;
}

Samples joined(const std::vector<Samples> &parts)
{
    Samples all;
    for (const Samples &part : parts) all.insert(all.end(), part.begin(), part.end());
    return all;
}

Samples processed(const Sound &sound, const Samples &samples, int channels = 2, int rate = kRate)
{
    SoundChain chain(sound, rate, pairsOf(channels));
    return play(chain, std::span(samples));
}

double rms(std::span<const std::int16_t> samples)
{
    double sum = 0;
    for (const std::int16_t sample : samples) sum += double{1} * sample * sample;
    return std::sqrt(sum / static_cast<double>(samples.size())) / 32768;
}

/** What the chain did to the level of these samples. */
double change(const Samples &in, const Samples &out, std::size_t from, std::size_t count)
{
    return decibels(rms(std::span(out).subspan(from, count)) / rms(std::span(in).subspan(from, count)));
}

int peak(std::span<const std::int16_t> samples)
{
    return std::ranges::max(samples | std::views::transform([](std::int16_t sample) { return std::abs(int{sample}); }));
}

Sound stagesOf(const AudioPreferences &preferences, const std::optional<Loudness> &loudness = {}, double rate = kRate)
{
    return soundStages(preferences, loudness, rate, 100);
}

AudioPreferences withFilter(FilterShape shape, double frequency, double gain, double q)
{
    AudioPreferences preferences;
    preferences.equalizerMode = EqualizerMode::Parametric;
    preferences.filters = {{.shape = shape, .frequency = frequency, .gain = gain, .q = q}};
    return preferences;
}

Sound gain(double decibels)
{
    return {Gain{std::pow(10.0, decibels / 20)}};
}

/** The gain of the normalization with its limiter. */
Sound limited(double decibels)
{
    Sound sound = gain(decibels);
    sound.push_back(Limiter{0.891251});
    return sound;
}

/**
 * The largest sample that is not a part of the tone of this frequency, whatever its level is. A tone whose level
 * moves slowly leaves little, a jump in it leaves most of itself.
 */
double besideTone(std::span<const std::int16_t> samples, double frequency)
{
    const double turn = 2 * std::cos(2 * std::numbers::pi * frequency / kRate);
    double most = 0;
    for (std::size_t i = 4; i < samples.size(); i += 2) most = std::max(most, std::abs(samples[i] - turn * samples[i - 2] + samples[i - 4]));
    return most;
}

} // namespace

TEST_CASE("a tone through a filter has the level that the equalizer's curve shows")
{
    for (const FilterShape shape : {FilterShape::LowShelf, FilterShape::Peaking, FilterShape::HighShelf}) {
        for (const int rate : {44'100, 96'000}) {
            const AudioPreferences preferences = withFilter(shape, 1000, -9, 1.2);
            for (const double frequency : {40.0, 700.0, 1000.0, 1600.0, 12'000.0}) {
                CAPTURE(static_cast<int>(shape));
                CAPTURE(rate);
                CAPTURE(frequency);
                const Samples in = tone(frequency, 0.5, rate, 2, rate);
                const Samples out = processed(stagesOf(preferences, {}, rate), in, 2, rate);
                // Without the time in which the filter begins to ring.
                const std::size_t half = in.size() / 2;
                CHECK(std::abs(change(in, out, half, half) - equalizerResponseDb(preferences, frequency, rate)) < 0.1);
            }
        }
    }
}

TEST_CASE("the ten bands together have the level that the equalizer's curve shows")
{
    AudioPreferences preferences;
    preferences.preampDb = -4;
    constexpr std::array<double, 10> kGains{4, 3, 1, -1, -2, 0, 1, 3, 4, 4};
    for (std::size_t band = 0; band < kGains.size(); ++band) preferences.bands[band].gain = kGains[band];
    for (const double frequency : {31.5, 250.0, 1000.0, 5000.0, 16'000.0}) {
        CAPTURE(frequency);
        const Samples in = tone(frequency, 0.4, kRate);
        const double level = change(in, processed(stagesOf(preferences), in), kRate, kRate);
        CHECK(std::abs(level - equalizerResponseDb(preferences, frequency, kRate)) < 0.1);
    }
}

TEST_CASE("a chain that changes nothing returns the samples")
{
    Samples samples = tone(997, 1, 9001);
    samples[100] = -32768;
    samples[101] = 32767;
    CHECK((processed({}, samples) == samples));
    CHECK((processed(gain(0), samples) == samples));
    // Nor does a limiter that has nothing to do.
    const Samples quiet = tone(997, 0.8, 9001);
    CHECK((processed(limited(0), quiet) == quiet));
}

TEST_CASE("no sample passes the limit, however loud the sound is")
{
    // A full tone and a change of its sign at each sample, both 12 dB above full scale.
    Samples samples = tone(441, 1, 20'000);
    for (std::size_t i = 0; i < samples.size() / 4; ++i) samples[i] = i % 4 < 2 ? 32767 : -32768;
    const Samples out = processed(limited(12), samples);
    CHECK(peak(out) <= 0.891251 * 32768);
    CHECK(peak(out) > 0.88 * 32768);
}

TEST_CASE("sound above full scale is cut off there and does not turn over")
{
    const Samples out = processed(gain(12), tone(441, 1, 1000));
    CHECK(peak(out) == 32768);
    CHECK(std::ranges::adjacent_find(out, [](int a, int b) { return std::abs(a - b) > 32768; }) == out.end());
}

TEST_CASE("the compressor settles on its curve")
{
    const Sound sound{Compressor{.threshold = -24, .ratio = 4, .knee = 6, .attack = 10, .release = 200}};
    const CompressorCurve curve({.threshold = -24, .ratio = 4, .knee = 6});
    for (const double level : {0.02, 0.1, 0.5}) {
        CAPTURE(level);
        const Samples in = tone(997, level, kRate);
        const Samples out = processed(sound, in);
        // It follows the mean square of the tone, which rises faster than it falls and ends near the peak.
        CHECK(std::abs(change(in, out, kRate, kRate) + curve.reductionDb(decibels(level))) < 0.6);
        // The attack has begun after 5 ms and has not ended.
        CHECK(change(in, out, 0, 480) <= 0);
        CHECK(change(in, out, 0, 480) >= change(in, out, kRate, kRate));
    }
    CHECK(change(tone(997, 0.02, kRate), processed(sound, tone(997, 0.02, kRate)), kRate, kRate) == 0);
}

TEST_CASE("the channels are mixed with the one on the other side")
{
    const Sound sound{ChannelMatrix{.direct = 0.75, .cross = -0.25}};
    const auto frame = [&sound](const Samples &in, Sides sides) {
        SoundChain chain(sound, kRate, std::move(sides));
        return play(chain, std::span(in));
    };
    CHECK(frame({8000, 4000}, {1, 0}) == Samples{5000, 1000});
    // A single channel is its own other side, as if both sides had it.
    CHECK(frame({8000}, {0}) == Samples{4000});
    // Front, centre, low frequencies, back and side.
    CHECK(frame({8000, 4000, 800, 400, 1600, 0, 0, 1600}, {1, 0, 2, 3, 5, 4, 7, 6}) == Samples{5000, 1000, 400, 200, 1200, -400, -400, 1200});
    // The one at the back is the fifth.
    CHECK(frame({8000, 4000, 800, 400, 1600, 0, 1600}, {1, 0, 2, 3, 4, 6, 5}) == Samples{5000, 1000, 400, 200, 800, -400, 1200});
}

TEST_CASE("more channels than Audio Core's limiter takes are limited by the loudest one")
{
    constexpr int kChannels = 12;
    Samples samples = tone(441, 0.1, 5000, kChannels);
    const Samples loud = tone(441, 1, 5000, 1);
    for (std::size_t i = 0; i < loud.size(); ++i) samples[i * kChannels + 11] = loud[i];
    const Samples out = processed(limited(6), samples, kChannels);
    REQUIRE(out.size() == samples.size());
    CHECK(peak(out) <= 0.891251 * 32768);
    // All of them by the same gain, so that nothing moves in the room.
    for (std::size_t i = 2000 * kChannels; i < out.size(); i += kChannels) CHECK(std::abs(out[i] * 10 - out[i + 11]) <= 12);
}

TEST_CASE("each song has as many frames as before, whatever its sound is")
{
    AudioPreferences all = withFilter(FilterShape::LowShelf, 200, -9, 0.7);
    all.stereoEnabled = all.compressionEnabled = all.normalizationEnabled = true;
    for (const Sound &sound : {Sound(), stagesOf(withFilter(FilterShape::Peaking, 60, 3, 1)), limited(3), stagesOf(all)}) {
        SoundChain chain(sound, kRate, pairsOf(2));
        // Shorter than the delay, too, and nothing at all.
        for (const int frames : {4000, 100, 0, 239, 240, 241, 1}) {
            CAPTURE(frames);
            const Samples song = tone(997, 0.3, frames);
            CHECK(play(chain, std::span(song)).size() == song.size());
        }
    }
}

TEST_CASE("floats have the sound of integers and pass full scale")
{
    const Samples in = tone(441, 0.7, 9001);
    std::vector<float> samples;
    for (const std::int16_t sample : in) samples.push_back(static_cast<float>(sample) / 32768);
    const auto as = [&samples](const Sound &sound) {
        SoundChain chain(sound, kRate, pairsOf(2));
        return play(chain, std::span(std::as_const(samples)));
    };
    CHECK((as({}) == samples));
    AudioPreferences preferences = withFilter(FilterShape::LowShelf, 200, -9, 0.7);
    preferences.compressionEnabled = preferences.normalizationEnabled = true;
    const Samples integers = processed(stagesOf(preferences), in);
    const std::vector<float> floats = as(stagesOf(preferences));
    REQUIRE(floats.size() == integers.size());
    for (std::size_t i = 0; i < floats.size(); ++i) CHECK(std::abs(floats[i] * 32768 - integers[i]) <= 0.51);
    CHECK(std::ranges::max(as(gain(12))) == doctest::Approx(0.7 * std::pow(10.0, 0.6)).epsilon(0.001));
}

TEST_CASE("a change during a song makes no click")
{
    constexpr double kTone = 220;
    const Samples in = tone(kTone, 0.3, 3 * kRate);
    const double noise = besideTone(in, kTone);
    AudioPreferences deeper = withFilter(FilterShape::LowShelf, 200, 9, 0.7);
    AudioPreferences more = withFilter(FilterShape::Peaking, 60, -12, 4);
    more.stereoEnabled = more.compressionEnabled = more.normalizationEnabled = true;
    const auto changed = [&](const std::vector<Sound> &sounds, std::size_t every) {
        SoundChain chain(stagesOf(withFilter(FilterShape::LowShelf, 200, -9, 0.7)), kRate, pairsOf(2));
        std::vector<Samples> out{feed(chain, std::span(in).first(kRate))};
        std::size_t at = kRate;
        for (const Sound &sound : sounds) {
            chain.set(sound);
            out.push_back(feed(chain, std::span(in).subspan(at, every)));
            at += every;
        }
        out.push_back(feed(chain, std::span(in).subspan(at)));
        return joined(out);
    };
    const auto levelOfEnd = [](const Samples &out) { return rms(std::span(out).last(kRate / 2)); };

    // By 18 dB, to stages of other kinds, a limiter among them, and to none.
    for (const Sound &sound : {stagesOf(deeper), stagesOf(more), Sound()}) {
        CAPTURE(sound.size());
        const Samples out = changed({sound}, 2 * 4800);
        CHECK(besideTone(std::span(out).subspan(kRate / 2), kTone) < noise + 4);
        CHECK(levelOfEnd(out) == doctest::Approx(levelOfEnd(processed(sound, in))).epsilon(0.001));
    }

    // While a finger moves a slider the last value counts.
    std::vector<Sound> slide;
    for (int step = 0; step < 40; ++step) slide.push_back(stagesOf(withFilter(FilterShape::LowShelf, 200, -9 + step / 4.0, 0.7)));
    slide.push_back(stagesOf(deeper));
    const Samples out = changed(slide, 2 * 800);
    CHECK(besideTone(std::span(out).subspan(kRate / 2), kTone) < noise + 4);
    CHECK(levelOfEnd(out) == doctest::Approx(levelOfEnd(processed(stagesOf(deeper), in))).epsilon(0.001));
}

TEST_CASE("a change of the equalizer leaves the compressor where it was")
{
    // It takes seconds to turn the sound down again, which every step of a slider would start.
    AudioPreferences preferences = withFilter(FilterShape::Peaking, 5000, 3, 1);
    preferences.compressionEnabled = true;
    preferences.compressorThreshold = -40;
    preferences.compressorRatio = 10;
    preferences.compressorAttack = 1000;
    const Samples in = tone(997, 0.5, 6 * kRate);
    SoundChain chain(stagesOf(preferences), kRate, pairsOf(2));
    const Samples before = feed(chain, std::span(in).first(10 * kRate));
    preferences.filters[0].gain = 2;
    chain.set(stagesOf(preferences));
    const Samples after = feed(chain, std::span(in).subspan(10 * kRate));
    CHECK(peak(after) < 1.05 * peak(std::span(before).last(kRate / 10)));
}

TEST_CASE("the level never drops while the sound fades")
{
    const Samples in = tone(997, 0.3, kRate);
    for (const auto &[from, to] : {std::pair(Sound(), limited(0)), std::pair(limited(0), Sound()), std::pair(limited(0), gain(0))}) {
        SoundChain chain(from, kRate, pairsOf(2));
        const auto half = std::span(in).first(kRate);
        Samples out = feed(chain, half);
        chain.set(to);
        const Samples rest = play(chain, std::span(in).subspan(kRate));
        out.insert(out.end(), rest.begin(), rest.end());
        CHECK((out == in));
    }
}

TEST_CASE("a song that follows without a gap goes on with the filters of the one before it")
{
    AudioPreferences preferences;
    preferences.bands[0].gain = 9;
    preferences.compressionEnabled = true;
    Sound sound = stagesOf(preferences);
    const Samples in = tone(60, 0.2, kRate);
    for (const bool isLimited : {false, true}) {
        if (isLimited) sound.push_back(Limiter{0.99});
        const Samples whole = processed(sound, in);
        for (const std::ptrdiff_t frames : {1, 100, 240, 7001, kRate / 2}) {
            CAPTURE(frames);
            const Samples first(in.begin(), in.begin() + 2 * frames);
            const Samples second(in.begin() + 2 * frames, in.end());
            SoundChain chain(sound, kRate, pairsOf(2));
            CHECK((joined({play(chain, std::span(first)), play(chain, std::span(second))}) == whole));
        }
    }
    // Which is heard, because a new one begins without them.
    const Samples first(in.begin(), in.begin() + kRate);
    const Samples second(in.begin() + kRate, in.end());
    CHECK((joined({processed(sound, first), processed(sound, second)}) != processed(sound, in)));
}

TEST_CASE("two songs that belong together join without a step while the limiter turns them down")
{
    // The end of the first one is written before anybody knows how loud the second one is.
    for (const double frequency : {50.0, 60.0, 440.0}) {
        const Samples in = tone(frequency, 1, 40'000);
        const Sound sound = limited(6);
        const Samples whole = processed(sound, in);
        const auto largestStep = [](std::span<const std::int16_t> samples) {
            int most = 0;
            for (std::size_t i = 2; i < samples.size(); ++i) most = std::max(most, std::abs(samples[i] - samples[i - 2]));
            return most;
        };
        for (int frames = 20'000; frames < 20'960; frames += 37) {
            CAPTURE(frequency);
            CAPTURE(frames);
            SoundChain chain(sound, kRate, pairsOf(2));
            const auto first = std::span(in).first(static_cast<std::size_t>(2 * frames));
            const Samples out = joined({play(chain, first), play(chain, std::span(in).subspan(first.size()))});
            REQUIRE(out.size() == in.size());
            CHECK(peak(out) <= 0.891251 * 32768);
            const std::span<const std::int16_t> around = std::span(out).subspan(first.size() - 960, 1920);
            CHECK(largestStep(around) <= largestStep(in));
            // A hundredth of the tone. The gains of the two ends differ by up to a tenth.
            CHECK(besideTone(around, frequency) < 0.01 * 32768);
            // Behind the join it is the uncut one again.
            CHECK(std::ranges::equal(std::span(out).subspan(first.size() + 480), std::span(whole).subspan(first.size() + 480)));
        }
    }
}

TEST_CASE("a song that ends while the sound changes twice joins the next one without a step")
{
    const Samples in = tone(50, 1, 40'000);
    const int own = [&in] {
        int most = 0;
        for (std::size_t i = 2; i < in.size(); ++i) most = std::max(most, std::abs(in[i] - in[i - 2]));
        return most;
    }();
    // The first change is complete 5040 frames after it began, and the second one waits for that.
    for (std::size_t frames = 4700; frames < 5100; frames += 9) {
        CAPTURE(frames);
        SoundChain chain(limited(6), kRate, pairsOf(2));
        const auto part = [&in](std::size_t from, std::size_t count) { return std::span(in).subspan(2 * from, 2 * count); };
        const Samples before = feed(chain, part(0, 20'000));
        chain.set(limited(5.9));
        const Samples begun = feed(chain, part(20'000, 100));
        chain.set(limited(5.8));
        const Samples end = play(chain, part(20'100, frames));
        const Samples next = play(chain, part(20'100 + frames, 5000));
        const Samples out = joined({before, begun, end, next});
        const std::size_t at = 2 * (20'100 + frames);
        for (std::size_t i = at - 400; i < at + 400; ++i) REQUIRE(std::abs(out[i] - out[i - 2]) <= own);
    }
}

TEST_CASE("a damaged sample is silence and leaves the filters alone")
{
    AudioPreferences preferences = withFilter(FilterShape::LowShelf, 200, 6, 0.7);
    preferences.compressionEnabled = preferences.normalizationEnabled = true;
    std::vector<float> samples;
    for (const std::int16_t sample : tone(440, 0.25, kRate)) samples.push_back(static_cast<float>(sample) / 32768);
    using Limits = std::numeric_limits<float>;
    for (const float damage : {Limits::quiet_NaN(), Limits::infinity(), Limits::max(), -1e17F, 1e4F}) {
        CAPTURE(damage);
        SoundChain chain(stagesOf(preferences), kRate, pairsOf(2));
        std::vector<float> damaged = samples;
        damaged[2000] = damage;
        const std::vector<float> out = play(chain, std::span(std::as_const(damaged)));
        SoundChain other(stagesOf(preferences), kRate, pairsOf(2));
        const std::vector<float> whole = play(other, std::span(std::as_const(samples)));
        REQUIRE(out.size() == whole.size());
        for (std::size_t i = kRate; i < out.size(); ++i) REQUIRE(std::abs(out[i] - whole[i]) < 0.001);
    }}

TEST_CASE("the highest rates have a limiter that looks less far ahead")
{
    for (const int rate : {1'638'000, 2'822'400, 22'579'200}) {
        CAPTURE(rate);
        const Samples in = tone(20'000, 1, 30'000, 1, rate);
        const Samples out = processed(limited(6), in, 1, rate);
        REQUIRE(out.size() == in.size());
        CHECK(peak(out) <= 0.891251 * 32768);
        CHECK(peak(out) > 0.88 * 32768);
    }
}
