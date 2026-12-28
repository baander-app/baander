#include "baander/client/library/catalog.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/music.h"
#include "baander/client/library/playlists.h"

#include <algorithm>
#include <expected>
#include <initializer_list>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

using Make = Json (*)(const Json &row);
using Answers = std::vector<std::expected<Json, Failure>>;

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

Json tile(const char *kind, const Json &publicId, std::string title, std::string subtitle, std::string artworkUrl)
{
    return Json::object({{"kind", kind}, {"publicId", publicId.string()}, {"title", std::move(title)}, {"subtitle", std::move(subtitle)},
                         {"artworkUrl", std::move(artworkUrl)}});
}

/** The pictures of a page about one item that has at most one. */
Json onePicture(const std::string &url)
{
    return url.empty() ? Json::array() : Json::array({url});
}

std::string albumLine(const Json &album)
{
    return firstOf({artistNames(album["artists"]), yearOf(album), album["type"].string()});
}

std::string artistLine(const Json &artist)
{
    return firstOf({artist["disambiguation"].string(), artist["type"].string()});
}

Json albumTile(const Json &album) { return tile("album", album["publicId"], album["title"].string(), albumLine(album), imageOf(album)); }
Json artistTile(const Json &artist) { return tile("artist", artist["publicId"], artist["name"].string(), artistLine(artist), imageOf(artist)); }
Json movieTile(const Json &movie) { return tile("movie", movie["publicId"], movie["title"].string(), yearOf(movie), imageOf(movie)); }
Json seriesTile(const Json &series) { return tile("series", series["publicId"], series["name"].string(), series["overview"].string(), imageOf(series)); }

Json playlistTile(const Json &playlist)
{
    const std::string songs = countText(playlist["songCount"].integer(), "song", "songs");
    Json covers = artworkUrls(playlist);
    std::string first = covers.empty() ? std::string() : covers.at(0).string();
    return tile("playlist", playlist["publicId"], playlist["name"].string(), firstOf({playlist["description"].string(), songs}), std::move(first))
        .set("artworkUrls", std::move(covers));
}

Json track(const Json &song)
{
    const std::string artist = song["artistName"].string();
    const std::string album = song["albumName"].string();
    Json track = tile("song", song["publicId"], song["title"].string(), firstOf({artist, album}), artworkOf(song));
    return track.set("artistName", artist)
        .set("albumName", album)
        .set("albumId", song["albumId"].string())
        .set("length", song["length"].number())
        .set("available", song["available"].boolean(true));
}

/** What was played opens its album. A song without one opens itself. */
Json playedTile(const Json &played)
{
    const std::string album = played["albumPublicId"].string();
    const std::string song = played["songPublicId"].string();
    const std::string own = played["publicId"].string();
    const std::string albumTitle = played["albumTitle"].string();
    Json made = tile(album.empty() && !song.empty() ? "song" : "album", firstOf({album, song, own}),
                     firstOf({played["songTitle"].string(), albumTitle, own}), firstOf({played["artistName"].string(), albumTitle}), imageOf(played));
    return made.set("albumId", album).set("songId", song);
}

Json allOf(const Json &rows, Make make)
{
    Json made = Json::array();
    for (const Json &row : rows.items()) {
        if (row.isObject()) made.append(make(row));
    }
    return made;
}

/** Calls `done` once, with the `data` of every answer in the order of the paths. */
void readAll(Loop &loop, ApiClient &api, const std::vector<std::string> &paths, std::function<void(Answers)> done)
{
    struct Reading
    {
        std::size_t missing;
        Answers answers;
        std::function<void(Answers)> done;
    };
    const auto reading = std::make_shared<Reading>(paths.size(), Answers(paths.size()), std::move(done));
    const auto dataOf = [](const Json &answer) { return answer.contains("data") ? std::optional(answer["data"]) : std::nullopt; };
    for (std::size_t index = 0; index < paths.size(); ++index) {
        fetch(loop, api, getRequest(paths[index]), dataOf, [reading, index](std::expected<Json, Failure> answer) {
            reading->answers[index] = std::move(answer);
            if (--reading->missing == 0) reading->done(std::move(reading->answers));
        });
    }
}

/** An unreachable server says more than what else went wrong. */
std::optional<Failure> failureIn(const Answers &answers)
{
    std::optional<Failure> first;
    for (const auto &answer : answers) {
        if (answer) continue;
        if (!first || (isUnreachable(answer.error()) && !isUnreachable(*first))) first = answer.error();
    }
    return first;
}

struct Row
{
    const char *id;
    const char *title;
    std::string path;
    Make make;
    /** Covers and photos are square, and posters have two thirds of their height as their width. */
    const char *shape = "square";
};

void readRows(Loop &loop, ApiClient &api, std::vector<Row> rows, Catalog::Done done)
{
    std::vector<std::string> paths;
    for (const Row &row : rows) paths.push_back(row.path);
    readAll(loop, api, paths, [rows = std::move(rows), done = std::move(done)](const Answers &answers) {
        CatalogPage page{.value = Json::array(), .failure = failureIn(answers)};
        for (std::size_t index = 0; index < rows.size(); ++index) {
            if (!answers[index]) continue;
            Json items = allOf(*answers[index], rows[index].make);
            if (items.empty()) continue;
            page.value.append(Json::object({{"id", rows[index].id}, {"title", rows[index].title}, {"shape", rows[index].shape}, {"items", std::move(items)}}));
        }
        done(std::move(page));
    });
}

Json opened(std::string title, std::string subtitle, std::string description, Json pictures, Json tracks, Json albums = Json::array())
{
    return Json::object({{"title", std::move(title)}, {"subtitle", std::move(subtitle)}, {"description", std::move(description)},
                         {"artworkUrls", std::move(pictures)}, {"tracks", std::move(tracks)}, {"albums", std::move(albums)}});
}

Json openedAlbum(const Answers &answers)
{
    const Json &album = *answers[0];
    Json tracks = allOf(album["songs"], track);
    const std::string cover = imageOf(album);
    if (album.contains("coverImage")) {
        for (Json &song : tracks.mutableItems()) song.set("artworkUrl", cover);
    }
    return opened(album["title"].string(), albumLine(album), album["label"].string(), onePicture(cover), std::move(tracks));
}

Json openedPlaylist(const Answers &answers)
{
    const Json &playlist = *answers[0];
    Json tracks = allOf(playlist["songs"], track);
    const std::string songs = countText(static_cast<std::int64_t>(tracks.size()), "song", "songs");
    return opened(playlist["name"].string(), songs, playlist["description"].string(), artworkUrls(playlist), std::move(tracks));
}

Json openedSong(const Answers &answers)
{
    Json song = track(*answers[0]);
    const std::string album = song["artistName"].string().empty() ? std::string() : song["albumName"].string();
    return opened(song["title"].string(), song["subtitle"].string(), album, onePicture(song["artworkUrl"].string()), Json::array({song}));
}

Json openedArtist(const Answers &answers)
{
    const Json &artist = *answers[0];
    return opened(artist["name"].string(), firstOf({artistLine(artist), "Artist"}), {}, onePicture(imageOf(artist)), allOf(*answers[2], track),
                  allOf(*answers[1], albumTile));
}

} // namespace

void Catalog::home(Done done)
{
    readRows(loop_, api_, {
        {"recentlyPlayed", "Recently played", "/api/user/recent?mediaType=music&limit=20", playedTile},
        {"recentlyAdded", "Recently added", "/api/albums/?sort=added&order=desc&limit=20", albumTile},
        {"notPlayed", "Not played in a while", "/api/user/albums/not-played", playedTile},
        {"favourites", "Favourites", "/api/user/albums/loved?page=1&limit=20", albumTile},
    }, std::move(done));
}

void Catalog::grid(std::string_view kind, Done done)
{
    std::string path = "/api/albums/?sort=title&order=asc&limit=100";
    Make make = albumTile;
    if (kind == "artists") {
        path = "/api/artists/?sort=name&order=asc&limit=100";
        make = artistTile;
    } else if (kind == "playlists") {
        path = "/api/playlists/?limit=100&offset=0";
        make = playlistTile;
    }
    readAll(loop_, api_, {std::move(path)}, [make, done = std::move(done)](const Answers &answers) {
        done({.value = answers[0] ? allOf(*answers[0], make) : Json::array(), .failure = failureIn(answers)});
    });
}

void Catalog::search(std::string_view words, Done done)
{
    const std::string found = "?q=" + percentEncoded(words) + "&limit=20";
    readRows(loop_, api_, {
        {"albums", "Albums", "/api/albums/" + found + "&sort=title&order=asc", albumTile},
        {"artists", "Artists", "/api/artists/" + found + "&sort=name&order=asc", artistTile},
        {"songs", "Songs", "/api/songs/" + found + "&sort=title&order=asc", track},
        {"movies", "Movies", "/api/movies/" + found, movieTile, "poster"},
        {"series", "Series", "/api/tv/series" + found, seriesTile, "poster"},
    }, std::move(done));
}

void Catalog::item(std::string_view kind, std::string_view publicId, Done done)
{
    const std::string id = percentEncoded(publicId);
    std::vector<std::string> paths{"/api/albums/" + id};
    Json (*open)(const Answers &) = openedAlbum;
    if (kind == "playlist") {
        paths = {"/api/playlists/" + id};
        open = openedPlaylist;
    } else if (kind == "song") {
        paths = {"/api/songs/" + id};
        open = openedSong;
    } else if (kind == "artist") {
        const std::string byTitle = "&limit=100&sort=title&order=asc";
        paths = {"/api/artists/" + id, "/api/albums/?artistId=" + id + byTitle, "/api/songs/?artistId=" + id + byTitle};
        open = openedArtist;
    }
    readAll(loop_, api_, paths, [open, done = std::move(done)](const Answers &answers) {
        auto failure = failureIn(answers);
        done(failure ? CatalogPage{.failure = std::move(failure)} : CatalogPage{.value = open(answers)});
    });
}

} // namespace baander::client
