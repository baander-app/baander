#include "baander/client/settings/equalizer.h"

#include <algorithm>
#include <array>
#include <cstddef>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

struct Preset
{
    std::string_view name;
    std::array<int, 10> gains;
};

constexpr std::array<Preset, 9> kPresets{{
    {"FLAT", {0, 0, 0, 0, 0, 0, 0, 0, 0, 0}},
    {"ROCK", {4, 3, 1, -1, -2, 0, 1, 3, 4, 4}},
    {"POP", {-1, 1, 3, 4, 3, 0, -1, -1, 1, 2}},
    {"JAZZ", {3, 2, 0, 2, -2, -2, 0, 1, 3, 3}},
    {"CLASSICAL", {4, 3, 2, 1, -1, -1, 0, 2, 3, 4}},
    {"BASS", {6, 5, 4, 2, 0, -1, -2, -2, -1, 0}},
    {"TREBLE", {0, -1, -2, -1, 0, 1, 3, 4, 5, 6}},
    {"VOCAL", {-2, -1, 0, 2, 4, 4, 2, 0, -1, -2}},
    {"LOUDNESS", {6, 5, 4, 2, 0, -1, -2, -3, -4, -5}},
}};

constexpr std::array<std::string_view, 7> kPictures{"spectrum", "meters", "phase", "enhanced-spectrum", "circular", "spectrogram", "particles"};

/** What the settings had before the parametric equalizer came. */
constexpr std::array<std::string_view, 4> kSchemaMembers{"schemaVersion", "eqMode", "preampDb", "filters"};

const Preset *presetOf(std::string_view name)
{
    const auto found = std::ranges::find(kPresets, name, &Preset::name);
    return found == kPresets.end() ? nullptr : &*found;
}

bool isPicture(const std::string &name)
{
    return std::ranges::contains(kPictures, name);
}

/** The settings with other values for members of the payload, whose ranges hold here too. */
AudioPreferences with(AudioPreferences settings, Json members)
{
    members.set("schemaVersion", 1);
    if (presetOf(members["preset"].string()) == nullptr) members.remove("preset");
    if (!isPicture(members["visualizerMode"].string())) members.remove("visualizerMode");
    return AudioPreferences::fromPayload(members, std::move(settings));
}

/** The list with other values for numbers, switches and texts of the entry at `index`. */
Json changedEntry(Json list, const Json &change)
{
    const auto index = change["index"].integer(-1);
    if (index < 0 || index >= std::ssize(list.items())) return list;
    Json &entry = list.mutableItems()[static_cast<std::size_t>(index)];
    for (const auto &[name, value] : change.members()) {
        const Json &old = entry[name];
        if ((old.isNumber() && value.isNumber()) || (old.isBool() && value.isBool()) || (old.isString() && value.isString())) entry.set(name, value);
    }
    return list;
}

struct Rule
{
    const char *member;
    const char *problem;
};

constexpr const char *kSwitches = "Processing switches must be true or false.";
constexpr std::array<Rule, 2> kFirstRules{{
    {"eqMode", "Invalid equalizer mode."},
    {"preampDb", "Preamp must be between -24 and 24 dB."},
}};
constexpr std::array<Rule, 16> kRules{{
    {"compressionEnabled", kSwitches},
    {"stereoEnabled", kSwitches},
    {"crossfeedEnabled", kSwitches},
    {"loudnessContourEnabled", kSwitches},
    {"normalizationEnabled", kSwitches},
    {"compressorThreshold", "Compressor threshold must be between -50 and 0 dB."},
    {"compressorRatio", "Compressor ratio must be between 1 and 20."},
    {"compressorKnee", "Compressor knee must be between 0 and 40 dB."},
    {"compressorAttack", "Compressor attack must be between 0.1 and 100 ms."},
    {"compressorRelease", "Compressor release must be between 10 and 1000 ms."},
    {"masterGain", "Master gain must be between -12 and 12 dB."},
    {"targetLufs", "Enter a finite loudness target in LUFS."},
    {"stereoWidth", "Stereo width must be between 0 and 2."},
    {"stereoMode", "Invalid stereo mode."},
    {"crossfeedPreset", "Invalid crossfeed preset."},
    {"chainOrder", "Processing chain order must contain every stage once."},
}};

std::optional<Failure> problem(std::string sentence)
{
    return failure("settings_invalid", std::move(sentence));
}

/** Every member of the accepted entry has the same value in the given one. */
bool isAccepted(const Json &given, const Json &accepted)
{
    return given.isObject() && std::ranges::all_of(accepted.members(), [&given](const auto &member) { return given[member.first] == member.second; });
}

} // namespace

AudioPreferences editableSettings(const Json &payload)
{
    // What a payload without a version has under these names is not meant.
    Json members = payload;
    if (!payload.contains("schemaVersion")) std::ranges::for_each(kSchemaMembers, [&members](std::string_view name) { members.remove(name); });
    return with({}, std::move(members));
}

AudioPreferences changedSettings(AudioPreferences settings, const Json &change)
{
    const std::string reset = change["reset"].string();
    if (reset == "all") settings = {};
    if (reset == "equalizer") {
        const AudioPreferences flat;
        settings.equalizerEnabled = true;
        settings.preampDb = flat.preampDb;
        settings.bands = flat.bands;
        settings.preset = flat.preset;
        settings.filters.clear();
    }
    settings = with(std::move(settings), change);
    if (const Preset *preset = presetOf(change["preset"].string())) {
        std::ranges::transform(preset->gains, settings.bands.begin(), [](int gain) { return EqualizerBand{.gain = static_cast<double>(gain)}; });
    }
    if (const Json &band = change["band"]; band.isObject()) {
        const Json bands = changedEntry(settings.toPayload()["bands"], band);
        settings = with(std::move(settings), Json::object({{"bands", bands}}));
        if (band["gain"].isNumber()) settings.preset = AudioPreferences().preset;
    }
    if (const Json &filter = change["filter"]; filter.isObject()) {
        const Json filters = changedEntry(settings.toPayload()["filters"], filter);
        settings = with(std::move(settings), Json::object({{"filters", filters}}));
    }
    if (change["addFilter"].boolean() && settings.filters.size() < AudioPreferences::kMostFilters) settings.filters.emplace_back();
    if (const auto index = change["removeFilter"].integer(-1); index >= 0 && index < std::ssize(settings.filters)) {
        settings.filters.erase(settings.filters.begin() + index);
    }
    if (const Json &move = change["moveStep"]; move.isObject()) {
        const auto from = move["index"].integer(-1);
        const auto to = from + move["by"].integer();
        const auto isPlace = [&settings](std::int64_t place) { return place >= 0 && place < std::ssize(settings.order); };
        if (isPlace(from) && isPlace(to)) std::swap(settings.order[static_cast<std::size_t>(from)], settings.order[static_cast<std::size_t>(to)]);
    }
    return settings;
}

std::optional<Failure> settingsProblem(const Json &settings)
{
    if (!settings.isObject()) return problem("Audio settings must be an object.");
    if (settings["schemaVersion"] != Json(1)) return problem("Unsupported audio settings version.");
    // A value that reading would change is out of its range.
    const Json accepted = AudioPreferences::fromPayload(settings).toPayload();
    const auto brokenRule = [&](const auto &rules) {
        return std::ranges::find_if(rules, [&](const Rule &rule) { return settings[rule.member] != accepted[rule.member]; });
    };
    if (const auto broken = brokenRule(kFirstRules); broken != kFirstRules.end()) return problem(broken->problem);

    const Json::Array &bands = settings["bands"].items();
    if (bands.size() != AudioPreferences().bands.size()) return problem("Exactly 10 graphic EQ bands are required.");
    for (std::size_t i = 0; i < bands.size(); ++i) {
        if (!isAccepted(bands[i], accepted["bands"].at(i))) return problem("Band " + std::to_string(i + 1) + " must use gain -12–12 dB and Q 0.1–10.");
    }
    const Json::Array &filters = settings["filters"].items();
    if (!settings["filters"].isArray() || filters.size() > AudioPreferences::kMostFilters) return problem("At most 15 parametric filters are supported.");
    for (std::size_t i = 0; i < filters.size(); ++i) {
        // Reading leaves an entry out that is no object, and the later ones would move up.
        if (!isAccepted(filters[i], accepted["filters"].at(i))) return problem("Filter " + std::to_string(i + 1) + " has an invalid type, frequency, gain or Q.");
    }
    if (!settings["enabled"].isBool()) return problem("EQ enabled must be true or false.");
    if (presetOf(settings["preset"].string()) == nullptr) return problem("Invalid EQ preset.");
    if (!isPicture(settings["visualizerMode"].string())) return problem("Invalid visualizer mode.");
    if (const auto broken = brokenRule(kRules); broken != kRules.end()) return problem(broken->problem);
    return std::nullopt;
}

std::optional<AudioPreferences> profileSettings(const Json &payload, const AudioPreferences &account)
{
    if (payload.isArray() && payload.empty()) return account;
    if (!payload.isObject()) return std::nullopt;
    if (payload.contains("schemaVersion")) {
        if (settingsProblem(payload)) return std::nullopt;
        return AudioPreferences::fromPayload(payload);
    }
    const Json known = AudioPreferences().toPayload();
    const bool readable = std::ranges::all_of(payload.members(), [&known](const auto &member) {
        return known.contains(member.first) && !std::ranges::contains(kSchemaMembers, member.first);
    });
    if (!readable) return std::nullopt;
    return with(account, payload);
}

} // namespace baander::client
