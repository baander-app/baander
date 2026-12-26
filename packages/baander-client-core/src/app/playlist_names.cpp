#include "baander/client/app/playlist_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/playlists.h"
#include "baander/client/library/resource.h"

#include <algorithm>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

std::vector<std::string> idsOf(const Json &list)
{
    std::vector<std::string> ids;
    for (const Json &id : list.items()) {
        if (auto text = id.maybeString()) ids.push_back(std::move(*text));
    }
    return ids;
}

std::string textOf(const Json &parameters, const char *name)
{
    return parameters[name].string();
}

void addReads(NamedRoutes &routes, const std::shared_ptr<Playlists> &playlists)
{
    const ReadRules rules{.follow = [playlists](const Json &, Resource &resource, Scope &scope) { playlists->follow(resource, scope); }};
    routes.read("library.playlists", [](Json &parameters) -> ResourceRequest {
        return {
            .path = "/api/playlists/",
            .parts = Parts::Offset,
            .whole = parameters.take("all").boolean(),
            .families = {"playlists"},
            .describeRow = [viewer = parameters.take("viewer").string()](Json &playlist) { describePlaylist(playlist, viewer); },
            .failure = "Could not load playlists.",
        };
    }, rules);
    routes.read("library.playlist", [](Json &parameters) -> ResourceRequest {
        return {
            .path = "/api/playlists/{publicId}",
            .families = {"playlists"},
            .describeValue = [viewer = parameters.take("viewer").string()](Json &playlist) { describePlaylistPage(playlist, viewer); },
            .failure = "Could not load the playlist.",
        };
    }, rules);
}

} // namespace

void addPlaylistNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto playlists = std::make_shared<Playlists>(loop, api);
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, playlists);
    names.addState("playlists.rules", [](const NamedCall &, const Registry::Report &report) {
        report(NamedReply{.value = toJson(ResourceState{.value = playlistRules()})});
        return Connection();
    });

    addChange(names, "playlists.create", {}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->create({
            .name = textOf(given, "name"),
            .description = textOf(given, "description"),
            .isSmart = given["isSmart"].boolean(),
            .rules = given["smartRules"].items(),
            .songs = idsOf(given["songIds"]),
        }, std::move(report));
    });
    addChange(names, "playlists.update", {"publicId"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->update(textOf(given, "publicId"), given, std::move(report));
    });
    addChange(names, "playlists.delete", {"publicId"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->remove(textOf(given, "publicId"), std::move(report));
    });
    addChange(names, "playlists.addSongs", {"publicId", "songIds"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->addSongs(textOf(given, "publicId"), idsOf(given["songIds"]), std::move(report));
    });
    addChange(names, "playlists.removeSongs", {"publicId", "songIds"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->removeSongs(textOf(given, "publicId"), idsOf(given["songIds"]), std::move(report));
    });
    addChange(names, "playlists.restoreSongs", {"publicId", "songIds", "order"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->restoreSongs(textOf(given, "publicId"), idsOf(given["songIds"]), idsOf(given["order"]), std::move(report));
    });
    addChange(names, "playlists.moveSongs", {"publicId", "songIds", "order"}, [playlists](const Json &given, OwnChanges::Report report) {
        const std::vector<std::string> before = idsOf(given["order"]);
        const auto gap = static_cast<std::size_t>(std::max<std::int64_t>(0, given["gap"].integer()));
        const std::vector<std::string> after = movedTogether(before, idsOf(given["songIds"]), gap);
        if (after == before) return report(Json::object({{"message", ""}}));
        playlists->reorder(textOf(given, "publicId"), after, textOf(given, "expectedRevision"), std::move(report));
    });
    addChange(names, "playlists.reorder", {"publicId", "songIds"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->reorder(textOf(given, "publicId"), idsOf(given["songIds"]), textOf(given, "expectedRevision"), std::move(report));
    });
    addChange(names, "playlists.addCollaborator", {"publicId"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->addCollaborator(textOf(given, "publicId"), textOf(given, "userPublicId"), std::move(report));
    });
    addChange(names, "playlists.removeCollaborator", {"publicId", "userPublicId"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->removeCollaborator(textOf(given, "publicId"), textOf(given, "userPublicId"), std::move(report));
    });
    addChange(names, "playlists.leave", {"publicId", "viewer"}, [playlists](const Json &given, OwnChanges::Report report) {
        playlists->leave(textOf(given, "publicId"), textOf(given, "viewer"), std::move(report));
    });
}

} // namespace baander::client
