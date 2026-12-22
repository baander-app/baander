#include "baander/client/media/music_preferences.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

AudioPreferences read(const char *text)
{
    return AudioPreferences::fromPayload(Json::parse(text).value());
}

Json bandsOf(const Json &first)
{
    Json bands = Json::array({first});
    while (bands.size() < 10) bands.append(Json::object({{"gain", 1}, {"q", 2}}));
    return bands;
}

} // namespace

TEST_CASE("an audio preference comes back as it was read")
{
    const Json payload = Json::object({
        {"schemaVersion", 1},
        {"enabled", false},
        {"eqMode", "parametric"},
        {"preampDb", -2.5},
        {"bands", bandsOf(Json::object({{"gain", -3.5}, {"q", 0.9}}))},
        {"filters", Json::array({Json::object({{"enabled", false}, {"type", "lowshelf"}, {"frequency", 73}, {"gain", 3}, {"q", 0.7}}),
                                 Json::object({{"enabled", true}, {"type", "highshelf"}, {"frequency", 9000}, {"gain", -2}, {"q", 1}})})},
        {"preset", "ROCK"},
        {"visualizerMode", "waveform"},
        {"compressionEnabled", true},
        {"compressorThreshold", -30},
        {"compressorRatio", 4},
        {"compressorKnee", 12},
        {"compressorAttack", 5},
        {"compressorRelease", 300},
        {"masterGain", 1.5},
        {"normalizationEnabled", true},
        {"targetLufs", -16},
        {"stereoEnabled", true},
        {"stereoWidth", 1.2},
        {"stereoMode", "side"},
        {"crossfeedEnabled", true},
        {"crossfeedPreset", "heavy"},
        {"loudnessContourEnabled", true},
        {"chainOrder", Json::array({"masterGain", "eq", "compressor", "stereo", "crossfeed", "loudness"})},
    });
    CHECK(AudioPreferences::fromPayload(payload).toPayload() == payload);
}

TEST_CASE("a value outside its range is clamped to it")
{
    const AudioPreferences high = read(R"({"schemaVersion":1,"preampDb":99,"compressorThreshold":3,"compressorRatio":21,
        "compressorKnee":41,"compressorAttack":101,"compressorRelease":1001,"masterGain":13,"stereoWidth":2.5,"targetLufs":7,
        "filters":[{"frequency":30000,"gain":25,"q":21}]})");
    CHECK(high.preampDb == 24);
    CHECK(high.compressorThreshold == 0);
    CHECK(high.compressorRatio == 20);
    CHECK(high.compressorKnee == 40);
    CHECK(high.compressorAttack == 100);
    CHECK(high.compressorRelease == 1000);
    CHECK(high.masterGain == 12);
    CHECK(high.stereoWidth == 2);
    // The server takes every number here, and the gain it leads to has its own limits.
    CHECK(high.targetLufs == 7);
    CHECK(high.filters == std::vector{EqualizerFilter{.frequency = 20'000, .gain = 24, .q = 20}});

    const AudioPreferences low = read(R"({"schemaVersion":1,"preampDb":-99,"compressorThreshold":-51,"compressorRatio":0,
        "compressorKnee":-1,"compressorAttack":0,"compressorRelease":9,"masterGain":-13,"stereoWidth":-1,
        "filters":[{"frequency":1,"gain":-25,"q":0}]})");
    CHECK(low.preampDb == -24);
    CHECK(low.compressorThreshold == -50);
    CHECK(low.compressorRatio == 1);
    CHECK(low.compressorKnee == 0);
    CHECK(low.compressorAttack == 0.1);
    CHECK(low.compressorRelease == 10);
    CHECK(low.masterGain == -12);
    CHECK(low.stereoWidth == 0);
    CHECK(low.filters == std::vector{EqualizerFilter{.frequency = 20, .gain = -24, .q = 0.1}});

    const auto firstBand = [](double gain, double q) {
        return AudioPreferences::fromPayload(Json::object({{"bands", bandsOf(Json::object({{"gain", gain}, {"q", q}}))}})).bands[0];
    };
    CHECK(firstBand(13, 11) == EqualizerBand{.gain = 12, .q = 10});
    CHECK(firstBand(-13, 0) == EqualizerBand{.gain = -12, .q = 0.1});
}

TEST_CASE("a missing or unknown value is the default")
{
    CHECK(read("{}") == AudioPreferences());
    CHECK(read(R"({"schemaVersion":1,"enabled":"yes","eqMode":"auto","preampDb":"3","preset":7,"visualizerMode":null,
        "masterGain":[1],"stereoMode":"wide","crossfeedPreset":"","bands":{},"filters":[3,"x"]})") == AudioPreferences());
    CHECK(read(R"({"schemaVersion":1,"filters":[{"type":"notch"}]})").filters == std::vector{EqualizerFilter()});
}

TEST_CASE("a payload from before the parametric equalizer")
{
    const AudioPreferences preferences = AudioPreferences::fromPayload(Json::object({
        {"eqMode", "parametric"},
        {"preampDb", 3},
        {"filters", Json::array({Json::object()})},
        {"bands", bandsOf(-4)},
    }));
    CHECK(preferences.equalizerMode == EqualizerMode::Graphic);
    CHECK(preferences.preampDb == 0);
    CHECK(preferences.filters.empty());
    CHECK(preferences.bands[0] == EqualizerBand{.gain = -4, .q = 0.7});
    CHECK(preferences.bands[1] == EqualizerBand{.gain = 1, .q = 2});
}

TEST_CASE("lists of another length")
{
    Json bands = bandsOf(Json::object({{"gain", 5}}));
    bands.append(Json::object({{"gain", 9}}));
    CHECK(AudioPreferences::fromPayload(Json::object({{"bands", bands}})).bands[0].gain == 5);
    // Fewer bands say nothing about which ones they are.
    CHECK(read(R"({"bands":[{"gain":5}]})").bands == AudioPreferences().bands);

    Json filters = Json::array();
    for (int index = 0; index < 20; ++index) filters.append(Json::object({{"gain", 1}}));
    CHECK(AudioPreferences::fromPayload(Json::object({{"schemaVersion", 1}, {"filters", filters}})).filters.size() == 15);
}

TEST_CASE("an order of the steps counts only when it is complete")
{
    CHECK(read(R"({"chainOrder":["masterGain","loudness","crossfeed","stereo","compressor","eq"]})").order.front() == SoundStep::MasterGain);
    for (const char *broken : {R"({"chainOrder":["eq","eq","stereo","crossfeed","loudness","masterGain"]})",
                               R"({"chainOrder":["masterGain","loudness","crossfeed","stereo","compressor"]})",
                               R"({"chainOrder":["masterGain","loudness","crossfeed","stereo","compressor","eq","reverb"]})",
                               R"({"chainOrder":["masterGain","loudness","crossfeed","stereo","compressor",1]})"}) {
        CAPTURE(broken);
        CHECK(read(broken).order == AudioPreferences().order);
    }
}

TEST_CASE("player preferences")
{
    const PlayerPreferences preferences = PlayerPreferences::fromPayload(
        Json::parse(R"({"crossfadeEnabled":true,"crossfadeDuration":20,"volume":1.5,"muted":true,"replayGainEnabled":true,"repeat":"all","shuffle":true})").value());
    CHECK(preferences == PlayerPreferences{.crossfadeEnabled = true, .crossfadeDuration = 12, .volume = 1, .muted = true,
                                           .replayGainEnabled = true, .repeat = RepeatMode::All, .shuffle = true});
    // Replay gain is not the player's to change, so its save leaves the field out.
    CHECK(preferences.toPayload() == Json::parse(R"({"crossfadeEnabled":true,"crossfadeDuration":12,"volume":1,"muted":true,"repeat":"all","shuffle":true})"));
    CHECK(PlayerPreferences::fromPayload(Json()) == PlayerPreferences());
    CHECK(PlayerPreferences::fromPayload(Json::object({{"repeat", "sometimes"}, {"volume", -1}})) == PlayerPreferences{.volume = 0});
}
