#include "baander/client/library/search.h"

#include "baander/client/base/text.h"
#include "baander/client/library/music.h"
#include "baander/client/library/named_routes.h"

#include <string>

namespace baander::client {

namespace {

const char *const kFailure = "Could not search music. Try again.";

} // namespace

MusicSearch::MusicSearch(Loop &loop, ApiClient &api, LiveUpdates &live)
    : artists_(loop, api, live), albums_(loop, api, live), songs_(loop, api, live)
{
    for (Resource *part : {&artists_, &albums_, &songs_}) scope_.connect(part->changed, [this] { changed(); });
}

void MusicSearch::open(const Json &parameters)
{
    const std::string words(trimmed(parameters["q"].string()));
    const auto read = [&](Resource &part, const char *name, const std::string &path, void (*describe)(Json &)) {
        part.open({
            .path = words.empty() ? std::string() : path,
            .parameters = Json::object({{"q", words}, {"limit", parameters[name].integer(20)}}),
            .families = {"catalog"},
            .describeRow = describe,
            .failure = kFailure,
        });
    };
    read(artists_, "artists", "/api/artists/", describeArtist);
    read(albums_, "albums", "/api/albums/", describeAlbum);
    read(songs_, "songs", "/api/songs/", describeSong);
}

void MusicSearch::tell(WatchCommand command)
{
    for (Resource *part : {&artists_, &albums_, &songs_}) client::tell(*part, command);
}

ResourceState MusicSearch::state() const
{
    ResourceState state;
    std::int64_t total = 0;
    for (const Resource *part : {&artists_, &albums_, &songs_}) {
        state.loading = state.loading || part->state().loading;
        state.outdated = state.outdated || part->state().outdated;
        state.newerHeld = state.newerHeld || part->state().newerHeld;
        if (!state.failure) state.failure = part->state().failure;
        total += static_cast<std::int64_t>(part->state().rows.size());
    }
    state.total = total;
    state.value = Json::object({{"artists", artists_.state().rows}, {"albums", albums_.state().rows}, {"songs", songs_.state().rows}});
    return state;
}

ResourceRequest movieSearch()
{
    return {
        .path = "/api/movies/search",
        .families = {"catalog"},
        .describeValue = [](Json &found) {
            for (const char *name : {"movies", "people", "franchises", "collections"}) {
                if (!found[name].isArray()) found.set(name, Json::array());
            }
            for (const char *name : {"people", "franchises", "collections"}) {
                for (Json &item : found.member(name).mutableItems()) {
                    const Json &count = item["count"].isNull() ? item["movieCount"] : item["count"];
                    item.set("countText", countText(count.integer(), "movie", "movies"));
                }
            }
        },
        .sampleEvery = seconds(30),
        .failure = "Could not search movies. Try again.",
    };
}

} // namespace baander::client
