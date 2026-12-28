#include "sound_chain.h"

#include "baander/client/media/compressor_curve.h"
#include "baander/client/media/equalizer_chain.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <cmath>
#include <numbers>
#include <ranges>

using namespace baander::client;
using baander::sound::SoundChain;

namespace {

using Samples = std::vector<std::int16_t>;
using Sound = std::vector<baander_sound_stage>;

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

/** Hands the samples over in the uneven parts that decoders give. */
Samples feed(SoundChain &chain, std::span<const std::int16_t> samples, int channels = 2)
{
    Samples written(samples.size());
    std::span<std::int16_t> rest(written);
    for (std::size_t frames = 1; !samples.empty(); frames = frames % 1500 + 331) {
        const std::size_t count = std::min(samples.size(), frames * static_cast<std::size_t>(channels));
        chain.process(samples.first(count), rest.data());
        samples = samples.subspan(count);
        rest = rest.subspan(count);
    }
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
    SoundChain chain(sound, rate, channels);
    return feed(chain, samples, channels);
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

/** As the C interface hands them to an app. */
Sound stagesOf(const AudioPreferences &preferences, const std::optional<Loudness> &loudness = {}, double rate = kRate)
{
    struct ToC
    {
        baander_sound_stage operator()(const Gain &gain) const { return {BAANDER_SOUND_GAIN, {gain.factor}}; }
        baander_sound_stage operator()(const Biquad &filter) const
        {
            return {BAANDER_SOUND_BIQUAD, {filter.b0, filter.b1, filter.b2, filter.a1, filter.a2}};
        }
        baander_sound_stage operator()(const Compressor &c) const
        {
            return {BAANDER_SOUND_COMPRESSOR, {c.threshold, c.ratio, c.knee, c.attack, c.release}};
        }
        baander_sound_stage operator()(const ChannelMatrix &matrix) const { return {BAANDER_SOUND_CHANNEL_MATRIX, {matrix.direct, matrix.cross}}; }
        baander_sound_stage operator()(const Limiter &limiter) const { return {BAANDER_SOUND_LIMITER, {limiter.limit}}; }
    };
    Sound sound;
    for (const SoundStage &stage : soundStages(preferences, loudness, rate, 100)) sound.push_back(std::visit(ToC(), stage));
    return sound;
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
    return {{BAANDER_SOUND_GAIN, {std::pow(10.0, decibels / 20)}}};
}

/** The gain of the normalization with its limiter. */
Sound limited(double decibels)
{
    Sound sound = gain(decibels);
    sound.push_back({BAANDER_SOUND_LIMITER, {0.891251}});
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
    // A limiter that has nothing to do is 5 ms late.
    const Samples quiet = tone(997, 0.8, 9001);
    const Samples out = processed(limited(0), quiet);
    constexpr std::size_t kLate = 2 * 240;
    CHECK(std::ranges::equal(std::span(out).subspan(kLate), std::span(quiet).first(quiet.size() - kLate)));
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
    const Sound sound{{BAANDER_SOUND_COMPRESSOR, {-24, 4, 6, 10, 200}}};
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
    const Sound sound{{BAANDER_SOUND_CHANNEL_MATRIX, {0.75, -0.25}}};
    const auto frame = [&sound](const Samples &in) { return processed(sound, in, static_cast<int>(in.size())); };
    CHECK(frame({8000, 4000}) == Samples{5000, 1000});
    // A single channel is its own other side, as if both sides had it.
    CHECK(frame({8000}) == Samples{4000});
    // Front, centre, low frequencies, back and side in Android's order.
    CHECK(frame({8000, 4000, 800, 400, 1600, 0, 0, 1600}) == Samples{5000, 1000, 400, 200, 1200, -400, -400, 1200});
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
        SoundChain chain(stagesOf(withFilter(FilterShape::LowShelf, 200, -9, 0.7)), kRate, 2);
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

    // By 18 dB, to stages of other kinds, whose limiter is late, and to none.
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
    SoundChain chain(stagesOf(preferences), kRate, 2);
    const Samples before = feed(chain, std::span(in).first(10 * kRate));
    preferences.filters[0].gain = 2;
    chain.set(stagesOf(preferences));
    const Samples after = feed(chain, std::span(in).subspan(10 * kRate));
    CHECK(peak(after) < 1.05 * peak(std::span(before).last(kRate / 10)));
}

TEST_CASE("a song that follows without a gap goes on with the filters of the one before it")
{
    AudioPreferences preferences;
    preferences.bands[0].gain = 9;
    preferences.compressionEnabled = preferences.normalizationEnabled = true;
    const Sound sound = stagesOf(preferences);
    const Samples in = tone(60, 0.4, kRate);
    const Samples first(in.begin(), in.begin() + kRate);
    const Samples second(in.begin() + kRate, in.end());
    const Samples whole = processed(sound, in);
    SoundChain chain(sound, kRate, 2);
    CHECK((joined({feed(chain, first), feed(chain, second)}) == whole));
    // Which is heard, because a new one begins without them.
    CHECK((joined({processed(sound, first), processed(sound, second)}) != whole));
}
