#include "baander/client/settings/equalizer_files.h"

#include "baander/client/media/music_preferences.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

namespace {

Json correction()
{
    AudioPreferences settings;
    settings.equalizerMode = EqualizerMode::Parametric;
    settings.preampDb = -3.5;
    settings.filters = {{.shape = FilterShape::LowShelf, .frequency = 105, .gain = 4.25, .q = 0.7},
                        {.enabled = false, .shape = FilterShape::Peaking, .frequency = 1800, .gain = -4, .q = 1.41},
                        {.shape = FilterShape::HighShelf, .frequency = 10'000, .gain = 0.1, .q = 2}};
    return settings.toPayload();
}

Json profile(Json payload = correction()) { return Json::object({{"name", "Desk"}, {"icon", "monitor"}, {"payload", std::move(payload)}}); }

EqualizerProfileFile readBack(const std::expected<std::string, Failure> &text)
{
    REQUIRE(text);
    const auto file = readProfileFile(*text, "Desk");
    REQUIRE(file);
    return *file;
}

std::string refusalOf(std::string_view text, std::string_view name = "Desk")
{
    const auto file = readProfileFile(text, name);
    REQUIRE_FALSE(file);
    return file.error().message;
}

} // namespace

TEST_CASE("a profile comes back from either form of file")
{
    const EqualizerProfileFile own = readBack(baanderProfileFile(profile()));
    CHECK(own.name == "Desk");
    CHECK(own.icon == "monitor");
    CHECK(own.settings == correction());

    const auto text = apoProfileFile(profile());
    REQUIRE(text);
    CHECK(*text == "# Desk\n"
                   "# Input preamp and parametric filters only. Use Bånder format for the complete processing chain.\n"
                   "Preamp: -3.5 dB\n"
                   "Filter 1: ON LSC Fc 105 Hz Gain 4.25 dB Q 0.7\n"
                   "Filter 2: OFF PK Fc 1800 Hz Gain -4 dB Q 1.41\n"
                   "Filter 3: ON HSC Fc 10000 Hz Gain 0.1 dB Q 2\n");
    const EqualizerProfileFile apo = readBack(text);
    CHECK(apo.name == "Desk");
    CHECK(apo.icon == "custom");
    CHECK(apo.settings == correction());
}

TEST_CASE("a correction is read as other programs write it")
{
    const auto file = readProfileFile("\xEF\xBB\xBF# Room\r\n\r\npreamp:-3 dB # headroom\r\nFilter: on peq fc +1000. hz gain .5 db q 1.2\r\nFILTER 12: OFF HS Fc 0020 Hz Gain -24 dB Q 20", "  ");
    REQUIRE(file);
    CHECK(file->name == "Imported profile");
    const AudioPreferences settings = AudioPreferences::fromPayload(file->settings);
    CHECK(settings.preampDb == -3);
    REQUIRE(settings.filters.size() == 2);
    CHECK(settings.filters[0] == EqualizerFilter{.frequency = 1000, .gain = 0.5, .q = 1.2});
    CHECK(settings.filters[1] == EqualizerFilter{.enabled = false, .shape = FilterShape::HighShelf, .frequency = 20, .gain = -24, .q = 20});
}

TEST_CASE("a line that cannot be read is named")
{
    const std::string unknown = "Unsupported correction command. Use PK/PEQ, LS/LSC or HS/HSC with Fc, Gain and Q.";
    CHECK(refusalOf("Preamp: -3 dB\nReverb: ON\n") == "Line 2: " + unknown);
    for (const char *line : {"Preamp -3 dB", "Preamp : -3 dB", "Preamp: -3", "Preamp: 1e1 dB", "Preamp: . dB", "Filter 1: ON NO Fc 1000 Hz Gain 1 dB Q 1", "Filter 1: MAYBE PK Fc 1000 Hz Gain 1 dB Q 1",
                             "Filter one: ON PK Fc 1000 Hz Gain 1 dB Q 1", "Filter 1: ON PK Fc 1000 Hz Gain 1 dB BW 1"}) {
        CAPTURE(line);
        CHECK(refusalOf(line) == "Line 1: " + unknown);
    }
    CHECK(refusalOf("Preamp: 0 dB\nPreamp: 0 dB") == "Line 2: Multiple preamps are not supported.");
    CHECK(refusalOf("Preamp: 25 dB") == "Line 1: Preamp must be between -24 and 24 dB.");
    CHECK(refusalOf("\nFilter 1: ON PK Fc 19 Hz Gain 1 dB Q 1") == "Line 2: Frequency must be between 20 and 20000 Hz.");
    CHECK(refusalOf("Filter 1: ON PK Fc " + std::string(400, '9') + " Hz Gain 1 dB Q 1") == "Line 1: Frequency must be between 20 and 20000 Hz.");
    CHECK(refusalOf("Filter 1: ON PK Fc 100 Hz Gain -25 dB Q 1") == "Line 1: Gain must be between -24 and 24 dB.");
    CHECK(refusalOf("Filter 1: ON PK Fc 100 Hz Gain 1 dB Q 0") == "Line 1: Q must be between 0.1 and 20.");
    std::string many;
    for (int i = 0; i < 16; ++i) many += "Filter: ON PK Fc 100 Hz Gain 1 dB Q 1\n";
    CHECK(refusalOf(many) == "Line 16: At most 15 filters are supported.");
    CHECK(refusalOf("# nothing\n") == "The file contains no correction commands.");
}

TEST_CASE("a file of another kind is refused with the reason")
{
    CHECK(refusalOf(" \r\n") == "Profile file is empty.");
    CHECK(refusalOf(std::string(64 * 1024 + 1, 'x')) == "Profile file exceeds 64 KiB.");
    CHECK(refusalOf("{\"format\":") == "The profile document is not valid JSON.");
    CHECK(refusalOf("[]") == "Unsupported Bånder profile document version.");
    const Json document = *Json::parse(*baanderProfileFile(profile()));
    const auto with = [&document](const char *member, Json value) { return Json(document).set(member, std::move(value)).dump(); };
    CHECK(refusalOf(with("schemaVersion", 2)) == "Unsupported Bånder profile document version.");
    CHECK(refusalOf(with("author", "Anna")) == "Unsupported Bånder profile document fields.");
    CHECK(refusalOf(with("icon", "boombox")) == "Invalid profile icon.");
    CHECK(refusalOf(with("name", "  ")) == "Profile name must contain 1–255 characters.");
    CHECK(refusalOf(with("settings", "loud")) == "Profile settings must be an object.");
    CHECK(refusalOf(with("settings", Json::object({{"note", std::string(17'000, 'x')}}))) == "Profile settings exceed 16 KiB.");
    CHECK(refusalOf(with("settings", correction().set("masterGain", 13))) == "Master gain must be between -12 and 12 dB.");
    CHECK(refusalOf("Preamp: 0 dB", std::string(256, 'x')) == "Profile name must contain 1–255 characters.");
}

TEST_CASE("settings from before the present schema keep their form")
{
    const Json older = Json::object({{"masterGain", 3}});
    CHECK(readBack(baanderProfileFile(profile(older))).settings == older);
    CHECK(readBack(baanderProfileFile(profile(Json::array()))).settings == Json::array());
    for (const Json &payload : {older, Json(AudioPreferences().toPayload())}) {
        const auto text = apoProfileFile(profile(payload));
        REQUIRE_FALSE(text);
        CHECK(text.error().message == "Text export requires a saved parametric correction. Use Bånder export for this profile.");
    }
}

TEST_CASE("a name counts characters and an unknown icon is the plain one")
{
    std::string name;
    for (int i = 0; i < 255; ++i) name += "å";
    CHECK(equalizerProfileName(' ' + name) == name);
    CHECK_FALSE(equalizerProfileName(name + 'x'));
    CHECK(equalizerProfileIcon("tv") == "tv");
    CHECK(equalizerProfileIcon("boombox") == "custom");
}
