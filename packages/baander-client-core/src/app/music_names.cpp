#include "baander/client/app/music_names.h"

#include "baander/client/base/text.h"
#include "baander/client/library/favorites.h"
#include "baander/client/library/music.h"
#include "baander/client/library/music_tracks.h"
#include "baander/client/library/named_routes.h"

#include <chrono>
#include <memory>
#include <optional>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** Takes a parameter that is for the client and not for the server. */
Json take(Json &parameters, std::string_view name)
{
    Json value = parameters[name];
    parameters.remove(name);
    return value;
}

ResourceRequest history(std::function<Json::Array(const Json::Array &)> arrange)
{
    return {
        .path = "/api/activity/history",
        .parts = Parts::Offset,
        .size = 50,
        .families = {"activity"},
        .describeRow = describePlay,
        .arrange = std::move(arrange),
        .failure = "Could not load your listening activity.",
        .moreFailure = "Could not load more activity.",
    };
}

void addReads(NamedRoutes &routes, Loop &loop)
{
    routes.read("library.songs", {.path = "/api/songs/", .parts = Parts::Cursor, .families = {"catalog"}, .describeRow = describeSong,
                                  .failure = "Could not load songs.", .moreFailure = "Could not load more songs."});
    routes.read("library.song", {.path = "/api/songs/{publicId}", .families = {"catalog"}, .describeValue = describeSongPage,
                                 .failure = "Could not load the song."});
    routes.read("library.album", {.path = "/api/albums/{publicId}", .families = {"catalog"}, .describeValue = describeAlbumPage,
                                  .failure = "Could not load the album."});
    routes.read("library.albumDuplicates", [](Json &parameters) -> ResourceRequest {
        return {
            .path = "/api/albums/{publicId}/duplicates",
            .families = {"catalog"},
            .arrange = [id = parameters["publicId"].string()](const Json::Array &groups) { return duplicatesOf(id, groups); },
        };
    });
    routes.read("library.artist", {.path = "/api/artists/{publicId}", .families = {"catalog"}, .describeValue = describeArtistPage,
                                   .failure = "Could not load the artist."});
    // The server does not announce when it links an artist to a person.
    routes.read("library.artistPerson", {.path = "/api/artists/{publicId}/person", .families = {"catalog"}, .sampleEvery = seconds(30)});
    routes.read("library.timeline", {.path = "/api/albums/", .parameters = Json::object({{"sort", "year"}, {"order", "asc"}}), .parts = Parts::Page,
                                     .whole = true, .families = {"catalog"}, .describeRow = describeAlbum, .arrange = decadesOf,
                                     .failure = "Could not load albums."});
    routes.read("library.playlists", {.path = "/api/playlists/", .parts = Parts::Offset, .families = {"playlists"}, .describeRow = describePlaylist,
                                      .failure = "Playlists could not be loaded."});
    routes.read("radio.starred", {.path = "/api/radio/starred", .families = {"radio"}, .failure = "Your starred stations could not be loaded."});

    routes.read("recommendations.forYou", [](Json &) -> ResourceRequest {
        return {
            .path = "/api/recommendations/for-you",
            .families = {"recommendations"},
            .describeRow = describeSuggestion,
            .arrange = [](const Json::Array &suggestions) {
                Json::Array songs = suggestions;
                std::erase_if(songs, [](const Json &suggestion) { return suggestion["song"]["publicId"].string().empty(); });
                return songs;
            },
            .failure = "Recommendations could not be loaded.",
        };
    });
    routes.read("recommendations.bySource", {.path = "/api/recommendations/", .families = {"recommendations"}, .arrange = recommendationsBySource,
                                             .failure = "Could not load recommendations."});

    routes.read("activity.history", history(musicPlays));
    routes.read("activity.periods", [&loop](Json &parameters) {
        const std::chrono::minutes utcOffset(take(parameters, "utcOffset").integer());
        return history([&loop, utcOffset](const Json::Array &entries) { return playsByPeriod(entries, loop.wallNow(), utcOffset); });
    });
    routes.read("activity.recent", [](Json &parameters) -> ResourceRequest {
        // The answer for every other kind leaves out the names and ids of movies.
        const bool movies = parameters["mediaType"].string() == "movies";
        if (movies) parameters.remove("mediaType");
        return {
            .path = movies ? "/api/user/movies/recent" : "/api/user/recent",
            .families = {"activity"},
            .describeRow = describeRecent,
            .failure = "Recent items could not be loaded.",
        };
    });
}

void addFavorites(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    const auto favorites = std::make_shared<Favorites>(loop, api);
    routes.read("favorites.state", [](Json &parameters) {
        const std::string kind = take(parameters, "kind").string();
        return Favorites::one(kind, take(parameters, "publicId").string());
    }, [favorites](const Json &parameters, Resource &resource, Scope &scope) {
        favorites->follow(parameters["kind"].string(), parameters["publicId"].string(), resource, scope);
    });
    for (const auto &[kind, describe] : {std::pair("song", describeSong), std::pair("album", describeAlbum), std::pair("artist", describeArtist)}) {
        ResourceRequest request = Favorites::all(kind);
        request.describeRow = describe;
        routes.read("favorites." + std::string(kind) + 's', [request](Json &) { return request; },
                    [favorites, kind = std::string(kind)](const Json &, Resource &resource, Scope &scope) { favorites->follow(kind, "", resource, scope); });
    }
    names.addOperation("favorites.set", [favorites](const NamedCall &call, const Registry::Report &report) {
        const Json &parameters = call.parameters;
        favorites->set(parameters["kind"].string(), parameters["publicId"].string(), parameters["favorite"].boolean(true),
                       [report](std::expected<bool, Failure> outcome) {
            if (!outcome) return report(std::unexpected(std::move(outcome.error())));
            report(NamedReply{.value = Json::object({
                {"favorite", *outcome}, {"message", *outcome ? "Added to Favorites." : "Removed from Favorites."}})});
        });
        return Connection();
    });
}

std::optional<MusicChoice::What> whatOf(const std::string &kind)
{
    using What = MusicChoice::What;
    if (kind == "song") return What::Song;
    if (kind == "album") return What::Album;
    if (kind == "artist") return What::Artist;
    if (kind == "songs") return What::Songs;
    return {};
}

void addTracks(Registry &names, Loop &loop, ApiClient &api)
{
    names.addOperation("music.tracks", [tracks = std::make_shared<MusicTracks>(loop, api)](const NamedCall &call, const Registry::Report &report) {
        const Json &parameters = call.parameters;
        const auto what = whatOf(parameters["kind"].string());
        if (!what) {
            report(std::unexpected(failure("missing_parameter", "The parameter kind is missing.")));
            return Connection();
        }
        MusicChoice choice{
            .what = *what,
            .item = parameters["item"],
            .songs = parameters["songs"].items(),
            .name = parameters["name"].string(),
            .sourceId = parameters["sourceId"].string(),
            .from = parameters["from"],
            .index = {},
            .songId = parameters["songId"].string(),
            .shuffled = parameters["shuffle"].boolean(),
            .queued = parameters["queue"].boolean(),
        };
        if (const auto index = parameters["index"].maybeInteger()) choice.index = static_cast<std::size_t>(*index);
        return tracks->collect(std::move(choice), [report](std::expected<Json, Failure> outcome) {
            if (!outcome) return report(std::unexpected(std::move(outcome.error())));
            report(NamedReply{.value = std::move(*outcome)});
        });
    });
}

void addGenres(Registry &names, Loop &loop, ApiClient &api)
{
    names.addAction("genres.slug", [](const NamedCall &call) -> NamedOutcome {
        return NamedReply{.value = Json::object({{"slug", slugFromName(call.parameters["name"].string())}})};
    });
    names.addOperation("genres.create", [&loop, &api](const NamedCall &call, const Registry::Report &report) {
        const auto given = [&call](const char *name) {
            const std::string text = call.parameters[name].string();
            return Json(std::string(trimmed(text))).maybeString();
        };
        const auto name = given("name");
        const auto slug = given("slug");
        if (!name || !slug) {
            report(std::unexpected(failure("missing_parameter", "Name and slug are required.")));
            return Connection();
        }
        Json genre = Json::object({{"name", *name}, {"slug", *slug}});
        genre.setPresent("mbid", given("mbid"));
        const auto asked = api.send(jsonRequest("POST", "/api/genres/", genre), [&loop, report](const ApiAnswer &answer) {
            if (answer.ok()) return report(NamedReply{.value = answer.json()["data"]});
            Failure refused = failureOf(answer, loop.wallNow());
            if (!refused.explained) refused.message = "Failed to create genre.";
            report(std::unexpected(std::move(refused)));
        });
        return api.cancelAtEnd(asked);
    });
}

} // namespace

void addMusicNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, loop);
    addFavorites(names, routes, loop, api);
    addTracks(names, loop, api);
    addGenres(names, loop, api);
}

} // namespace baander::client
