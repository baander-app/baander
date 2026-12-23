#include "baander/client/media/music_preferences.h"

#include <algorithm>
#include <cmath>
#include <limits>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

constexpr double kAny = std::numeric_limits<double>::max();

template<class Value, std::size_t count>
using Names = std::array<std::pair<Value, std::string_view>, count>;

constexpr Names<EqualizerMode, 2> kModes{{{EqualizerMode::Graphic, "graphic"}, {EqualizerMode::Parametric, "parametric"}}};
constexpr Names<FilterShape, 3> kShapes{
    {{FilterShape::Peaking, "peaking"}, {FilterShape::LowShelf, "lowshelf"}, {FilterShape::HighShelf, "highshelf"}}};
constexpr Names<StereoMode, 3> kStereoModes{{{StereoMode::Normal, "normal"}, {StereoMode::Mid, "mid"}, {StereoMode::Side, "side"}}};
constexpr Names<CrossfeedLevel, 3> kCrossfeedLevels{
    {{CrossfeedLevel::Light, "light"}, {CrossfeedLevel::Normal, "normal"}, {CrossfeedLevel::Heavy, "heavy"}}};
constexpr Names<SoundStep, 6> kSteps{{{SoundStep::Equalizer, "eq"},
                                      {SoundStep::Compressor, "compressor"},
                                      {SoundStep::Stereo, "stereo"},
                                      {SoundStep::Crossfeed, "crossfeed"},
                                      {SoundStep::LoudnessContour, "loudness"},
                                      {SoundStep::MasterGain, "masterGain"}}};

template<class Value, std::size_t count>
std::string_view nameOf(const Names<Value, count> &names, Value value)
{
    return std::ranges::find(names, value, &std::pair<Value, std::string_view>::first)->second;
}

void read(const Json &json, bool &target)
{
    target = json.boolean(target);
}

void read(const Json &json, double &target, double low, double high)
{
    const double number = json.number(target);
    if (std::isfinite(number)) target = std::clamp(number, low, high);
}

/** False when the text is none of the names. */
template<class Value, std::size_t count>
bool read(const Json &json, Value &target, const Names<Value, count> &names)
{
    const auto found = std::ranges::find(names, json.string(), &std::pair<Value, std::string_view>::second);
    if (found == names.end()) return false;
    target = found->first;
    return true;
}

std::vector<EqualizerFilter> filtersFrom(const Json &json)
{
    std::vector<EqualizerFilter> filters;
    for (const Json &entry : json.items()) {
        if (!entry.isObject() || filters.size() == AudioPreferences::kMostFilters) continue;
        EqualizerFilter filter;
        read(entry["enabled"], filter.enabled);
        read(entry["type"], filter.shape, kShapes);
        read(entry["frequency"], filter.frequency, 20, 20'000);
        read(entry["gain"], filter.gain, -24, 24);
        read(entry["q"], filter.q, 0.1, 20);
        filters.push_back(filter);
    }
    return filters;
}

EqualizerBand bandFrom(const Json &json)
{
    EqualizerBand band;
    // The first payloads had the gain alone.
    read(json.isObject() ? json["gain"] : json, band.gain, -12, 12);
    read(json["q"], band.q, 0.1, 10);
    return band;
}

} // namespace

AudioPreferences AudioPreferences::fromPayload(const Json &payload)
{
    return fromPayload(payload, {});
}

AudioPreferences AudioPreferences::fromPayload(const Json &payload, AudioPreferences preferences)
{
    read(payload["enabled"], preferences.equalizerEnabled);
    if (payload.contains("schemaVersion")) {
        read(payload["eqMode"], preferences.equalizerMode, kModes);
        read(payload["preampDb"], preferences.preampDb, -24, 24);
        if (payload.contains("filters")) preferences.filters = filtersFrom(payload["filters"]);
    }
    const Json::Array &bands = payload["bands"].items();
    if (bands.size() >= preferences.bands.size()) {
        std::transform(bands.begin(), bands.begin() + std::ssize(preferences.bands), preferences.bands.begin(), bandFrom);
    }
    preferences.preset = payload["preset"].string(preferences.preset);
    preferences.visualizerMode = payload["visualizerMode"].string(preferences.visualizerMode);

    read(payload["compressionEnabled"], preferences.compressionEnabled);
    read(payload["compressorThreshold"], preferences.compressorThreshold, -50, 0);
    read(payload["compressorRatio"], preferences.compressorRatio, 1, 20);
    read(payload["compressorKnee"], preferences.compressorKnee, 0, 40);
    read(payload["compressorAttack"], preferences.compressorAttack, 0.1, 100);
    read(payload["compressorRelease"], preferences.compressorRelease, 10, 1000);
    read(payload["masterGain"], preferences.masterGain, -12, 12);
    read(payload["normalizationEnabled"], preferences.normalizationEnabled);
    read(payload["targetLufs"], preferences.targetLufs, -kAny, kAny);
    read(payload["stereoEnabled"], preferences.stereoEnabled);
    read(payload["stereoWidth"], preferences.stereoWidth, 0, 2);
    read(payload["stereoMode"], preferences.stereoMode, kStereoModes);
    read(payload["crossfeedEnabled"], preferences.crossfeedEnabled);
    read(payload["crossfeedPreset"], preferences.crossfeedLevel, kCrossfeedLevels);
    read(payload["loudnessContourEnabled"], preferences.loudnessContourEnabled);

    // An order that lacks a step or names one twice is none.
    const Json::Array &names = payload["chainOrder"].items();
    std::vector<SoundStep> order;
    for (const Json &name : names) {
        if (SoundStep step{}; read(name, step, kSteps)) order.push_back(step);
    }
    if (names.size() == order.size() && std::ranges::is_permutation(order, preferences.order)) {
        std::ranges::copy(order, preferences.order.begin());
    }
    return preferences;
}

Json AudioPreferences::toPayload() const
{
    Json filterList = Json::array();
    for (const EqualizerFilter &filter : filters) {
        filterList.append(Json::object({{"enabled", filter.enabled},
                                        {"type", nameOf(kShapes, filter.shape)},
                                        {"frequency", filter.frequency},
                                        {"gain", filter.gain},
                                        {"q", filter.q}}));
    }
    Json bandList = Json::array();
    for (const EqualizerBand &band : bands) bandList.append(Json::object({{"gain", band.gain}, {"q", band.q}}));
    Json chainOrder = Json::array();
    for (const SoundStep step : order) chainOrder.append(nameOf(kSteps, step));
    return Json::object({
        {"schemaVersion", 1},
        {"enabled", equalizerEnabled},
        {"eqMode", nameOf(kModes, equalizerMode)},
        {"preampDb", preampDb},
        {"bands", bandList},
        {"filters", filterList},
        {"preset", preset},
        {"visualizerMode", visualizerMode},
        {"compressionEnabled", compressionEnabled},
        {"compressorThreshold", compressorThreshold},
        {"compressorRatio", compressorRatio},
        {"compressorKnee", compressorKnee},
        {"compressorAttack", compressorAttack},
        {"compressorRelease", compressorRelease},
        {"masterGain", masterGain},
        {"normalizationEnabled", normalizationEnabled},
        {"targetLufs", targetLufs},
        {"stereoEnabled", stereoEnabled},
        {"stereoWidth", stereoWidth},
        {"stereoMode", nameOf(kStereoModes, stereoMode)},
        {"crossfeedEnabled", crossfeedEnabled},
        {"crossfeedPreset", nameOf(kCrossfeedLevels, crossfeedLevel)},
        {"loudnessContourEnabled", loudnessContourEnabled},
        {"chainOrder", chainOrder},
    });
}

PlayerPreferences PlayerPreferences::fromPayload(const Json &payload)
{
    PlayerPreferences preferences;
    read(payload["crossfadeEnabled"], preferences.crossfadeEnabled);
    read(payload["crossfadeDuration"], preferences.crossfadeDuration, 0, 12);
    read(payload["volume"], preferences.volume, 0, 1);
    read(payload["muted"], preferences.muted);
    read(payload["replayGainEnabled"], preferences.replayGainEnabled);
    preferences.repeat = repeatModeFromName(payload["repeat"].string());
    read(payload["shuffle"], preferences.shuffle);
    return preferences;
}

Json PlayerPreferences::toPayload() const
{
    return Json::object({
        {"shuffle", shuffle},
        {"repeat", repeatModeName(repeat)},
        {"volume", volume},
        {"muted", muted},
        {"crossfadeEnabled", crossfadeEnabled},
        {"crossfadeDuration", crossfadeDuration},
    });
}

} // namespace baander::client
