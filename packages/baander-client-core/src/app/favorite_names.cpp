#include "baander/client/app/favorite_names.h"

#include "baander/client/app/named_changes.h"
#include "baander/client/library/favorites.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/music.h"
#include "baander/client/library/named_routes.h"

#include <initializer_list>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

void addFavoriteNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    const auto favorites = std::make_shared<Favorites>(loop, api);
    routes.read("favorites.state", [](Json &parameters) {
        const Json item = std::exchange(parameters, Json::object());
        return Favorites::one(item["kind"].string(), item["publicId"].string());
    }, {.follow = [favorites](const Json &parameters, Resource &resource, Scope &scope) {
        favorites->follow(parameters["kind"].string(), parameters["publicId"].string(), resource, scope);
    }});
    const std::initializer_list<std::pair<const char *, void (*)(Json &)>> kinds{
        {"song", describeSong}, {"album", describeAlbum}, {"artist", describeArtist}, {"movie", describeMovie}};
    for (const auto &[kind, describe] : kinds) {
        ResourceRequest request = Favorites::all(kind);
        request.describeRow = describe;
        routes.read("favorites." + std::string(kind) + 's', request, {.follow = [favorites, kind = std::string(kind)](const Json &, Resource &resource, Scope &scope) {
            favorites->follow(kind, "", resource, scope);
        }});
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
    addChange(names, "favorites.setAll", {"kind", "publicIds"}, [favorites](const Json &given, OwnChanges::Report report) {
        favorites->setAll(given["kind"].string(), textsOf(given["publicIds"]), given["favorite"].boolean(true), std::move(report));
    });
}

} // namespace baander::client
