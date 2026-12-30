#include "baander/client/library/music.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <limits>
#include <string>
#include <string_view>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

Json json(const char *text) { return *Json::parse(text); }

/** The members `name` of the rows, with a space between. */
std::string all(const Json &rows, const char *name)
{
    std::string text;
    for (const Json &row : rows.items()) text += (text.empty() ? "" : " ") + (row[name].isString() ? row[name].string() : row[name].dump());
    return text;
}

Json described(const char *text, void (*describe)(Json &))
{
    Json item = json(text);
    describe(item);
    return item;
}

/** The value of a fact, or nothing. */
std::string fact(const Json &item, std::string_view code)
{
    for (const Json &one : item["facts"].items()) {
        if (one["code"].string() == code) return one["value"].string();
    }
    return {};
}

} // namespace

TEST_CASE("a song says nothing of a length that the server does not know")
{
    Json song = Json::object({{"publicId", "s"}, {"length", 0}});
    describeSong(song);
    CHECK(song["lengthText"].string().empty());
    song.set("length", 65);
    describeSong(song);
    CHECK(song["lengthText"] == Json("1:05"));
}

TEST_CASE("a song has its cover from its album")
{
    CHECK(described(R"({"publicId": "s", "albumId": "a/b"})", describeSong)["artworkUrl"] == Json("/api/albums/a%2Fb/cover?preset=small"));
    CHECK(described(R"({"publicId": "s", "albumPublicId": "a"})", describeSong)["artworkUrl"] == Json("/api/albums/a/cover?preset=small"));
    CHECK(described(R"({"publicId": "s", "albumId": "a", "coverImage": {"url": "/api/images/i/file"}})", describeSong)["artworkUrl"]
          == Json("/api/images/i/file"));
    // The server says that there is none.
    CHECK(described(R"({"publicId": "s", "albumId": "a", "coverImage": null})", describeSong)["artworkUrl"] == Json(""));
    CHECK(described(R"({"publicId": "s"})", describeSong)["artworkUrl"] == Json(""));

    const Json with = described(R"({"publicId": "a", "coverImage": {"url": "/cover"}, "songs": [{"publicId": "s", "albumId": "a"}]})", describeAlbumPage);
    CHECK(with["songs"].at(0)["artworkUrl"] == Json("/cover"));
    const Json without = described(R"({"publicId": "a", "coverImage": null, "songs": [{"publicId": "s", "albumId": "a"}]})", describeAlbumPage);
    CHECK(without["songs"].at(0)["artworkUrl"] == Json(""));
    CHECK_FALSE(trackFromSong(without["songs"].at(0)).contains("artworkUrl"));

    CHECK(trackFromSong(json(R"({"publicId": "s", "albumId": "a"})"))["artworkUrl"] == Json("/api/albums/a/cover?preset=small"));
    CHECK(trackFromSong(json(R"({"publicId": "s"})"), json(R"({"albumId": "a"})"))["artworkUrl"] == Json("/api/albums/a/cover?preset=small"));
    CHECK(trackFromSong(json(R"({"publicId": "s", "albumId": "a"})"), json(R"({"artworkUrl": "/cover"})"))["artworkUrl"] == Json("/cover"));
}

TEST_CASE("a track takes from its album what the song does not say")
{
    const Json from = json(R"({"artistName": "ABBA", "albumName": "Arrival", "albumId": "a", "albumLanguage": "en", "artworkUrl": "/cover", "year": 1976})");
    CHECK(trackFromSong(json(R"({"publicId": "s", "title": "Tiger", "artistName": "Agnetha", "length": 175.4})"), from) == json(R"({
        "kind": "song", "publicId": "s", "title": "Tiger", "artistName": "Agnetha", "albumName": "Arrival", "subtitle": "Agnetha",
        "albumId": "a", "albumPublicId": "a", "albumLanguage": "en", "length": 175.4, "duration": 175.4, "lengthText": "2:55", "available": true,
        "year": 1976, "artworkUrl": "/cover"})"));
    const Json bare = trackFromSong(json(R"({"publicId": "s", "albumName": "Arrival", "duration": 7, "available": false, "artistId": "p"})"));
    CHECK(bare["title"] == Json("Unknown"));
    CHECK(bare["subtitle"] == Json("Arrival"));
    CHECK(bare["length"] == Json(7));
    CHECK(bare["available"] == Json(false));
    CHECK(bare["artistId"] == Json("p"));
    CHECK_FALSE(bare.contains("bitrate"));
    CHECK(trackFromSong(json(R"({"publicId": "s", "bitrate": 903000})"))["bitrate"] == Json(903000));
}

TEST_CASE("the songs of an album go on to a queue with its artists and its name")
{
    // The server says both once, in the album.
    const Json album = described(R"({"publicId": "a", "title": "Low Tide", "language": "en", "artists": [{"name": "Lily Broberg"}, {"name": "Buster Larsen"}], "songs": [
        {"publicId": "s", "title": "Antenna Hill", "artistName": null, "albumName": null, "albumId": "a"},
        {"publicId": "t", "title": "Breakwater", "artistName": "Sønder Allé", "albumName": null, "albumId": "a"}]})", describeAlbumPage);
    const Json track = trackFromSong(album["songs"].at(0));
    CHECK(track["artistName"] == Json("Lily Broberg, Buster Larsen"));
    CHECK(track["subtitle"] == Json("Lily Broberg, Buster Larsen"));
    CHECK(track["albumName"] == Json("Low Tide"));
    CHECK(track["albumLanguage"] == Json("en"));
    CHECK(trackFromSong(album["songs"].at(1))["artistName"] == Json("Sønder Allé"));
}

TEST_CASE("a page tells what is known of an item")
{
    const Json album = described(R"({"publicId": "a", "title": "Arrival", "type": "album", "year": 1976, "label": "", "catalogNumber": "POLS 272",
        "country": null, "language": "eng", "mbid": "g", "artists": [{"name": "ABBA"}, {"name": ""}, {"name": "Benny"}],
        "songs": [{"publicId": "s", "length": 3600, "available": false}, {"publicId": "t", "length": 65}]})", describeAlbumPage);
    CHECK(album["artistName"] == Json("ABBA, Benny"));
    CHECK(album["playable"] == Json(true));
    CHECK(all(album["songs"], "lengthText") == "1:00:00 1:05");
    CHECK(album["detailText"] == Json("1976 · 2 songs · 1h 1m"));
    CHECK(all(album["facts"], "code") == "tracks duration type year catalogNumber language releaseGroup");
    CHECK(all(album["facts"], "value") == "2 1:01:05 album 1976 POLS 272 eng g");
    CHECK(described(R"({"songs": [{"publicId": "s", "available": false}]})", describeAlbumPage)["playable"] == Json(false));
    CHECK(described(R"({"songs": null})", describeAlbumPage)["facts"].empty());

    const Json song = described(R"({"publicId": "s", "albumName": "Arrival", "track": 2, "length": 231, "bitrate": 319600, "explicit": true, "available": false})",
                                describeSongPage);
    CHECK(song["bitrateText"] == Json("320 kbps"));
    CHECK(all(song["facts"], "label") == "Album Track Duration Bitrate Explicit Available");
    CHECK(fact(song, "duration") == "3:51");
    CHECK(fact(song, "available") == "No");
    CHECK(described(R"({"bitrate": 0})", describeSongPage)["bitrateText"] == Json(""));

    CHECK(all(described(R"({"type": "group", "country": "SE"})", describeArtistPage)["facts"], "value") == "group SE");
}

TEST_CASE("an album has the strongest color of its cover, if the cover has one")
{
    const auto colorOf = [](const char *blurhash) {
        Json album = Json::object({{"coverImage", Json::object({{"url", "/cover"}, {"blurhash", blurhash}})}});
        describeAlbumPage(album);
        return album["accentColor"].string();
    };
    CHECK(colorOf("LGF5]+Yk^6#M@-5c,1J5@[or[Q6.") == "#6d8ac6");
    CHECK(colorOf("LEHV6nWB2yk8pyo0adR*.7kCMdnj") == "#a38268");
    for (const char *grey : {"L00000fQfQfQfQfQfQfQfQfQfQfQ", "LGF5]+", "LGF5]+Yk^6#M@-5c,1J5@[or[Q6\"", ""}) {
        CAPTURE(grey);
        CHECK(colorOf(grey) == "");
    }
    CHECK(described(R"({"coverImage": null})", describeAlbumPage)["accentColor"] == Json(""));
}

TEST_CASE("what is added says what was there already")
{
    CHECK(addedText(1, 1, "the queue") == "Added to the queue.");
    CHECK(addedText(5, 5, "the queue") == "5 songs added to the queue.");
    CHECK(addedText(1, 3, "the queue") == "1 song added to the queue. 2 were already in it.");
    CHECK(addedText(0, 1, "the queue") == "The song is already in the queue.");
    CHECK(addedText(0, 4, "the queue") == "All 4 songs are already in the queue.");
}

TEST_CASE("the songs of an album say which one it is")
{
    Json album = json(R"({"publicId": "al", "title": "Gold", "language": "en", "artists": [{"name": "ABBA"}],
        "songs": [{"publicId": "a"}, {"publicId": "b", "artistName": "Agnetha"}]})");
    describeAlbumPage(album);
    const Json &song = album["songs"].at(0);
    CHECK(song["albumName"] == Json("Gold"));
    CHECK(song["albumId"] == Json("al"));
    CHECK(song["albumLanguage"] == Json("en"));
    CHECK(song["artistName"] == Json("ABBA"));
    CHECK(album["songs"].at(1)["artistName"] == Json("Agnetha"));
}

TEST_CASE("similar albums are there once, after the one they are compared with")
{
    const Json groups = json(R"([{"albums": [{"publicId": "b"}, {"publicId": "a"}]}, {"albums": [{"publicId": "c"}, {"publicId": "b"}]}, {}])");
    CHECK(all(duplicatesOf("a", groups.items()), "publicId") == "a b c");
    CHECK(all(duplicatesOf("x", groups.items()), "publicId") == "b a c");
}

TEST_CASE("albums stand by decade and year, the newest first")
{
    const Json albums = json(R"([{"publicId": "a", "year": 1976}, {"publicId": "b"}, {"publicId": "c", "year": 1999}, {"publicId": "d", "year": 1979},
                                 {"publicId": "e", "year": 1976}, {"publicId": "f", "year": 0}])");
    const Json decades = decadesOf(albums.items());
    CHECK(all(decades, "label") == "1990s 1970s Unknown");
    const Json &seventies = decades.at(1)["years"];
    CHECK(all(seventies, "label") == "1979 1976");
    CHECK(all(seventies.at(1)["albums"], "publicId") == "a e");
    CHECK(all(decades.at(2)["years"].at(0)["albums"], "publicId") == "b f");
    CHECK(decadesOf({}).empty());
}

TEST_CASE("a play names its song and its album")
{
    const Json entry = described(R"({"publicId": "e", "songId": "s", "songTitle": "SOS", "songAvailable": true, "albumId": "a", "albumTitle": "ABBA", "artistId": "p",
        "artistName": "ABBA", "coverImage": {"url": "/cover"}, "playCount": 1, "createdAt": "2026-12-01T10:00:00Z"})", describePlay);
    CHECK(entry["title"] == Json("SOS"));
    CHECK(entry["playsText"] == Json("1 play"));
    CHECK(entry["playedAt"] == Json("2026-12-01T10:00:00Z"));
    CHECK(entry["song"]["publicId"] == Json("s"));
    CHECK(entry["song"]["artistId"] == Json("p"));
    CHECK(entry["song"]["available"] == Json(true));
    CHECK(entry["song"]["artworkUrl"] == Json("/cover"));
    CHECK(entry["album"]["publicId"] == Json("a"));
    CHECK(entry["album"]["artists"].at(0)["name"] == Json("ABBA"));

    const Json gone = described(R"({"publicId": "e", "songId": null, "songPublicId": null, "songTitle": null, "albumTitle": "Arrival", "albumPublicId": "a",
        "songAvailable": true, "playCount": 3, "lastPlayedAt": "2026-12-02T10:00:00Z", "createdAt": "2026-12-01T10:00:00Z"})", describePlay);
    CHECK(gone["title"] == Json("Arrival"));
    CHECK(gone["playsText"] == Json("3 plays"));
    CHECK(gone["playedAt"] == Json("2026-12-02T10:00:00Z"));
    CHECK(gone["song"]["publicId"] == Json(""));
    CHECK(gone["song"]["available"] == Json(false));
    CHECK(gone["album"]["artists"].empty());
}

TEST_CASE("the listening history stands in periods of the member's calendar")
{
    // Wednesday 23 December 2026, half an hour after midnight in Copenhagen.
    const WallTime now = *parseIsoTime("2026-12-22T23:30:00Z");
    const Json entries = json(R"([
        {"publicId": "1", "lastPlayedAt": "2026-12-22T23:10:00Z"}, {"publicId": "2", "lastPlayedAt": "2026-12-22T22:59:59Z"},
        {"publicId": "2", "lastPlayedAt": "2026-12-22T22:59:59Z"}, {"publicId": "f", "movieId": "m", "lastPlayedAt": "2026-12-22T20:00:00Z"},
        {"publicId": "3", "lastPlayedAt": "2026-12-19T23:00:00Z"}, {"publicId": "4", "lastPlayedAt": "2026-12-19T22:59:00Z"},
        {"publicId": "5", "createdAt": "2026-12-01T00:00:00+01:00"}, {"publicId": "6", "lastPlayedAt": "2026-11-30T22:59:00Z"},
        {"publicId": "7", "lastPlayedAt": null}])");
    const Json periods = playsByPeriod(entries.items(), now, 60min);
    CHECK(all(periods, "label") == "Today Yesterday This Week This Month Older");
    std::string ids;
    for (const Json &period : periods.items()) ids += all(period["items"], "publicId") + '|';
    CHECK(ids == "1|2|3|4 5|6 7|");
    // It is still Tuesday in Greenwich.
    CHECK(all(playsByPeriod(entries.items(), now, 0min).front()["items"], "publicId") == "1 2");
    CHECK(all(musicPlays(entries.items()), "publicId") == "1 2 3 4 5 6 7");
}

TEST_CASE("what was played last says what it opens")
{
    const auto opens = [](const char *text) {
        const Json item = described(text, describeRecent);
        return item["title"].string() + '|' + item["subtitle"].string() + '|' + item["artworkUrl"].string() + '|' + item["openKind"].string() + ' ' + item["openId"].string();
    };
    CHECK(opens(R"({"publicId": "r", "songTitle": "SOS", "songPublicId": "s", "albumPublicId": "a", "albumTitle": "ABBA", "artistName": "ABBA", "coverImage": {"url": "/c"}})")
          == "SOS|ABBA|/c|album a");
    CHECK(opens(R"({"publicId": "r", "songTitle": "SOS", "songPublicId": "s", "albumPublicId": null})") == "SOS|||song s");
    CHECK(opens(R"({"publicId": "r", "songTitle": null, "songPublicId": null, "albumPublicId": null})") == "Unknown||| ");
    CHECK(opens(R"({"publicId": "m", "title": "Mamma Mia!", "year": 2008, "posterUrl": "/p"})") == "Mamma Mia!|2008|/p|movie m");
    CHECK(opens(R"({"publicId": "r", "moviePublicId": "m", "movieTitle": "Live", "directorName": "Hallström", "posterImage": {"url": "/p"}})")
          == "Live|Hallström|/p|movie m");
}

TEST_CASE("suggestions have the names of the library")
{
    const Json suggestion = described(R"({"target_id": "t", "explanation": "", "song": {"public_id": "s", "title": "SOS", "album_id": "a", "length": 65, "available": true}})",
                                      describeSuggestion);
    CHECK(suggestion["explanation"] == Json("Recommended for you"));
    CHECK(suggestion["song"]["publicId"] == Json("s"));
    CHECK(suggestion["song"]["albumId"] == Json("a"));
    CHECK(suggestion["song"]["lengthText"] == Json("1:05"));
    CHECK(suggestion["song"]["artworkUrl"] == Json("/api/albums/a/cover?preset=small"));

    const Json recommendations = json(R"([
        {"public_id": "1", "source_type": "album", "source_id": "x", "target_type": "album", "target_id": "a", "targetTitle": "Voulez-Vous", "targetArtistName": "ABBA",
         "coverImageUrl": "/c", "position": 2},
        {"public_id": "2", "source_type": "artist", "source_id": "p", "sourceName": "ABBA", "target_type": "artist", "target_id": "q"},
        {"public_id": "3", "source_type": "album", "source_id": "x", "sourceName": "Arrival", "target_type": "album", "target_id": "b", "position": 1},
        {"public_id": "4", "source_type": "song", "source_id": "s", "target_type": "album", "target_id": "b"},
        {"public_id": "5", "source_type": "", "source_id": "x"}])");
    const Json sources = recommendationsBySource(recommendations.items());
    CHECK(all(sources, "title") == "Because you listened to Arrival Similar to ABBA s");
    CHECK(all(sources, "key") == "album:x artist:p song:s");
    CHECK(all(sources.at(0)["items"], "public_id") == "3 1");
    const Json &target = sources.at(0)["items"].at(1)["target"];
    CHECK(target["title"] == Json("Voulez-Vous"));
    CHECK(target["artists"].at(0)["name"] == Json("ABBA"));
    CHECK(target["artworkUrl"] == Json("/c"));
    CHECK(sources.at(1)["items"].at(0)["target"]["name"] == Json("q"));
}

TEST_CASE("the address of a genre is made of its name")
{
    CHECK(slugFromName("  Drum & Bass / Jungle ") == "drum-bass-jungle");
    CHECK(slugFromName("80s") == "80s");
    CHECK(slugFromName("Fado-") == "fado");
    CHECK(slugFromName("...").empty());
}

TEST_CASE("a choice of songs says how many and how long they are")
{
    const Json songs = *Json::parse(R"([{"length": 200}, {"length": 1060.4, "available": false}, {"available": false}])");
    CHECK(describeSongs(songs.items())["text"] == Json("3 songs · 21 min"));
    CHECK(describeSongs(songs.items())["playable"] == Json(true));
    CHECK(describeSongs({Json::object({{"length", 4300}})})["text"] == Json("1 song · 1h 12m"));
    CHECK(describeSongs({Json::object({{"length", 12}})})["text"] == Json("1 song · 1 min"));
    CHECK(describeSongs({songs.at(2)}) == Json::object({{"count", "1 song"}, {"text", "1 song"}, {"playable", false}}));
}
