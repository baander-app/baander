#include "baander/client/downloads/download_form.h"

#include "baander/client/base/text.h"
#include "baander/client/downloads/download_text.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <cmath>
#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr double kMegabit = 1e6;
constexpr double kGigabyte = 1024.0 * 1024 * 1024;
/** Every integer up to this one has its own double. */
constexpr double kLargest = 9'007'199'254'740'992;

/** The first entry whose member has this value, or null. */
Json entryWith(const Json &list, const char *member, const Json &value)
{
    const auto found = std::ranges::find(list.items(), value, [member](const Json &entry) -> const Json & { return entry[member]; });
    return found == list.items().end() ? Json() : *found;
}

Json firstAvailable(const Json &list)
{
    return entryWith(list, "available", true);
}

bool isAvailable(const Json &entry)
{
    return entry["available"].boolean();
}

std::string reasonOf(const Json &entry)
{
    return downloadReason(entry["reason"].string("server_cannot_encode"));
}

/** `2.5`, without a fraction for a whole number. */
std::string numberText(double value)
{
    return Json(value).dump();
}

/** What a person has typed. A decimal comma is what several keyboards type. */
double numberOf(const std::string &typed)
{
    std::string text(trimmed(typed));
    if (const auto comma = text.find(','); comma != std::string::npos) text[comma] = '.';
    // JSON has no leading zeros and no bare points.
    text.erase(0, text.find_first_not_of('0'));
    if (text.empty() || text.front() == '.') text.insert(0, 1, '0');
    if (text.back() == '.') text += '0';
    return Json::parse(text).value_or(Json()).number();
}

/** One track per language, its default one first; without a match the title's default track. */
Json streamsFor(const Json &choices, const Json &languages)
{
    const Json &tracks = choices["audioTracks"];
    Json streams = Json::array();
    for (const Json &language : languages.items()) {
        const Json *chosen = nullptr;
        for (const Json &track : tracks.items()) {
            if (track["language"] != language) continue;
            if (chosen == nullptr || (track["default"].boolean() && !(*chosen)["default"].boolean())) chosen = &track;
        }
        if (chosen != nullptr) streams.append((*chosen)["streamIndex"]);
    }
    if (!streams.empty() || tracks.empty()) return streams;
    const Json preferred = entryWith(tracks, "default", true);
    return streams.append(preferred.isNull() ? tracks.at(0)["streamIndex"] : preferred["streamIndex"]);
}

/** The resolution at or below a preset's that the source and the member's limit allow. */
std::string atCeiling(const Json &choices, const std::string &wanted)
{
    std::vector<const Json *> fitting;
    const Json *source = nullptr;
    bool found = false;
    bool aboveSource = false;
    // The server names them from the smallest on, after the source.
    for (const Json &entry : choices["resolutions"].items()) {
        const std::string id = entry["id"].string();
        if (id == "source") {
            source = &entry;
        } else if (!found) {
            fitting.insert(fitting.begin(), &entry);
            found = id == wanted;
            aboveSource = found && entry["reason"].string() == "above_source";
        }
    }
    if ((!found || aboveSource) && source != nullptr) fitting.insert(fitting.begin(), source);
    const auto allowed = std::ranges::find_if(fitting, [](const Json *entry) {
        const std::string reason = (*entry)["reason"].string();
        return reason != "above_source" && reason != "user_cap";
    });
    return allowed == fitting.end() ? wanted : (**allowed)["id"].string();
}

Json codecOf(const Json &choices, const Json &form)
{
    return entryWith(choices["codecs"], "codec", form["videoCodec"]);
}

/** The codec's rates for the chosen picture. */
const Json &rateModesOf(const Json &codec, const Json &form)
{
    return form["keepHdr"].boolean() ? codec["hdr"]["rateModes"] : codec["rateModes"];
}

/** The chosen rate mode, or the first one that the codec and the picture allow. */
std::string rateModeOf(const Json &rateModes, const Json &form)
{
    const Json chosen = entryWith(rateModes, "mode", form["rateMode"]);
    const Json allowed = firstAvailable(rateModes);
    return isAvailable(chosen) || allowed.isNull() ? form["rateMode"].string() : allowed["mode"].string();
}

std::int64_t rateValueOf(std::string_view rateMode, const Json &form)
{
    if (rateMode == "quality") return form["qualityLevel"].integer();
    const double value = rateMode == "bitrate" ? numberOf(form["bitrateText"].string()) * kMegabit : numberOf(form["sizeText"].string()) * kGigabyte;
    return std::llround(std::clamp(value, 0.0, kLargest));
}

/** `hint`, or the server's reason when it offers none of these. */
std::string unavailable(const Json &entries, const char *hint)
{
    return entries.empty() || !firstAvailable(entries).isNull() ? hint : reasonOf(entries.at(0)) + '.';
}

/** Why the selection cannot be sent yet. */
std::string problemOf(const Json &choices, const Json &form, const Json &rateModes, std::int64_t rateValue)
{
    if (form["original"].boolean()) return {};
    if (!isAvailable(entryWith(choices["resolutions"], "id", form["resolution"]))) {
        return unavailable(choices["resolutions"], "Choose another resolution.");
    }
    const Json codec = codecOf(choices, form);
    if (!isAvailable(form["keepHdr"].boolean() ? codec["hdr"] : codec)) return unavailable(choices["codecs"], "Choose another video codec.");
    if (firstAvailable(rateModes).isNull()) return unavailable(rateModes, "Choose another video codec.");
    if (rateValue < 1) return "Enter a number above 0.";
    if (!choices["audioTracks"].empty() && form["audioStreams"].empty()) return "Choose at least one audio track.";
    return {};
}

Json selectionOf(const Json &form, const std::string &rateMode, std::int64_t rateValue)
{
    Json::Array streams = form["audioStreams"].items();
    std::ranges::sort(streams, {}, [](const Json &stream) { return stream.integer(); });
    return Json::object({
        {"original", false},
        {"resolution", form["resolution"]},
        {"videoCodec", form["videoCodec"]},
        {"rateMode", rateMode},
        {"rateValue", rateValue},
        {"audioStreams", std::move(streams)},
        {"keepHdr", form["keepHdr"].boolean()},
    });
}

/** A preset is for every video, so it names languages and not tracks. */
Json presetChoicesOf(const Json &choices, const Json &form, const Json &selection)
{
    Json::Array languages;
    for (const Json &stream : selection["audioStreams"].items()) {
        const Json language = entryWith(choices["audioTracks"], "streamIndex", stream)["language"];
        if (language.maybeString() && std::ranges::find(languages, language) == languages.end()) languages.push_back(language);
    }
    Json preset = selection;
    preset.remove("original");
    preset.remove("audioStreams");
    return preset.set("audioLanguages", std::move(languages))
        .set("subtitleLanguage", entryWith(choices["subtitleTracks"], "key", form["subtitleKey"])["language"])
        .set("burnInSubtitles", form["burnIn"].boolean());
}

/** The options of a choice, and `<name>Notes` with a line for each reason why some of them are refused. */
void describeOptions(Json &form, const std::string &name, const Json &entries, const char *value,
                     const std::function<std::string(const Json &entry)> &label, const std::function<std::string(const Json &entry)> &shortLabel)
{
    Json options = Json::array();
    std::vector<std::pair<std::string, std::string>> refused;
    for (const Json &entry : entries.items()) {
        options.append(Json::object({{"value", entry[value]}, {"label", label(entry)}, {"available", isAvailable(entry)}}));
        if (isAvailable(entry)) continue;
        const std::string reason = reasonOf(entry);
        const auto line = std::ranges::find(refused, reason, [](const auto &known) { return known.first; });
        if (line == refused.end()) refused.emplace_back(reason, shortLabel(entry));
        else line->second += ", " + shortLabel(entry);
    }
    Json notes = Json::array();
    for (const auto &[reason, labels] : refused) notes.append(labels + ": " + reason);
    form.set(name, std::move(options)).set(name + "Notes", std::move(notes));
}

std::string resolutionText(const Json &entry)
{
    const std::string id = entry["id"].string();
    return id == "source" ? "Source" : id;
}

std::string resolutionWithFrame(const Json &entry)
{
    return resolutionText(entry) + " (" + std::to_string(entry["width"].integer()) + " × " + std::to_string(entry["height"].integer()) + ')';
}

std::string rateModeText(const Json &entry)
{
    const std::string mode = entry["mode"].string();
    if (mode == "quality") return "Quality";
    if (mode == "bitrate") return "Average bitrate";
    return mode == "size" ? "Target size" : mode;
}

std::string audioTrackText(const Json &track)
{
    const std::string title = track["title"].string();
    const std::string language = track["language"].string();
    const auto channels = track["channels"].integer();
    return dotted({
        !title.empty() ? title : !language.empty() ? language : "Track " + std::to_string(track["streamIndex"].integer() + 1),
        title.empty() ? "" : language,
        track["codec"].maybeString().transform([](const std::string &codec) { return codecText(codec); }).value_or("unknown codec"),
        channels > 0 ? countText(channels, "channel", "channels") : "",
        track["action"].string() == "copy" ? "copied" : "converted to AAC",
        track["default"].boolean() ? "default" : "",
    });
}

std::string subtitleTrackText(const Json &track)
{
    return dotted({
        track["language"].string().empty() ? track["key"].string() : track["language"].string(),
        track["title"].string(),
        track["delivery"].string() == "burn_in" ? "burn in only" : "",
        track["default"].boolean() ? "default" : "",
    });
}

Json option(std::string value, std::string label)
{
    return Json::object({{"value", std::move(value)}, {"label", std::move(label)}, {"available", true}});
}

} // namespace

Json newDownloadForm(const Json &choices)
{
    const Json &resolutions = choices["resolutions"];
    std::string resolution = resolutions.at(0)["id"].string();
    for (const Json &entry : resolutions.items()) {
        if (isAvailable(entry)) resolution = entry["id"].string();
    }
    for (const char *preferred : {"source", "1080p"}) {
        if (isAvailable(entryWith(resolutions, "id", preferred))) resolution = preferred;
    }
    const Json &codecs = choices["codecs"];
    const Json available = firstAvailable(codecs);
    return Json::object({
        {"original", false},
        {"resolution", resolution},
        {"videoCodec", (available.isNull() ? codecs.at(0) : available)["codec"].string()},
        {"rateMode", "quality"},
        {"qualityLevel", 3},
        {"bitrateText", "8"},
        {"sizeText", "2"},
        {"keepHdr", false},
        {"audioStreams", streamsFor(choices, {})},
        {"subtitleKey", ""},
        {"burnIn", false},
        {"presetId", ""},
    });
}

Json changedDownloadForm(const Json &choices, Json form, const Json &change)
{
    form.set("presetId", "");
    if (change.contains("videoCodec")) form.set("keepHdr", false);
    for (const auto &[name, value] : change.members()) form.set(name, value);
    if (change.contains("subtitleKey")) {
        const Json subtitle = entryWith(choices["subtitleTracks"], "key", form["subtitleKey"]);
        form.set("burnIn", !subtitle.isNull() && (form["burnIn"].boolean() || subtitle["delivery"].string() == "burn_in"));
    }
    return form;
}

Json presetDownloadForm(const Json &choices, Json form, const Json &preset)
{
    const Json &wanted = preset["choices"];
    const std::string rateMode = wanted["rateMode"].string();
    const Json subtitle = entryWith(choices["subtitleTracks"], "language", wanted["subtitleLanguage"]);
    form.set("original", false)
        .set("resolution", atCeiling(choices, wanted["resolution"].string()))
        .set("videoCodec", wanted["videoCodec"])
        .set("rateMode", rateMode)
        .set("audioStreams", streamsFor(choices, wanted["audioLanguages"]))
        .set("subtitleKey", wanted["subtitleLanguage"].isNull() ? std::string() : subtitle["key"].string())
        .set("burnIn", wanted["burnInSubtitles"].boolean())
        .set("presetId", preset["id"]);
    if (rateMode == "quality") form.set("qualityLevel", wanted["rateValue"]);
    else if (rateMode == "bitrate") form.set("bitrateText", numberText(wanted["rateValue"].number() / kMegabit));
    else form.set("sizeText", numberText(wanted["rateValue"].number() / kGigabyte));
    form.set("keepHdr", wanted["keepHdr"].boolean() && isAvailable(codecOf(choices, form)["hdr"]));
    return form;
}

Json describeDownloadForm(const Json &choices, const Json &form)
{
    const Json codec = codecOf(choices, form);
    const Json &rateModes = rateModesOf(codec, form);
    const std::string rateMode = rateModeOf(rateModes, form);
    const std::int64_t rateValue = rateValueOf(rateMode, form);
    const Json &original = choices["original"];
    const bool wantsOriginal = form["original"].boolean();

    Json described = Json::object({
        {"form", form},
        {"rateMode", rateMode},
        {"originalAvailable", isAvailable(original)},
        {"originalNote", isAvailable(original) ? "The source file untouched, with all of its tracks." : reasonOf(original)},
        {"hdrAvailable", isAvailable(codec["hdr"])},
        {"qualityLevels", Json::array({option("1", "1 — lowest"), option("2", "2 — low"), option("3", "3 — standard"), option("4", "4 — high"),
                                       option("5", "5 — highest")})},
    });
    std::string hdrNote;
    if (!codec.isNull() && !isAvailable(codec["hdr"])) {
        hdrNote = codec["hdr"]["reason"].string() == "above_source" ? "The source has no HDR" : reasonOf(codec["hdr"]);
    }
    described.set("hdrNote", std::move(hdrNote));
    describeOptions(described, "resolutions", choices["resolutions"], "id", resolutionWithFrame, resolutionText);
    const auto codecLabel = [](const Json &entry) { return codecText(entry["codec"].string()); };
    describeOptions(described, "codecs", choices["codecs"], "codec", codecLabel, codecLabel);
    describeOptions(described, "rateModes", rateModes, "mode", rateModeText, rateModeText);

    Json audioTracks = Json::array();
    for (const Json &track : choices["audioTracks"].items()) {
        audioTracks.append(Json::object({{"streamIndex", track["streamIndex"]}, {"label", audioTrackText(track)}}));
    }
    Json subtitles = Json::array();
    if (!choices["subtitleTracks"].empty()) subtitles.append(option("", "None"));
    for (const Json &track : choices["subtitleTracks"].items()) subtitles.append(option(track["key"].string(), subtitleTrackText(track)));
    described.set("audioTracks", std::move(audioTracks)).set("subtitles", std::move(subtitles));

    std::string problem = problemOf(choices, form, rateModes, rateValue);
    Json selection;
    Json presetChoices;
    if (wantsOriginal) {
        if (isAvailable(original)) selection = Json::object({{"original", true}});
    } else if (problem.empty()) {
        selection = selectionOf(form, rateMode, rateValue);
        presetChoices = presetChoicesOf(choices, form, selection);
    }
    return described.set("problem", std::move(problem)).set("selection", std::move(selection)).set("presetChoices", std::move(presetChoices));
}

} // namespace baander::client
