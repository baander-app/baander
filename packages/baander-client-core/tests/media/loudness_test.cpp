#include "baander/client/media/loudness.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <cmath>
#include <numbers>
#include <vector>

using namespace baander::client;

namespace {

std::vector<float> tone(double level, double seconds, int sampleRate, int channels)
{
    std::vector<float> samples;
    for (int frame = 0; frame < static_cast<int>(seconds * sampleRate); ++frame) {
        const double value = std::pow(10.0, level / 20) * std::sin(2 * std::numbers::pi * 997 * frame / sampleRate);
        samples.insert(samples.end(), static_cast<std::size_t>(channels), static_cast<float>(value));
    }
    return samples;
}

/** Hands the samples over in parts of so many frames. */
SampleSource inParts(const std::vector<float> &samples, int channels, std::size_t frames)
{
    return [&samples, part = frames * static_cast<std::size_t>(channels)](const SampleSink &sink) {
        std::span<const float> rest(samples);
        while (!rest.empty()) {
            const std::size_t length = std::min(part, rest.size());
            sink(rest.first(length));
            rest = rest.subspan(length);
        }
        return true;
    };
}

} // namespace

TEST_CASE("a tone at -8 dBFS on both channels measures -8 LUFS")
{
    const std::vector<float> samples = tone(-8, 3, 48000, 2);
    const auto loudness = measureLoudness(48000, 2, inParts(samples, 2, 4096));
    REQUIRE(loudness);
    CHECK(std::abs(loudness->integratedLufs + 8) < 0.1);
    CHECK(std::abs(loudness->samplePeakDbfs + 8) < 0.1);
    CHECK(loudness->truePeakDbtp >= loudness->samplePeakDbfs);
    CHECK(loudness->sampleRate == 48000);
    CHECK(loudness->channels == 2);
    CHECK(measureLoudness(48000, 2, inParts(samples, 2, 577)) == loudness);
}

TEST_CASE("nothing is measured without enough sound or a format the meter takes")
{
    const std::vector<float> samples = tone(-8, 0.5, 48000, 1);
    const std::vector<float> brief = tone(-8, 0.1, 48000, 1);
    CHECK(measureLoudness(48000, 1, inParts(samples, 1, 4096)));
    CHECK_FALSE(measureLoudness(48000, 1, inParts(brief, 1, 4096)));
    CHECK_FALSE(measureLoudness(7999, 1, inParts(samples, 1, 4096)));
    CHECK_FALSE(measureLoudness(48000, kMostLoudnessChannels + 1, inParts(samples, 1, 4096)));
    CHECK_FALSE(measureLoudness(48000, 0, inParts(samples, 1, 4096)));

    const auto broken = [&samples](const SampleSink &sink) {
        sink(samples);
        return false;
    };
    CHECK_FALSE(measureLoudness(48000, 1, broken));
}

TEST_CASE("the cache keeps what was measured")
{
    const Loudness loudness{.integratedLufs = -8.25, .samplePeakDbfs = -1, .truePeakDbtp = -0.8, .sampleRate = 44100, .channels = 2, .sampleFormat = "s16"};
    LoudnessCache cache;
    cache.store("song-one", loudness);
    cache.store("song-two", {.integratedLufs = -20});
    CHECK(cache.find("song-one") == loudness);
    CHECK_FALSE(cache.find("song-three"));

    LoudnessCache stored(Json::parse(cache.toJson().dump()).value());
    CHECK(stored.find("song-one") == loudness);
    CHECK(stored.remove("song-one"));
    CHECK_FALSE(stored.remove("song-one"));
    CHECK_FALSE(stored.find("song-one"));
    CHECK(stored.size() == 1);
}

TEST_CASE("the stored form of the cache")
{
    const Json stored = Json::parse(R"({"version":1,"tracks":{
        "song-one":{"integratedLufs":-8,"samplePeakDbfs":-1,"truePeakDbtp":-0.8,"sampleRate":48000,"channels":2,"sampleFormat":"s16"},
        "song-two":{"sampleRate":48000},
        "song-three":7}})").value();
    const LoudnessCache cache(stored);
    CHECK(cache.size() == 1);
    CHECK(cache.toJson()["tracks"]["song-one"] == stored["tracks"]["song-one"]);
    CHECK(cache.toJson()["version"] == 1);
    CHECK(LoudnessCache(Json("broken")).size() == 0);
}
