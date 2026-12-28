#include "baander/client/library/music.h"

#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/artwork_color.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/media/queue_navigation.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <functional>
#include <initializer_list>
#include <map>
#include <optional>
#include <set>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

std::string firstOf(const Json &item, std::initializer_list<const char *> names)
{
    for (const char *name : names) {
        if (auto text = item[name].maybeString()) return std::move(*text);
    }
    return {};
}

double lengthOf(const Json &song)
{
    return song["length"].isNull() ? song["duration"].number() : song["length"].number();
}

std::string coverOf(const Json &song, const std::string &albumId)
{
    if (song.contains("coverImage")) return firstOf(song["coverImage"], {"url"});
    return albumId.empty() ? std::string() : "/api/albums/" + percentEncoded(albumId) + "/cover?preset=small";
}

/** The `artists` of an item of which only the name of its artist is known. */
Json artistsNamed(const std::string &name)
{
    Json artists = Json::array();
    if (!name.empty()) artists.append(Json::object({{"name", name}}));
    return artists;
}

/** What is known of an item. A value that is empty, null or 0 is not known. */
class Facts
{
public:
    void add(const char *code, const char *label, const Json &value)
    {
        const std::string text = value.isNumber() ? value.dump() : value.string();
        if (text.empty() || text == "0") return;
        list_.append(Json::object({{"code", code}, {"label", label}, {"value", text}}));
    }
    Json take() { return std::move(list_); }

private:
    Json list_ = Json::array();
};

std::chrono::sys_days dayOf(WallTime time, std::chrono::minutes utcOffset)
{
    return std::chrono::floor<std::chrono::days>(time + utcOffset);
}

} // namespace

std::string imageOf(const Json &item)
{
    const std::string cover = firstOf(item["coverImage"], {"url"});
    if (!cover.empty()) return cover;
    const std::string poster = firstOf(item["posterImage"], {"url"});
    return poster.empty() ? firstOf(item, {"artworkUrl", "posterUrl"}) : poster;
}

Json trackFromSong(const Json &song, const Json &from)
{
    const auto either = [&](const char *name) {
        std::string own = song[name].string();
        return own.empty() ? from[name].string() : own;
    };
    const std::string artist = either("artistName");
    const std::string album = either("albumName");
    std::string albumId = firstOf(song, {"albumId", "albumPublicId"});
    if (albumId.empty()) albumId = from["albumId"].string();
    const double length = std::max(0.0, lengthOf(song));
    Json track = Json::object({
        {"kind", "song"},
        {"publicId", song["publicId"].string()},
        {"title", song["title"].maybeString().value_or("Unknown")},
        {"artistName", artist},
        {"albumName", album},
        {"subtitle", artist.empty() ? album : artist},
        {"albumId", albumId},
        {"albumPublicId", albumId},
        {"albumLanguage", either("albumLanguage")},
        {"length", length},
        {"duration", length},
        {"available", song["available"].boolean(true)},
        {"year", song["year"].isNull() ? from["year"] : song["year"]},
    });
    track.setPresent("bitrate", song["bitrate"]);
    if (std::string artistId = either("artistId"); !artistId.empty()) track.set("artistId", std::move(artistId));
    std::string artwork = from["artworkUrl"].string();
    if (artwork.empty()) artwork = song.contains("artworkUrl") ? song["artworkUrl"].string() : coverOf(song, albumId);
    if (!artwork.empty()) track.set("artworkUrl", std::move(artwork));
    return track;
}

std::string artworkOf(const Json &track)
{
    const auto artwork = track["artworkUrl"].maybeString();
    return artwork ? *artwork : coverOf(track, firstOf(track, {"albumId", "albumPublicId"}));
}

void describeSong(Json &song)
{
    const std::int64_t kilobits = std::llround(song["bitrate"].number() / 1000);
    song.set("artworkUrl", coverOf(song, firstOf(song, {"albumId", "albumPublicId"})));
    song.set("lengthText", knownLength(lengthOf(song)));
    song.set("bitrateText", kilobits > 0 ? std::to_string(kilobits) + " kbps" : "");
}

std::string addedText(std::size_t added, std::size_t wanted, const std::string &place)
{
    if (added == 0) {
        return wanted == 1 ? "The song is already in " + place + "." : "All " + std::to_string(wanted) + " songs are already in " + place + ".";
    }
    if (wanted == 1) return "Added to " + place + ".";
    std::string text = countText(static_cast<std::int64_t>(added), "song", "songs") + " added to " + place + ".";
    if (const std::size_t known = wanted - added; known > 0) text += " " + std::to_string(known) + (known == 1 ? " was" : " were") + " already in it.";
    return text;
}

Json describeSongs(const Json::Array &songs)
{
    double length = 0;
    for (const Json &song : songs) length += std::max(0.0, song["length"].number());
    const std::string count = countText(static_cast<std::int64_t>(songs.size()), "song", "songs");
    return Json::object({
        {"count", count},
        {"text", dotted({count, roughLength(length)})},
        {"playable", std::ranges::any_of(songs, isAvailable)},
    });
}

void describeSongPage(Json &song)
{
    describeSong(song);
    Facts facts;
    facts.add("album", "Album", song["albumName"]);
    facts.add("track", "Track", song["track"]);
    facts.add("duration", "Duration", song["lengthText"]);
    facts.add("bitrate", "Bitrate", song["bitrateText"]);
    facts.add("explicit", "Explicit", song["explicit"].boolean() ? "Yes" : "");
    facts.add("year", "Year", song["year"]);
    facts.add("available", "Available", song["available"].boolean(true) ? "" : "No");
    song.set("facts", facts.take());
}

void describeAlbum(Json &album)
{
    std::string names = artistNames(album["artists"]);
    album.set("artistName", names.empty() ? album["artistName"].string() : std::move(names));
    album.set("artworkUrl", imageOf(album));
}

void describeAlbumPage(Json &album)
{
    describeAlbum(album);
    if (!album["songs"].isArray()) album.set("songs", Json::array());
    Json::Array &songs = album.member("songs").mutableItems();
    double length = 0;
    bool playable = false;
    for (Json &song : songs) {
        describeSong(song);
        if (album.contains("coverImage")) song.set("artworkUrl", album["artworkUrl"]);
        // A song goes on to a queue without its album.
        for (const auto &[name, own] : {std::pair("albumName", "title"), std::pair("albumId", "publicId"),
                                        std::pair("artistName", "artistName"), std::pair("albumLanguage", "language")}) {
            if (song[name].string().empty()) song.set(name, album[own]);
        }
        length += lengthOf(song);
        playable = playable || song["available"].boolean(true);
    }
    album.set("playable", playable);
    const std::string year = album["year"].integer() > 0 ? album["year"].dump() : std::string();
    album.set("detailText", dotted({year, countText(static_cast<std::int64_t>(songs.size()), "song", "songs"), roughLength(length)}));
    album.set("accentColor", artworkColor(album["coverImage"]["blurhash"].string()));

    Facts facts;
    facts.add("tracks", "Tracks", Json(songs.size()));
    facts.add("duration", "Duration", knownLength(length));
    facts.add("type", "Type", album["type"]);
    facts.add("year", "Year", album["year"]);
    facts.add("label", "Label", album["label"]);
    facts.add("catalogNumber", "Catalog #", album["catalogNumber"]);
    facts.add("country", "Country", album["country"]);
    facts.add("barcode", "Barcode", album["barcode"]);
    facts.add("language", "Language", album["language"]);
    facts.add("disambiguation", "Disambiguation", album["disambiguation"]);
    facts.add("releaseGroup", "MusicBrainz release group", album["mbid"]);
    facts.add("release", "MusicBrainz release", album["releaseMbid"]);
    album.set("facts", facts.take());
}

std::string artistNamed(const std::string &name, const Json::Array &artists)
{
    const auto hasName = [&name](const Json &artist) { return artist["name"].string() == name; };
    const auto found = std::ranges::find_if(artists, hasName);
    if (found == artists.end() || std::any_of(std::next(found), artists.end(), hasName)) return {};
    return (*found)["publicId"].string();
}

void describeArtist(Json &artist)
{
    artist.set("artworkUrl", imageOf(artist));
}

void describeArtistPage(Json &artist)
{
    describeArtist(artist);
    Facts facts;
    facts.add("type", "Type", artist["type"]);
    facts.add("country", "Country", artist["country"]);
    artist.set("facts", facts.take());
}

Json::Array duplicatesOf(const std::string &albumId, const Json::Array &groups)
{
    Json::Array albums;
    std::set<std::string> seen;
    for (const Json &group : groups) {
        for (const Json &album : group["albums"].items()) {
            if (seen.insert(album["publicId"].string()).second) albums.push_back(album);
        }
    }
    std::ranges::stable_partition(albums, [&](const Json &album) { return album["publicId"].string() == albumId; });
    return albums;
}

Json::Array decadesOf(const Json::Array &albums)
{
    std::map<std::int64_t, Json, std::greater<>> years;
    Json undated = Json::array();
    for (const Json &album : albums) {
        const std::int64_t year = album["year"].integer();
        if (year > 0) years[year].append(album);
        else undated.append(album);
    }
    Json::Array decades;
    const auto add = [&decades](const std::string &decade, std::string year, Json list) {
        if (decades.empty() || decades.back()["label"].string() != decade) {
            decades.push_back(Json::object({{"label", decade}, {"years", Json::array()}}));
        }
        decades.back().member("years").append(Json::object({{"label", std::move(year)}, {"albums", std::move(list)}}));
    };
    for (auto &[year, list] : years) add(std::to_string(year / 10 * 10) + 's', std::to_string(year), std::move(list));
    if (!undated.empty()) add("Unknown", "Unknown", std::move(undated));
    return decades;
}

void describePlay(Json &entry)
{
    const std::int64_t plays = entry["playCount"].integer();
    const std::string artist = entry["artistName"].string();
    const std::string albumId = firstOf(entry, {"albumPublicId", "albumId"});
    const std::string album = entry["albumTitle"].string();
    const Json cover = entry["coverImage"];
    Json song = Json::object({
        {"publicId", firstOf(entry, {"songPublicId", "songId"})},
        {"title", entry["songTitle"].string()},
        {"artistName", artist},
        {"artistId", entry["artistId"].string()},
        {"albumName", album},
        {"albumId", albumId},
        {"coverImage", cover},
    });
    describeSong(song);
    song.set("available", entry["songAvailable"].boolean(true) && !song["publicId"].string().empty());
    entry.set("title", firstOf(entry, {"songTitle", "albumTitle"}));
    entry.set("song", std::move(song));
    entry.set("album", Json::object({
        {"publicId", albumId},
        {"title", album},
        {"artistName", artist},
        {"artists", artistsNamed(artist)},
        {"coverImage", cover},
        {"artworkUrl", imageOf(entry)},
    }));
    entry.set("playedAt", firstOf(entry, {"lastPlayedAt", "createdAt"}));
    entry.set("playsText", plays > 0 ? countText(plays, "play", "plays") : "");
}

Json::Array musicPlays(const Json::Array &entries)
{
    Json::Array plays;
    std::set<std::string> seen;
    for (const Json &entry : entries) {
        if (entry["movieId"].isNull() && seen.insert(entry["publicId"].string()).second) plays.push_back(entry);
    }
    return plays;
}

Json::Array playsByPeriod(const Json::Array &entries, WallTime now, std::chrono::minutes utcOffset)
{
    using std::chrono::days;
    using std::chrono::sys_days;
    const sys_days today = dayOf(now, utcOffset);
    const std::chrono::year_month_day date(today);
    // Each begins at its day and ends where the one before it begins.
    const auto periods = std::to_array<std::pair<const char *, sys_days>>({
        {"Today", today},
        {"Yesterday", today - days(1)},
        {"This Week", today - days(std::chrono::weekday(today).c_encoding())},
        {"This Month", sys_days(date.year() / date.month() / 1)},
        {"Older", sys_days::min()},
    });
    std::array<Json, periods.size()> items;
    for (const Json &entry : musicPlays(entries)) {
        const auto played = parseIsoTime(firstOf(entry, {"lastPlayedAt", "createdAt"}));
        const sys_days day = played ? dayOf(*played, utcOffset) : sys_days::min();
        const auto period = std::ranges::find_if(periods, [day](const auto &one) { return day >= one.second; });
        items[static_cast<std::size_t>(period - periods.begin())].append(entry);
    }
    Json::Array groups;
    for (std::size_t i = 0; i < periods.size(); ++i) {
        if (!items[i].empty()) groups.push_back(Json::object({{"label", periods[i].first}, {"items", std::move(items[i])}}));
    }
    return groups;
}

void describeRecent(Json &item)
{
    std::string subtitle = firstOf(item, {"artistName", "directorName"});
    if (subtitle.empty() && item["year"].integer() > 0) subtitle = item["year"].dump();
    const std::string album = item["albumPublicId"].string();
    const std::string song = item["songPublicId"].string();
    const bool isMusic = item.contains("songPublicId") || item.contains("albumPublicId");
    const std::string movie = firstOf(item, {"moviePublicId", isMusic ? "" : "publicId"});
    const char *kind = !album.empty() ? "album" : !song.empty() ? "song" : !movie.empty() ? "movie" : "";
    item.set("title", firstOf(item, {"songTitle", "albumTitle", "movieTitle", "title"}));
    if (item["title"].string().empty()) item.set("title", "Unknown");
    item.set("subtitle", std::move(subtitle));
    item.set("artworkUrl", imageOf(item));
    item.set("openKind", kind);
    item.set("openId", !album.empty() ? album : !song.empty() ? song : movie);
}

void describeSuggestion(Json &suggestion)
{
    const Json &named = suggestion["song"];
    Json song = Json::object({
        {"publicId", named["public_id"]},
        {"title", named["title"].maybeString().value_or("Unknown")},
        {"albumId", named["album_id"].string()},
        {"length", named["length"]},
        {"available", named["available"].boolean()},
    });
    describeSong(song);
    suggestion.set("song", std::move(song));
    if (suggestion["explanation"].string().empty()) suggestion.set("explanation", "Recommended for you");
}

Json::Array recommendationsBySource(const Json::Array &recommendations)
{
    struct Source
    {
        std::string key;
        std::string type;
        std::string name;
        std::vector<Json> items;
    };
    std::vector<Source> sources;
    for (const Json &recommendation : recommendations) {
        const std::string type = recommendation["source_type"].string();
        const std::string id = recommendation["source_id"].string();
        if (type.empty() || id.empty()) continue;
        const std::string key = type + ':' + id;
        auto source = std::ranges::find(sources, key, &Source::key);
        if (source == sources.end()) source = sources.insert(sources.end(), {.key = key, .type = type, .name = id, .items = {}});
        if (auto name = recommendation["sourceName"].maybeString()) source->name = std::move(*name);

        const std::string artist = recommendation["targetArtistName"].string();
        const std::string title = firstOf(recommendation, {"targetTitle", "target_id"});
        Json item = recommendation;
        item.set("target", Json::object({
            {"publicId", recommendation["target_id"].string()},
            {"title", title},
            {"name", title},
            {"artistName", artist},
            {"artists", artistsNamed(artist)},
            {"coverImage", Json::object({{"url", recommendation["coverImageUrl"].string()}})},
            {"artworkUrl", recommendation["coverImageUrl"].string()},
        }));
        source->items.push_back(std::move(item));
    }
    Json::Array rows;
    for (Source &source : sources) {
        std::ranges::stable_sort(source.items, {}, [](const Json &item) { return item["position"].integer(); });
        const char *relation = source.type == "album" ? "Because you listened to " : source.type == "artist" ? "Similar to " : "";
        rows.push_back(Json::object({{"key", source.key}, {"title", relation + source.name}, {"items", Json::Array(std::move(source.items))}}));
    }
    return rows;
}

std::string slugFromName(std::string_view name)
{
    std::string slug;
    for (const char c : lowered(name)) {
        const bool kept = (c >= 'a' && c <= 'z') || (c >= '0' && c <= '9');
        if (kept) slug += c;
        else if (!slug.empty() && slug.back() != '-') slug += '-';
    }
    if (slug.ends_with('-')) slug.pop_back();
    return slug;
}

} // namespace baander::client
