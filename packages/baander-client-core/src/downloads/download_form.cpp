#include "baander/client/downloads/download_form.h"

#include "baander/client/base/text.h"
#include "baander/client/downloads/download_text.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/media/language.h"

#include <algorithm>
#include <array>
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
/** What the server takes at most. */
constexpr std::int64_t kHighestBitrate = 1'000'000'000;
constexpr std::int64_t kLargestFile = 1'099'511'627'776;

struct Tier
{
    std::string_view id;
    std::int64_t pixels;
};

/** The server's ladder, the smallest frame first. */
constexpr auto kTiers = std::to_array<Tier>({
    {"360p", 640 * 360}, {"480p", 854 * 480}, {"720p", 1280 * 720}, {"1080p", 1920 * 1080}, {"1440p", 2560 * 1440},
    {"4K", 3840 * 2160}, {"6K", 6144 * 3456}, {"8K", 7680 * 4320}, {"10K", 10240 * 5760}, {"12K", 12288 * 6912},
});
/** The margin that the server leaves above a tier: 4096 × 2304 still counts as 4K. */
constexpr std::int64_t kMargin = 4096 * 2304;
constexpr std::int64_t kMarginOf = 3840 * 2160;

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

/** A language tag in the form in which two of them are compared, the region kept. A track without one is `und`. */
std::string languageKey(const Json &tag)
{
    std::string text = lowered(trimmed(tag.string()));
    std::ranges::replace(text, '_', '-');
    const std::string_view known = languageOf(text);
    if (!known.empty()) return std::string(known) + text.substr(std::min(text.find('-'), text.size()));
    return text.empty() ? "und" : text;
}

/** The first track of the language for which `rank` gives the lowest number. */
const Json *trackIn(const std::vector<const Json *> &tracks, const Json &language, const std::function<int(const Json &track)> &rank)
{
    const Json *best = nullptr;
    for (const Json *track : tracks) {
        if (languageKey((*track)["language"]) != languageKey(language)) continue;
        if (best == nullptr || rank(*track) < rank(*best)) best = track;
    }
    return best;
}

int defaultFirst(const Json &track)
{
    return track["default"].boolean() ? 0 : 1;
}

/** One track per language, in their order; without a match the title's default track. */
Json streamsFor(const Json &choices, const Json &languages)
{
    const Json &tracks = choices["audioTracks"];
    std::vector<const Json *> remaining;
    for (const Json &track : tracks.items()) remaining.push_back(&track);
    Json streams = Json::array();
    for (const Json &language : languages.items()) {
        const Json *chosen = trackIn(remaining, language, defaultFirst);
        if (chosen == nullptr) continue;
        streams.append((*chosen)["streamIndex"]);
        std::erase(remaining, chosen);
    }
    if (!streams.empty() || tracks.empty()) return streams;
    const Json preferred = entryWith(tracks, "default", true);
    return streams.append(preferred.isNull() ? tracks.at(0)["streamIndex"] : preferred["streamIndex"]);
}

bool isText(const Json &subtitle)
{
    return subtitle["delivery"].string() == "soft";
}

/** The key of the subtitle track in a language, or nothing. One that is burned in can be an image track. */
std::string subtitleFor(const Json &choices, const Json &language, bool burnedIn)
{
    if (language.isNull()) return {};
    std::vector<const Json *> tracks;
    for (const Json &track : choices["subtitleTracks"].items()) {
        if (burnedIn || isText(track)) tracks.push_back(&track);
    }
    const Json *chosen = trackIn(tracks, language, [](const Json &track) {
        const bool isPartOrDescription = track["forced"].boolean() || track["sdh"].boolean();
        return (isPartOrDescription ? 2 : 0) + defaultFirst(track);
    });
    return chosen == nullptr ? std::string() : (*chosen)["key"].string();
}

/** The place in kTiers, behind the last one for `source` and an unknown tier. */
std::size_t placeOf(std::string_view tier)
{
    return static_cast<std::size_t>(std::ranges::find(kTiers, tier, &Tier::id) - kTiers.begin());
}

/** The place of the smallest tier that covers the frame, or of the largest one. */
std::size_t placeOfFrame(const Json &frame)
{
    const std::int64_t pixels = frame["width"].integer() * frame["height"].integer();
    const auto covers = [pixels](const Tier &tier) { return tier.pixels * kMargin >= pixels * kMarginOf; };
    return std::min(static_cast<std::size_t>(std::ranges::find_if(kTiers, covers) - kTiers.begin()), kTiers.size() - 1);
}

/** The source's own frame, under the name of the tier that has the same one. */
std::string sourceFrame(const Json &resolutions, const Json &source)
{
    const auto same = std::ranges::find_if(resolutions.items(), [&source](const Json &entry) {
        return entry["id"] != source["id"] && entry["width"] == source["width"] && entry["height"] == source["height"];
    });
    return (same == resolutions.items().end() ? source : *same)["id"].string();
}

/**
 * The resolution that the server takes for a preset's, which is a ceiling: a source that is not larger keeps
 * its own frame. One above the source or the member's limit gives way to the next smaller tier.
 */
std::string atCeiling(const Json &choices, const std::string &wanted)
{
    const Json &resolutions = choices["resolutions"];
    const Json source = entryWith(resolutions, "id", "source");
    const std::size_t ceiling = placeOf(wanted);
    std::vector<std::string> candidates;
    if (wanted == "source") candidates.push_back(wanted);
    else if (!source.isNull() && placeOfFrame(source) <= ceiling) candidates.push_back(sourceFrame(resolutions, source));
    for (std::size_t place = std::min(ceiling + 1, kTiers.size()); place > 0; --place) candidates.emplace_back(kTiers[place - 1].id);
    for (const std::string &id : candidates) {
        const Json entry = entryWith(resolutions, "id", id);
        const std::string reason = entry["reason"].string();
        if (!entry.isNull() && reason != "above_source" && reason != "user_cap") return id;
    }
    return wanted;
}

/** The chosen ones of these tracks, the title's default one first: a player begins with the first track of a file. */
Json inFileOrder(const Json &tracks, const char *member, const Json &chosen)
{
    Json ordered = Json::array();
    for (const bool isDefault : {true, false}) {
        for (const Json &track : tracks.items()) {
            if (track["default"].boolean() == isDefault && std::ranges::contains(chosen.items(), track[member])) ordered.append(track[member]);
        }
    }
    return ordered;
}

Json without(const Json &values, const std::function<bool(const Json &value)> &isUnwanted)
{
    Json::Array kept = values.items();
    std::erase_if(kept, isUnwanted);
    return kept;
}

/** Choices that were read again may no longer have a track of the form. */
Json withOfferedTracks(const Json &choices, Json form)
{
    const Json &subtitles = choices["subtitleTracks"];
    form.set("audioStreams", without(form["audioStreams"], [&](const Json &stream) {
        return entryWith(choices["audioTracks"], "streamIndex", stream).isNull();
    }));
    form.set("subtitles", without(form["subtitles"], [&](const Json &key) { return !isText(entryWith(subtitles, "key", key)); }));
    if (entryWith(subtitles, "key", form["burnInSubtitle"]).isNull()) form.set("burnInSubtitle", "");
    return form;
}

Json codecOf(const Json &choices, const Json &form)
{
    return entryWith(choices["codecs"], "codec", form["videoCodec"]);
}

const Json &rateModesOf(const Json &codec, const Json &form)
{
    return form["keepHdr"].boolean() ? codec["hdr"]["rateModes"] : codec["rateModes"];
}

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

std::string problemOf(const Json &choices, const Json &form, const Json &rateModes, std::string_view rateMode, std::int64_t rateValue)
{
    if (form["original"].boolean()) return {};
    if (!isAvailable(entryWith(choices["resolutions"], "id", form["resolution"]))) {
        return unavailable(choices["resolutions"], "Choose another resolution.");
    }
    const Json codec = codecOf(choices, form);
    if (!isAvailable(codec)) return unavailable(choices["codecs"], "Choose another video codec.");
    if (form["keepHdr"].boolean() && !isAvailable(codec["hdr"])) return "Turn off HDR or choose another video codec.";
    if (firstAvailable(rateModes).isNull()) return unavailable(rateModes, "Choose another video codec.");
    if (rateValue < 1) return "Enter a number above 0.";
    if (rateMode == "bitrate" && rateValue > kHighestBitrate) return "Enter a bitrate of at most 1000 Mbps.";
    if (rateMode == "size" && rateValue > kLargestFile) return "Enter a size of at most 1024 GB.";
    if (!choices["audioTracks"].empty() && form["audioStreams"].empty()) return "Choose at least one audio track.";
    return {};
}

Json selectionOf(const Json &form, const std::string &rateMode, std::int64_t rateValue)
{
    const std::string burnedIn = form["burnInSubtitle"].string();
    return Json::object({
        {"original", false},
        {"resolution", form["resolution"]},
        {"videoCodec", form["videoCodec"]},
        {"rateMode", rateMode},
        {"rateValue", rateValue},
        {"audioStreams", form["audioStreams"]},
        {"subtitles", form["subtitles"]},
        {"burnInSubtitle", burnedIn.empty() ? Json() : Json(burnedIn)},
        {"keepHdr", form["keepHdr"].boolean()},
    });
}

/** A preset is for every video, so it names languages and not tracks. */
Json presetChoicesOf(const Json &choices, const Json &selection)
{
    Json::Array languages;
    for (const Json &stream : selection["audioStreams"].items()) {
        const Json language = entryWith(choices["audioTracks"], "streamIndex", stream)["language"];
        if (language.maybeString() && !std::ranges::contains(languages, languageKey(language), languageKey)) languages.push_back(language);
    }
    const bool burnsIn = !selection["burnInSubtitle"].isNull();
    const Json &subtitle = burnsIn ? selection["burnInSubtitle"] : selection["subtitles"].at(0);
    Json preset = selection;
    for (const char *track : {"original", "audioStreams", "subtitles", "burnInSubtitle"}) preset.remove(track);
    return preset.set("audioLanguages", std::move(languages))
        .set("subtitleLanguage", entryWith(choices["subtitleTracks"], "key", subtitle)["language"])
        .set("burnInSubtitles", burnsIn);
}

/** A line for each reason of the refused entries. */
Json refusals(const Json &entries, const std::function<std::string(const Json &entry)> &label)
{
    std::vector<std::pair<std::string, std::string>> refused;
    for (const Json &entry : entries.items()) {
        if (isAvailable(entry)) continue;
        const std::string reason = reasonOf(entry);
        const auto line = std::ranges::find(refused, reason, [](const auto &known) { return known.first; });
        if (line == refused.end()) refused.emplace_back(reason, label(entry));
        else line->second += ", " + label(entry);
    }
    Json notes = Json::array();
    for (const auto &[reason, labels] : refused) notes.append(labels + ": " + reason);
    return notes;
}

/** The options of a choice, and `<name>Notes` with the refusals. */
void describeOptions(Json &form, const std::string &name, const Json &entries, const char *value,
                     const std::function<std::string(const Json &entry)> &label, const std::function<std::string(const Json &entry)> &shortLabel)
{
    Json options = Json::array();
    for (const Json &entry : entries.items()) {
        options.append(Json::object({{"value", entry[value]}, {"label", label(entry)}, {"available", isAvailable(entry)}}));
    }
    form.set(name, std::move(options)).set(name + "Notes", refusals(entries, shortLabel));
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
        track["forced"].boolean() ? "forced" : "",
        track["sdh"].boolean() ? "SDH" : "",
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
        {"subtitles", Json::array()},
        {"burnInSubtitle", ""},
        {"presetId", ""},
    });
}

Json changedDownloadForm(const Json &choices, Json form, const Json &change)
{
    form.set("presetId", "");
    if (change.contains("videoCodec")) form.set("keepHdr", false);
    for (const auto &[name, value] : change.members()) form.set(name, value);
    if (change.contains("audioStreams")) form.set("audioStreams", inFileOrder(choices["audioTracks"], "streamIndex", form["audioStreams"]));
    if (change.contains("subtitles")) {
        form.set("subtitles", inFileOrder(choices["subtitleTracks"], "key", form["subtitles"]));
        if (std::ranges::contains(form["subtitles"].items(), form["burnInSubtitle"])) form.set("burnInSubtitle", "");
    }
    // The file carries a track or has it in the picture, not both.
    form.set("subtitles", without(form["subtitles"], [&form](const Json &key) { return key == form["burnInSubtitle"]; }));
    return form;
}

Json presetDownloadForm(const Json &choices, Json form, const Json &preset)
{
    const Json &wanted = preset["choices"];
    const std::string rateMode = wanted["rateMode"].string();
    const bool burnsIn = wanted["burnInSubtitles"].boolean();
    const std::string subtitle = subtitleFor(choices, wanted["subtitleLanguage"], burnsIn);
    form.set("original", false)
        .set("resolution", atCeiling(choices, wanted["resolution"].string()))
        .set("videoCodec", wanted["videoCodec"])
        .set("rateMode", rateMode)
        .set("audioStreams", streamsFor(choices, wanted["audioLanguages"]))
        .set("subtitles", burnsIn || subtitle.empty() ? Json::array() : Json::array({subtitle}))
        .set("burnInSubtitle", burnsIn ? subtitle : std::string())
        .set("presetId", preset["id"]);
    if (rateMode == "quality") form.set("qualityLevel", wanted["rateValue"]);
    else if (rateMode == "bitrate") form.set("bitrateText", numberText(wanted["rateValue"].number() / kMegabit));
    else form.set("sizeText", numberText(wanted["rateValue"].number() / kGigabyte));
    form.set("keepHdr", wanted["keepHdr"].boolean() && codecOf(choices, form)["hdr"]["reason"].string() != "above_source");
    return form;
}

Json describeDownloadForm(const Json &choices, const Json &filled)
{
    const Json form = withOfferedTracks(choices, filled);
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
        // What the server refuses can still be taken back.
        {"hdrAvailable", isAvailable(codec["hdr"]) || form["keepHdr"].boolean()},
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
    Json subtitleTracks = Json::array();
    Json burnInTracks = Json::array();
    Json::Array images;
    if (!choices["subtitleTracks"].empty()) burnInTracks.append(option("", "None"));
    for (const Json &track : choices["subtitleTracks"].items()) {
        burnInTracks.append(option(track["key"].string(), subtitleTrackText(track)));
        if (isText(track)) subtitleTracks.append(Json::object({{"key", track["key"]}, {"label", subtitleTrackText(track)}}));
        else images.push_back(track);
    }
    described.set("audioTracks", std::move(audioTracks)).set("subtitleTracks", std::move(subtitleTracks)).set("burnInTracks", std::move(burnInTracks));
    described.set("subtitleTracksNotes", refusals(images, subtitleTrackText));

    std::string problem = problemOf(choices, form, rateModes, rateMode, rateValue);
    Json selection;
    Json presetChoices;
    if (wantsOriginal) {
        if (isAvailable(original)) selection = Json::object({{"original", true}});
    } else if (problem.empty()) {
        selection = selectionOf(form, rateMode, rateValue);
        presetChoices = presetChoicesOf(choices, selection);
    }
    return described.set("problem", std::move(problem)).set("selection", std::move(selection)).set("presetChoices", std::move(presetChoices));
}

} // namespace baander::client
