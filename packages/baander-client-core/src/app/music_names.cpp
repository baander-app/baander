#include "baander/client/app/music_names.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/app/steps.h"
#include "baander/client/library/music.h"
#include "baander/client/library/music_tracks.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/settings/sidebar.h"

#include <algorithm>
#include <chrono>
#include <cstddef>
#include <cstdint>
#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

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
    routes.read("library.libraries", {.path = "/api/libraries", .families = {"libraries"}, .failure = "Libraries failed to load."});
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
        const std::chrono::minutes utcOffset(parameters.take("utcOffset").integer());
        return history([&loop, utcOffset](const Json::Array &entries) { return playsByPeriod(entries, loop.wallNow(), utcOffset); });
    });
    routes.read("activity.notPlayed", {.path = "/api/user/albums/not-played", .families = {"activity"}, .describeRow = describeRecent,
                                       .failure = "The albums could not be loaded."});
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

/** The most artists that the server gives in one answer. */
constexpr std::size_t kMostArtists = 100;

/** The server names the artists of an album without their ids, so the first one is looked for by the name. */
void findAlbumArtist(Steps &steps, const Json &given)
{
    const Json &album = given["album"];
    const std::string first = album["artists"].at(0)["name"].string();
    const std::string name = first.empty() ? album["artistName"].string() : first;
    const auto answered = [](const std::string &id) { return Json::object({{"publicId", id.empty() ? Json() : Json(id)}}); };
    if (name.empty()) return steps.end(answered({}));
    const Json parameters = Json::object({{"q", name}, {"limit", kMostArtists}});
    steps.ask(getRequest(withQuery("/api/artists/", parameters)), [&steps, name, answered](const Steps::Answer &answer) {
        steps.end(answer.transform([&](const Json &artists) {
            // Behind a full answer there may be another one with the name.
            return answered(artists.size() < kMostArtists ? artistNamed(name, artists.items()) : std::string());
        }));
    });
}

void addSongFacts(Registry &names)
{
    names.addOperation("music.describeSongs", [](const NamedCall &call, const Registry::Report &report) {
        report(NamedReply{.value = describeSongs(call.parameters["songs"].items())});
        return Connection();
    });
    names.addOperation("music.describeQueued", [](const NamedCall &call, const Registry::Report &report) {
        const auto count = [&call](const char *name) { return static_cast<std::size_t>(std::max<std::int64_t>(0, call.parameters[name].integer())); };
        report(NamedReply{.value = Json::object({{"message", addedText(count("added"), count("wanted"), "the queue")}})});
        return Connection();
    });
}

void addMediaTypes(Registry &names)
{
    names.addState("library.mediaTypes", [&names](const NamedCall &call, Registry::Report report) {
        // Clients build controls from the types, so only a changed list is worth a report. Which ones are filled is
        // known later than what to offer, so it is told to those that ask.
        const auto tell = [report = std::move(report), wantsFilled = call.parameters["filled"].boolean(),
                           told = std::make_shared<Json>()](const NamedOutcome &answer) {
            const Json libraries = answer ? answer->value : Json();
            const Json &rows = libraries["rows"];
            Json types = Json::object({{"types", offeredMediaTypes(rows)}});
            if (wantsFilled) {
                const bool isKnown = !rows.items().empty() || (answer && !libraries["loading"].boolean() && libraries["failure"].isNull());
                types.set("filled", isKnown ? filledMediaTypes(rows) : Json());
            }
            if (types == *told) return;
            *told = types;
            report(NamedReply{.value = Json::object({{"value", std::move(types)}})});
        };
        const NamedCall read{.commands = call.commands};
        return read.commands ? names.watch("library.libraries", read, tell) : names.call("library.libraries", read, tell);
    });
}

void addGenres(Registry &names)
{
    names.addAction("genres.slug", [](const NamedCall &call) -> NamedOutcome {
        return NamedReply{.value = Json::object({{"slug", slugFromName(call.parameters["name"].string())}})};
    });
}

} // namespace

void addMusicNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, loop);
    addTracks(names, loop, api);
    addSteps(names, loop, api, "library.albumArtist", findAlbumArtist);
    addSongFacts(names);
    addMediaTypes(names);
    addGenres(names);
}

} // namespace baander::client
