#include "baander/client/app/lyrics_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/library/lyrics.h"
#include "baander/client/library/named_routes.h"

#include <memory>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** The server's ids of results are numbers. */
std::string idOf(const Json &value)
{
    return value.isInteger() ? value.dump() : value.string();
}

} // namespace

void addLyricsNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto finder = std::make_shared<LyricsFinder>(loop, api);
    NamedRoutes routes(names, loop, api, live);
    routes.read("lyrics.song", {.path = "/api/songs/{publicId}/lyrics", .families = {"lyrics"}, .describeValue = describeLyrics, .failure = "Could not load lyrics."},
                {.follow = [finder](const Json &, Resource &resource, Scope &scope) { finder->follow(resource, scope); }});
    names.addOperation("lyrics.search", [finder](const NamedCall &call, const Registry::Report &report) {
        return finder->search(call.parameters["q"].string(), [report](std::expected<Json, Failure> outcome) {
            if (!outcome) return report(std::unexpected(std::move(outcome.error())));
            report(NamedReply{.value = std::move(*outcome)});
        });
    });
    addChange(names, "lyrics.fetch", {"publicId"}, [finder](const Json &given, OwnChanges::Report report) {
        finder->fetch(given["publicId"].string(), std::move(report));
    });
    addChange(names, "lyrics.apply", {"resultId", "songPublicId"}, [finder](const Json &given, OwnChanges::Report report) {
        finder->apply(idOf(given["resultId"]), given["songPublicId"].string(), std::move(report));
    });
}

} // namespace baander::client
