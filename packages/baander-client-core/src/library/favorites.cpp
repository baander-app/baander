#include "baander/client/library/favorites.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"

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
    /** What a sentence calls it. */
    std::string_view word;
};

constexpr auto kKinds = std::to_array<Kind>({
    {"song", "/api/user/songs/loved", "/api/user/songs/loved/state", "songIds", "/api/user/songs/loved/", "song"},
    {"album", "/api/user/albums/loved", "/api/user/albums/loved/state", "albumIds", "/api/user/albums/loved/", "album"},
    {"artist", "/api/user/artists/loved", "/api/user/artists/loved/state", "artistIds", "/api/user/artists/loved/", "artist"},
    // A title or a book says itself whether it is loved. Without a path nothing is read.
    {"publication", "", "", "", "/api/user/publications/loved/", "title"},
    {"book", "", "", "", "/api/user/books/loved/", "book"},
    {"movie", "/api/user/movies/loved", "/api/user/movies/loved/state", "movieIds", "/api/user/movies/loved/", "movie"},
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
    ApiRequest request = favorite ? jsonRequest("PUT", path, Json::object()) : deleteRequest(path);
    const Change change{.kind = kind, .publicId = publicId, .favorite = favorite};
    saving_(change);
    api_.send(std::move(request), scope_.callback([this, change, report = std::move(report)](const ApiAnswer &answer) {
        saved_(change, answer.ok());
        if (answer.ok()) return report(change.favorite);
        report(std::unexpected(withFallback(failureOf(answer, loop_.wallNow()), "Could not update Favorites. Try again.")));
    }));
}

struct Favorites::Batch
{
    std::string kind;
    std::vector<std::string> ids;
    bool favorite;
    std::function<void(std::expected<Json, Failure>)> report;
    std::size_t done = 0;
};

void Favorites::setAll(const std::string &kind, std::vector<std::string> publicIds, bool favorite,
                       std::function<void(std::expected<Json, Failure>)> report)
{
    if (publicIds.empty()) return report(std::unexpected(failure("missing_parameter", "The parameter publicIds is missing.")));
    next(std::make_shared<Batch>(Batch{.kind = kind, .ids = std::move(publicIds), .favorite = favorite, .report = std::move(report)}));
}

void Favorites::next(const std::shared_ptr<Batch> &batch)
{
    set(batch->kind, batch->ids[batch->done], batch->favorite, [this, batch](std::expected<bool, Failure> outcome) {
        const std::string where = batch->favorite ? "added to Favorites." : "removed from Favorites.";
        const Kind *const known = kindOf(batch->kind);
        const std::string word = known == nullptr ? batch->kind : std::string(known->word);
        const std::string count = countText(static_cast<std::int64_t>(batch->ids.size()), word, word + "s");
        if (!outcome) {
            Failure why = std::move(outcome.error());
            if (batch->done > 0) why.message = std::to_string(batch->done) + " of " + count + (batch->done == 1 ? " was " : " were ") + where + " " + why.message;
            return batch->report(std::unexpected(std::move(why)));
        }
        if (++batch->done < batch->ids.size()) return next(batch);
        batch->report(Json::object({{"favorite", batch->favorite}, {"message", count + " " + where}}));
    });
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
