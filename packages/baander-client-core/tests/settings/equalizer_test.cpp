#include "baander/client/settings/equalizer.h"

#include "baander/client/media/equalizer_chain.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

AudioPreferences changed(const char *change, AudioPreferences settings = {}) { return changedSettings(std::move(settings), json(change)); }

std::string problemWith(const char *member, const Json &value)
{
    const auto problem = settingsProblem(AudioPreferences().toPayload().set(member, value));
    return problem ? problem->message : std::string();
}

} // namespace

TEST_CASE("a step of the editor takes the nearest value in range and leaves an unknown one")
{
    CHECK(changed(R"({"masterGain": 4})").masterGain == 4);
    CHECK(changed(R"({"masterGain": 40})").masterGain == 12);
    CHECK(changed(R"({"preampDb": -100})").preampDb == -24);
    CHECK(changed(R"({"stereoMode": "mid", "eqMode": "parametric"})").stereoMode == StereoMode::Mid);

    AudioPreferences settings;
    settings.masterGain = 3;
    settings.stereoMode = StereoMode::Side;
    settings.visualizerMode = "phase";
    CHECK(changed(R"({"masterGain": null, "stereoMode": "quadro", "visualizerMode": "lasers", "chainOrder": ["eq"], "band": {"index": 10, "gain": 1}})", settings) == settings);
    CHECK(changed(R"({"filter": {"index": 0, "gain": 1}, "removeFilter": 0, "moveStep": {"index": 5, "by": 1}})", settings) == settings);
}

TEST_CASE("a preset is its gains until a band is moved")
{
    AudioPreferences settings = changed(R"({"preset": "ROCK"})");
    CHECK(settings.preset == "ROCK");
    CHECK(settings.bands[0].gain == 4);
    CHECK(settings.bands[4].gain == -2);
    settings = changed(R"({"band": {"index": 4, "q": 2}})", settings);
    CHECK(settings.preset == "ROCK");
    CHECK(settings.bands[4] == EqualizerBand{.gain = -2, .q = 2});
    settings = changed(R"({"band": {"index": 4, "gain": 99}})", settings);
    CHECK(settings.preset == "FLAT");
    CHECK(settings.bands[4] == EqualizerBand{.gain = 12, .q = 2});
    CHECK(changed(R"({"preset": "DISCO"})", settings) == settings);
}

TEST_CASE("filters are added up to fifteen, changed and removed")
{
    AudioPreferences settings;
    for (int i = 0; i < 16; ++i) settings = changed(R"({"addFilter": true})", settings);
    REQUIRE(settings.filters.size() == 15);
    CHECK(settings.filters[0] == EqualizerFilter());
    settings = changed(R"({"filter": {"index": 1, "type": "lowshelf", "frequency": 5, "gain": 3, "enabled": false}})", settings);
    CHECK(settings.filters[1] == EqualizerFilter{.enabled = false, .shape = FilterShape::LowShelf, .frequency = 20, .gain = 3});
    settings = changed(R"({"removeFilter": 0})", settings);
    CHECK(settings.filters.size() == 14);
    CHECK(settings.filters[0].gain == 3);
}

TEST_CASE("steps of the processing trade places, and a reset leaves the rest")
{
    AudioPreferences settings = changed(R"({"moveStep": {"index": 1, "by": -1}, "masterGain": 2, "enabled": false, "preampDb": 3, "addFilter": true})");
    CHECK(settings.order[0] == SoundStep::Compressor);
    CHECK(settings.order[1] == SoundStep::Equalizer);
    AudioPreferences expected = settings;
    expected.equalizerEnabled = true;
    expected.preampDb = 0;
    expected.filters.clear();
    CHECK(changed(R"({"reset": "equalizer"})", settings) == expected);
    CHECK(changed(R"({"reset": "all"})", settings) == AudioPreferences());
}

TEST_CASE("settings that the server would refuse are named")
{
    CHECK_FALSE(settingsProblem(AudioPreferences().toPayload()));
    CHECK_FALSE(settingsProblem(changed(R"({"preset": "JAZZ", "addFilter": true, "chainOrder": ["stereo", "eq", "compressor", "crossfeed", "loudness", "masterGain"]})").toPayload()));
    CHECK(settingsProblem(Json())->message == "Audio settings must be an object.");
    CHECK(problemWith("schemaVersion", 2) == "Unsupported audio settings version.");
    CHECK(problemWith("eqMode", "tube") == "Invalid equalizer mode.");
    CHECK(problemWith("preampDb", 24.5) == "Preamp must be between -24 and 24 dB.");
    CHECK(problemWith("bands", Json::array()) == "Exactly 10 graphic EQ bands are required.");
    Json bands = AudioPreferences().toPayload()["bands"];
    bands.mutableItems()[2] = Json::object({{"gain", 13}, {"q", 1}});
    CHECK(problemWith("bands", bands) == "Band 3 must use gain -12–12 dB and Q 0.1–10.");
    CHECK(problemWith("filters", Json()) == "At most 15 parametric filters are supported.");
    CHECK(problemWith("filters", json(R"([{"enabled": true, "type": "peaking", "frequency": 1000, "gain": 1, "q": 1}, 7])")) == "Filter 2 has an invalid type, frequency, gain or Q.");
    CHECK(problemWith("filters", json(R"([{"enabled": true, "type": "notch", "frequency": 1000, "gain": 1, "q": 1}])")) == "Filter 1 has an invalid type, frequency, gain or Q.");
    CHECK(problemWith("enabled", 1) == "EQ enabled must be true or false.");
    CHECK(problemWith("preset", "DISCO") == "Invalid EQ preset.");
    CHECK(problemWith("visualizerMode", "") == "Invalid visualizer mode.");
    CHECK(problemWith("stereoEnabled", "yes") == "Processing switches must be true or false.");
    CHECK(problemWith("compressorRatio", 0) == "Compressor ratio must be between 1 and 20.");
    CHECK(problemWith("targetLufs", Json()) == "Enter a finite loudness target in LUFS.");
    CHECK(problemWith("chainOrder", json(R"(["eq", "eq", "stereo", "crossfeed", "loudness", "masterGain"])")) == "Processing chain order must contain every stage once.");
}

TEST_CASE("an older profile fills the gaps with the account's settings")
{
    AudioPreferences account;
    account.masterGain = -3;
    account.stereoWidth = 1.5;
    CHECK(profileSettings(Json::array(), account) == account);
    const auto older = profileSettings(json(R"({"masterGain": 2, "preset": "ROCK"})"), account);
    REQUIRE(older);
    CHECK(older->masterGain == 2);
    CHECK(older->stereoWidth == 1.5);
    CHECK(older->bands == account.bands);
    CHECK_FALSE(profileSettings(json(R"({"masterGain": 2, "reverb": true})"), account));
    CHECK_FALSE(profileSettings(json(R"({"masterGain": 2, "preampDb": 3})"), account));

    CHECK(profileSettings(AudioPreferences().toPayload(), account) == AudioPreferences());
    CHECK_FALSE(profileSettings(AudioPreferences().toPayload().set("schemaVersion", 2), account));
    CHECK_FALSE(profileSettings(Json("flat"), account));
}

TEST_CASE("an editor shows whole settings with a preset and a picture that exist")
{
    CHECK(editableSettings(Json()) == AudioPreferences());
    const AudioPreferences settings = editableSettings(json(R"({"schemaVersion": 1, "masterGain": 5, "preset": "DISCO", "visualizerMode": "lasers", "preampDb": 2})"));
    CHECK(settings.masterGain == 5);
    CHECK(settings.preampDb == 2);
    CHECK(settings.preset == "FLAT");
    CHECK(settings.visualizerMode == "spectrum");
    CHECK(editableSettings(json(R"({"masterGain": 5, "preampDb": 2})")).preampDb == 0);
}
