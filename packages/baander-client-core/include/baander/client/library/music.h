#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

#include <chrono>
#include <string>
#include <string_view>

namespace baander::client {

/** The address of the picture that an album, an artist, a movie, a series or a play comes with: its cover, photo or poster. */
std::string imageOf(const Json &item);

/**
 * What a queue holds of a song. `from` is the album or the list the song was chosen in: it has the
 * `artistName`, `artistId`, `albumName`, `albumId`, `albumLanguage`, `artworkUrl` and `year` of a song
 * that does not say them itself. Its cover goes before the one a song is described with.
 */
Json trackFromSong(const Json &song, const Json &from = {});
/**
 * The address of the cover of a song or of a track in a queue. Most answers name only the album, whose cover
 * has an address of its own; one that has a `coverImage` of null says that there is none.
 */
std::string artworkOf(const Json &track);

/**
 * These add to what the server says of an item. A row of a list gets what a row shows, and the one item
 * of a page also `facts`: what is known of it, as `code`, `label` and `value` in the order to show them.
 */
/** `artworkUrl`, the cover of its album or nothing when it has none, `lengthText` and `bitrateText`. */
void describeSong(Json &song);
/**
 * What came of adding `wanted` songs to `place`, such as a playlist's name or `the queue`, which had all but `added` of
 * them already.
 */
std::string addedText(std::size_t added, std::size_t wanted, const std::string &place);
/**
 * What a choice of songs says: `count`, how many they are, `text`, also how long, and `playable`, whether one of them can
 * be played.
 */
Json describeSongs(const Json::Array &songs);
void describeSongPage(Json &song);
/** `artistName`, the names of all its artists, and `artworkUrl`. */
void describeAlbum(Json &album);
/** Also describes its songs. `playable` says whether one of them can be played. */
void describeAlbumPage(Json &album);
/** The id of the one artist among these with exactly this name; empty when none or several have it. */
std::string artistNamed(const std::string &name, const Json::Array &artists);
/** `artworkUrl`. */
void describeArtist(Json &artist);
void describeArtistPage(Json &artist);

/** Every album of `groups` of similar ones once, the one with this id first. */
Json::Array duplicatesOf(const std::string &albumId, const Json::Array &groups);
/** `[{label, years: [{label, albums}]}]` with the newest first. Albums without a year come last. */
Json::Array decadesOf(const Json::Array &albums);

/**
 * An entry of the listening history gets its `song`, its `album`, `playedAt` and `playsText`. The song has
 * no `publicId` when the member may not see it any more.
 */
void describePlay(Json &entry);
/** The entries about music, each once: a play between two reads moves the ones before it to the next part. */
Json::Array musicPlays(const Json::Array &entries);
/**
 * The same in periods, `[{label, items}]`, from today on back. `utcOffset` is that of the member's clock;
 * a week begins on Sunday.
 */
Json::Array playsByPeriod(const Json::Array &entries, WallTime now, std::chrono::minutes utcOffset);

/**
 * What was played last in a kind of media gets `title`, `subtitle`, `artworkUrl`, and `openKind` (`album`,
 * `song` or `movie`) with `openId`, both empty when there is nothing to open.
 */
void describeRecent(Json &item);

/** A suggested song gets the names a song of the library has. */
void describeSuggestion(Json &suggestion);
/** Recommendations by the item they come from: `[{key, title, items}]`, each item with the `target` it recommends. */
Json::Array recommendationsBySource(const Json::Array &recommendations);

/** `Dansk pop` as `dansk-pop`, for the address of a genre. */
std::string slugFromName(std::string_view name);

} // namespace baander::client
