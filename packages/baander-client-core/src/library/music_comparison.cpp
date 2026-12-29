#include "baander/client/library/music_comparison.h"

#include "baander/client/base/text.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <cmath>
#include <optional>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr const char *kCredits = "Artist credits";

const std::map<std::string, std::string, std::less<>> kFieldLabels{
    {"releaseMbid", "Release ID"}, {"title", "Title"}, {"year", "Year"}, {"label", "Label"}, {"catalogNumber", "Catalog number"},
    {"barcode", "Barcode"}, {"country", "Country"}, {"disambiguation", "Disambiguation"}, {"genres", "Genres"}, {"cover", "Cover"},
    {"track", "Track"}, {"disc", "Disc"}, {"name", "Name"}, {"sortName", "Sort name"}, {"type", "Type"}, {"lifeSpanBegin", "Began"},
    {"lifeSpanEnd", "Ended"},
};

/** A MusicBrainz ID is named after what it identifies. */
std::string fieldLabel(const std::string &field, std::string_view itemType)
{
    if (field == "mbid") return itemType == "album" ? "Release group ID" : itemType == "song" ? "Recording ID" : "Artist ID";
    const auto label = kFieldLabels.find(field);
    return label == kFieldLabels.end() ? field : label->second;
}

std::string listed(const Json &list)
{
    std::vector<std::string> parts;
    for (const Json &item : list.items()) parts.push_back(asText(item));
    return joinPresent(parts, ", ");
}

std::optional<double> secondsOf(const Json &milliseconds)
{
    return milliseconds.maybeNumber().transform([](double length) { return length / 1000; });
}

/** What names the candidate apart from its fit. */
std::string evidenceText(const Json &candidate)
{
    static const std::map<std::string, std::string, std::less<>> texts{
        {"file_id", "ID in the files"}, {"file_barcode", "Barcode in the files"},
        {"file_catalog_number", "Catalog number in the files"}, {"title_catalog_number", "Catalog number in the title"},
    };
    const auto text = texts.find(candidate["namedBy"].string());
    return text == texts.end() ? std::string() : text->second;
}

std::string releaseDetails(const Json &release)
{
    const auto count = [&release](const char *name, const char *one, const char *many) {
        const auto number = release[name].maybeInteger();
        return number ? countText(*number, one, many) : std::string();
    };
    const std::string barcode = release["barcode"].string();
    const std::string facts = dotted({
        release["artistCredit"].string(), release["date"].string(), release["country"].string(), release["status"].string(),
        joinPresent({count("trackCount", "track", "tracks"), count("mediumCount", "medium", "media")}, ", "),
        listed(release["labels"]), listed(release["catalogNumbers"]), listed(release["formats"]),
        barcode.empty() ? "" : "Barcode " + barcode, release["releaseGroupType"].string(), release["hasFrontCover"].boolean() ? "Front cover" : "",
    });
    return joinPresent({facts, evidenceText(release)}, "\n");
}

/** A recording is on many releases; the first three tell which one it is. */
std::string recordingDetails(const Json &recording)
{
    constexpr std::size_t kShown = 3;
    const auto &releases = recording["releases"].items();
    const auto length = secondsOf(recording["lengthMs"]);
    std::vector<std::string> lines{dotted({recording["artistCredit"].string(), length ? lengthText(length) : ""})};
    for (const Json &release : releases) {
        if (lines.size() > kShown) break;
        const auto tracks = release["trackCount"].integer();
        lines.push_back(dotted({release["title"].string(), release["date"].string(), release["country"].string(), release["status"].string(),
                                tracks > 0 ? countText(tracks, "track", "tracks") : ""}));
    }
    if (releases.size() > kShown) {
        lines.push_back("and " + countText(static_cast<std::int64_t>(releases.size() - kShown), "more release", "more releases"));
    }
    lines.push_back(evidenceText(recording));
    return joinPresent(lines, "\n");
}

std::string artistDetails(const Json &artist)
{
    const std::string begin = artist["lifeSpanBegin"].string().substr(0, 4);
    const std::string end = artist["lifeSpanEnd"].string().substr(0, 4);
    const bool ended = artist["ended"].boolean();
    const std::string span = begin.empty() && end.empty() && !ended ? "" : (begin.empty() ? "?" : begin) + "–" + (!end.empty() ? end : ended ? "?" : "present");
    const std::string sortName = artist["sortName"].string();
    return dotted({span, artist["type"].string(), artist["country"].string(), sortName.empty() ? "" : "Sort: " + sortName});
}

std::string valueText(const Json &row, const char *side)
{
    const Json &value = row[side];
    const bool isEmpty = value.isNull() || (value.isArray() && value.empty()) || (value.isString() && value.string().empty());
    if (isEmpty) return "None";
    if (row["field"].string() == "cover" || value.isBool()) return std::string_view(side) == "current" ? "Current cover" : "Front cover from MusicBrainz";
    return value.isArray() ? listed(value) : asText(value);
}

std::string creditText(const Json &credits)
{
    std::vector<std::string> lines;
    for (const Json &credit : credits.items()) {
        const Json &artist = credit["artist"];
        const std::string name = artist.isObject() ? artist["name"].string() : credit["artistName"].string();
        const std::string creditedName = credit["creditedName"].string();
        lines.push_back(dotted({
            name, credit["role"].string(), creditedName == name ? "" : "as “" + creditedName + "”",
            artist.isObject() && !artist["publicId"].maybeString() ? "new artist" : "",
            artist["takesId"].boolean() ? "takes the MusicBrainz ID" : "",
        }));
    }
    return lines.empty() ? "None" : join(lines, "\n");
}

/** Collects the rows of one comparison. */
struct Rows
{
    explicit Rows(const Json &compared) : comparison(compared), labels(comparisonLabels(compared)) {}

    void addSection(const char *text, bool ofActions = false)
    {
        list.append(Json::object({{"kind", "section"}, {"text", text}, {"ofActions", ofActions}}));
    }
    void addHeads(const char *left, bool ofTrack)
    {
        list.append(Json::object({{"kind", "heads"}, {"left", left}, {"right", "MusicBrainz"}, {"ofTrack", ofTrack}}));
    }
    void addNote(std::string text, bool ofTrack)
    {
        list.append(Json::object({{"kind", "note"}, {"text", std::move(text)}, {"ofTrack", ofTrack}}));
    }

    void addChange(const Json &row, std::string label, std::string current, std::string proposed, bool ofTrack)
    {
        const std::string key = row["key"].string();
        const std::string field = row["field"].string();
        const bool isCode = field == "mbid" || field == "releaseMbid" || field == "barcode" || field == "catalogNumber";
        list.append(Json::object({
            {"kind", "change"}, {"key", key}, {"label", std::move(label)}, {"name", labels[key]}, {"current", std::move(current)},
            {"proposed", std::move(proposed)}, {"ofTrack", ofTrack}, {"mono", isCode},
            {"tag", row["locked"].boolean() ? "Locked" : row["changes"].boolean() ? "" : "Unchanged"},
        }));
    }
    void addField(const Json &row, std::string_view itemType, bool ofTrack)
    {
        addChange(row, fieldLabel(row["field"].string(), itemType), valueText(row, "current"), valueText(row, "proposed"), ofTrack);
    }
    void addCredits(const Json &row, bool ofTrack)
    {
        addChange(row, kCredits, creditText(row["current"]), creditText(row["proposed"]), ofTrack);
    }

    void addItem()
    {
        const std::string type = comparison["type"].string();
        if (comparison["fields"].empty() && !comparison["credits"].isObject()) return;
        addSection(type == "album" ? "Album" : type == "song" ? "Song" : "Artist");
        addHeads("Current", false);
        for (const Json &row : comparison["fields"].items()) addField(row, type, false);
        if (comparison["credits"].isObject()) addCredits(comparison["credits"], false);
    }

    void addTracks()
    {
        const auto &tracks = comparison["tracks"].items();
        if (tracks.empty()) return;
        const auto songOnly = std::ranges::count_if(tracks, [](const Json &track) { return !track["release"].isObject(); });
        const auto releaseOnly = std::ranges::count_if(tracks, [](const Json &track) { return !track["song"].isObject(); });
        const auto paired = static_cast<std::ptrdiff_t>(tracks.size()) - songOnly - releaseOnly;
        addSection("Tracks");
        addNote(dotted({
                    countText(paired, "paired track", "paired tracks"),
                    releaseOnly == 0 ? "" : std::to_string(releaseOnly) + " not in your library",
                    songOnly == 0 ? "" : countText(songOnly, "file without a track", "files without a track"),
                }) + ". Only paired tracks are written.", false);
        addHeads("Your files", true);
        const bool hasDiscs = std::ranges::any_of(tracks, [](const Json &track) {
            return track["song"]["disc"].integer() > 1 || track["release"]["disc"].integer() > 1;
        });
        for (const Json &track : tracks) addTrack(track, hasDiscs);
    }

    void addTrack(const Json &track, bool hasDiscs)
    {
        const Json &song = track["song"];
        const Json &release = track["release"];
        const auto side = [hasDiscs](const Json &of, const char *place, std::optional<double> length) {
            if (!of.isObject()) return Json();
            const std::string disc = hasDiscs && of["disc"].integer() > 0 ? asText(of["disc"]) + "." : "";
            const std::string number = asText(of[place]);
            return Json::object({{"position", disc + (number.empty() ? "—" : number)}, {"title", of["title"]}, {"length", length ? lengthText(length) : "—"}});
        };
        list.append(Json::object({
            {"kind", "track"},
            {"song", side(song, "track", song["lengthSeconds"].maybeNumber())},
            {"release", side(release, "number", secondsOf(release["lengthMs"]))},
        }));
        if (!song.isObject() || !release.isObject()) return;
        const std::size_t before = list.size();
        for (const Json &row : track["fields"].items()) {
            if (row["changes"].boolean()) addField(row, "song", comparison["type"].string() != "song");
        }
        if (track["credits"]["changes"].boolean()) addCredits(track["credits"], true);
        if (list.size() == before) addNote("No changes", true);
    }

    void addArtistActions()
    {
        const Json &actions = comparison["artistActions"];
        if (actions.empty()) return;
        addSection("Artists merged or removed", true);
        for (const Json &action : actions.items()) {
            const Json &target = action["target"];
            const std::string artist = "“" + action["artistName"].string() + "”";
            list.append(Json::object({
                {"kind", "action"}, {"key", artistActionKey(action)}, {"ofActions", true},
                {"text", target.isObject() ? "Merge " + artist + " into " + target["name"].string() + (target["publicId"].maybeString() ? "" : " (new artist)")
                                           : "Remove " + artist},
                {"note", target.isObject() ? "Its credits, favorites and play history move to that artist."
                                           : "No artist takes over its credits, so it is removed with its favorites."},
            }));
        }
    }

    const Json &comparison;
    std::map<std::string, std::string> labels;
    Json list = Json::array();
};

} // namespace

Json musicCandidates(std::string_view itemType, const Json &candidates)
{
    Json entries = Json::array();
    for (const Json &candidate : candidates.items()) {
        const std::string disambiguation = candidate["disambiguation"].string();
        const std::string title = candidate["title"].string();
        const std::string name = itemType == "artist" ? candidate["name"].maybeString().value_or(title) : title;
        const auto score = candidate["score"].maybeNumber();
        entries.append(Json::object({
            {"id", candidate["id"].string()},
            {"text", name + (disambiguation.empty() ? "" : " (" + disambiguation + ")")},
            {"details", itemType == "album" ? releaseDetails(candidate) : itemType == "song" ? recordingDetails(candidate) : artistDetails(candidate)},
            {"score", score ? std::to_string(std::lround(*score)) : "—"},
        }));
    }
    return entries;
}

std::map<std::string, std::string> comparisonLabels(const Json &comparison)
{
    std::map<std::string, std::string> labels;
    const auto add = [&labels](const Json &rows, const Json &credits, std::string_view itemType, const std::string &ofSong) {
        for (const Json &row : rows.items()) labels[row["key"].string()] = fieldLabel(row["field"].string(), itemType) + ofSong;
        if (credits.isObject()) labels[credits["key"].string()] = kCredits + ofSong;
    };
    add(comparison["fields"], comparison["credits"], comparison["type"].string(), "");
    for (const Json &track : comparison["tracks"].items()) {
        if (track["song"].isObject()) add(track["fields"], track["credits"], "song", " for “" + track["song"]["title"].string() + "”");
    }
    return labels;
}

std::string artistActionKey(const Json &action)
{
    return "artist:" + action["artistPublicId"].string();
}

Json comparisonRows(const Json &comparison)
{
    Rows rows(comparison);
    rows.addItem();
    rows.addTracks();
    rows.addArtistActions();
    return std::move(rows.list);
}

std::string matchOutcome(std::string_view itemType, const Json &result)
{
    std::vector<std::string> parts;
    for (const Json &field : result["fields"].items()) parts.push_back(fieldLabel(field.string(), itemType));
    const auto songs = result["songsChanged"].integer();
    const auto merged = static_cast<std::int64_t>(result["mergedArtists"].size());
    const auto removed = static_cast<std::int64_t>(result["removedArtists"].size());
    if (result["creditsChanged"].boolean()) parts.emplace_back("artist credits");
    if (songs > 0) parts.push_back(countText(songs, "song", "songs"));
    if (merged > 0) parts.push_back(countText(merged, "artist", "artists") + " merged");
    if (removed > 0) parts.push_back(countText(removed, "artist", "artists") + " removed");
    return parts.empty() ? "Matched with MusicBrainz; nothing needed to change." : "Matched with MusicBrainz: " + join(parts, ", ") + ".";
}

} // namespace baander::client
