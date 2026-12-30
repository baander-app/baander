#include "baander/client/library/search_kinds.h"

#include "baander/client/library/media_facts.h"
#include "baander/client/library/music.h"
#include "baander/client/settings/sidebar.h"

#include <algorithm>
#include <array>
#include <initializer_list>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** A row of a TV has room for this many, and another word finds what is not among them. */
constexpr int kMost = 20;

std::string firstOf(std::initializer_list<std::string> texts)
{
    const auto found = std::ranges::find_if_not(texts, &std::string::empty);
    return found == texts.end() ? std::string() : *found;
}

std::string yearOf(const Json &item)
{
    const auto year = item["year"].maybeInteger();
    return year ? std::to_string(*year) : std::string();
}

Json tile(const char *kind, const Json &item, const char *title, std::string subtitle, std::string artworkUrl)
{
    return Json::object({{"kind", kind}, {"publicId", item["publicId"].string()}, {"title", item[title].string()}, {"subtitle", std::move(subtitle)},
                         {"artworkUrl", std::move(artworkUrl)}});
}

void describeFoundAlbum(Json &album)
{
    album = tile("album", album, "title", firstOf({artistNames(album["artists"]), yearOf(album), album["type"].string()}), imageOf(album));
}

void describeFoundArtist(Json &artist) { artist = tile("artist", artist, "name", artist["disambiguation"].string(), imageOf(artist)); }
void describeFoundMovie(Json &movie) { movie = tile("movie", movie, "title", yearOf(movie), imageOf(movie)); }
void describeFoundSeries(Json &series) { series = tile("series", series, "name", series["overview"].string(), imageOf(series)); }

void describeFoundSong(Json &song)
{
    const std::string artist = song["artistName"].string();
    const std::string album = song["albumName"].string();
    Json found = tile("song", song, "title", firstOf({artist, album}), artworkOf(song));
    found.set("artistName", artist).set("albumName", album).set("albumId", song["albumId"].string())
        .set("length", song["length"].number()).set("available", song["available"].boolean(true));
    song = std::move(found);
}

/** The stations come last, because those of a whole country have nearly every word. */
constexpr auto kKinds = std::to_array<SearchedKind>({
    {"albums", "Albums", "album", "square", "music", "library.albums", "title", describeFoundAlbum},
    {"artists", "Artists", "artist", "square", "music", "library.artists", "name", describeFoundArtist},
    {"songs", "Songs", "song", "square", "music", "library.songs", "title", describeFoundSong},
    {"movies", "Movies", "movie", "poster", "movies", "movies.list", "", describeFoundMovie},
    {"series", "Series", "series", "poster", "tv", "series.list", "", describeFoundSeries},
    {"shows", "Podcasts", "show", "square", "podcasts", "podcasts.shows", "", nullptr},
    {"episodes", "Podcast episodes", "episode", "square", "podcasts", "podcasts.episodes", "", nullptr},
    {"books", "Audiobooks", "book", "square", "audiobooks", "audiobooks.books", "", nullptr},
    {"authors", "Authors", "author", "square", "audiobooks", "audiobooks.authors", "", nullptr},
    {"bookSeries", "Audiobook series", "bookSeries", "square", "audiobooks", "audiobooks.series", "", nullptr},
    {"stations", "Radio stations", "station", "station", "", "radio.stations", "", nullptr},
});

} // namespace

const SearchedKind *searchedKind(std::string_view id)
{
    const auto kind = std::ranges::find(kKinds, id, [](const SearchedKind &one) { return std::string_view(one.id); });
    return kind == kKinds.end() ? nullptr : &*kind;
}

Json::Array searchedKinds(const Json &libraries)
{
    const Json filled = filledMediaTypes(libraries);
    const auto isFilled = [&filled](std::string_view media) {
        return std::ranges::any_of(filled.items(), [media](const Json &type) { return type.string() == media; });
    };
    Json::Array kinds;
    for (const SearchedKind &kind : kKinds) {
        if (!libraries.isNull() && *kind.media != '\0' && !isFilled(kind.media)) continue;
        kinds.push_back(Json::object({{"id", kind.id}, {"title", kind.title}, {"kind", kind.kind}, {"shape", kind.shape}}));
    }
    return kinds;
}

Json searchedList(const SearchedKind &kind, const std::string &words)
{
    Json parameters = Json::object({{"q", words}, {"limit", kMost}});
    if (*kind.sort != '\0') parameters.set("sort", kind.sort).set("order", "asc");
    return parameters;
}

} // namespace baander::client
