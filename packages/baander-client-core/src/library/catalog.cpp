#include "baander/client/library/catalog.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/music.h"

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

std::string albumLine(const Json &album)
{
    return firstOf({artistNames(album["artists"]), yearOf(album), album["type"].string()});
}

Json albumTile(const Json &album) { return tile("album", album["publicId"], album["title"].string(), albumLine(album), imageOf(album)); }
Json artistTile(const Json &artist) { return tile("artist", artist["publicId"], artist["name"].string(), artist["disambiguation"].string(), imageOf(artist)); }
Json movieTile(const Json &movie) { return tile("movie", movie["publicId"], movie["title"].string(), yearOf(movie), imageOf(movie)); }
Json seriesTile(const Json &series) { return tile("series", series["publicId"], series["name"].string(), series["overview"].string(), imageOf(series)); }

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

} // namespace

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

} // namespace baander::client
