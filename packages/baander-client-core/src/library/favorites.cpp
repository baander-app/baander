#include "baander/client/library/favorites.h"

#include "baander/client/base/url.h"

#include <algorithm>
#include <array>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

struct Kind
{
    std::string_view name;
    std::string_view list;
    /** Takes the ids as `ids`. */
    std::string_view state;
    const char *ids;
    /** The id of one item follows. */
    std::string_view one;
};

constexpr auto kKinds = std::to_array<Kind>({
    {"song", "/api/user/songs/loved", "/api/user/songs/loved/state", "songIds", "/api/user/songs/loved/"},
    {"album", "/api/user/albums/loved", "/api/user/albums/loved/state", "albumIds", "/api/user/albums/loved/"},
    {"artist", "/api/user/artists/loved", "/api/user/artists/loved/state", "artistIds", "/api/user/artists/loved/"},
    {"movie", "/api/user/movies/loved", "/api/user/movies/loved/state", "movieIds", "/api/user/movies/loved/"},
});

const Kind *kindOf(std::string_view name)
{
    const auto found = std::ranges::find(kKinds, name, &Kind::name);
    return found == kKinds.end() ? nullptr : &*found;
}

} // namespace

ResourceRequest Favorites::one(const std::string &kind, const std::string &publicId)
{
    const Kind *known = publicId.empty() ? nullptr : kindOf(kind);
    if (known == nullptr) return {};
    return {
        .path = std::string(known->state),
        .parameters = Json::object({{known->ids, publicId}}),
        .families = {"activity"},
        // The answer has the ids it was asked for as its members.
        .describeValue = [publicId](Json &value) {
            if (!value.contains("favorite")) value = Json::object({{"publicId", publicId}, {"favorite", value[publicId]}});
        },
        .failure = "Could not load your favorites.",
    };
}

ResourceRequest Favorites::all(const std::string &kind)
{
    const Kind *known = kindOf(kind);
    if (known == nullptr) return {};
    return {
        .path = std::string(known->list),
        .parts = Parts::Page,
        .size = 48,
        .families = {"activity"},
        .failure = "Could not load your favorite " + kind + "s.",
    };
}

void Favorites::set(const std::string &kind, const std::string &publicId, bool favorite, Report report)
{
    const Kind *known = kindOf(kind);
    if (known == nullptr || publicId.empty()) {
        return report(std::unexpected(failure("missing_parameter", "The parameter kind or publicId is missing.")));
    }
    const std::string path = std::string(known->one) + percentEncoded(publicId);
    ApiRequest request = jsonRequest("PUT", path, Json::object());
    if (!favorite) {
        request = {};
        request.method = "DELETE";
        request.path = path;
    }
    const Change change{.kind = kind, .publicId = publicId, .favorite = favorite};
    saving_(change);
    api_.send(std::move(request), scope_.callback([this, change, report = std::move(report)](const ApiAnswer &answer) {
        saved_(change, answer.ok());
        if (answer.ok()) return report(change.favorite);
        Failure refused = failureOf(answer, loop_.wallNow());
        if (!refused.explained) refused.message = "Could not update Favorites. Try again.";
        report(std::unexpected(std::move(refused)));
    }));
}

void Favorites::follow(const std::string &kind, const std::string &publicId, Resource &resource, Scope &scope)
{
    const auto concerns = [kind, publicId](const Change &change) {
        return change.kind == kind && (publicId.empty() || change.publicId == publicId);
    };
    scope.connect(saving_, [concerns, &resource](const Change &change) {
        if (concerns(change)) resource.setHeld(true);
    });
    scope.connect(saved_, [concerns, &resource, isList = publicId.empty()](const Change &change, bool saved) {
        if (!concerns(change)) return;
        resource.setHeld(false);
        if (!saved) return;
        // An answer that is still on its way may have been given before the change.
        if (resource.state().loading) return resource.retry();
        if (isList) return resource.refresh();
        resource.merge(Json::object({{"publicId", change.publicId}, {"favorite", change.favorite}}));
    });
}

} // namespace baander::client
