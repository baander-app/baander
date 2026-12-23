#include "baander/client/app/metadata_names.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/app/steps.h"
#include "baander/client/base/text.h"
#include "baander/client/library/duplicates.h"
#include "baander/client/library/metadata_draft.h"
#include "baander/client/library/movie_edit.h"
#include "baander/client/library/music_match.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/video_match.h"

#include <memory>
#include <optional>
#include <utility>

namespace baander::client {

namespace {

/** A state that reports inside the change, so that a form never shows an older value than the person has just entered. */
template<class Holder, class Value>
void addForm(Registry &names, std::string name, const std::shared_ptr<Holder> &holder, Signal<> Holder::*changed, Value value)
{
    names.addState(std::move(name), [holder, changed, value](const NamedCall &, const Registry::Report &report) {
        const auto tell = [holder = holder.get(), report, value] { report(NamedReply{.value = value(*holder)}); };
        auto connection = std::make_shared<Connection>(((*holder).*changed).connect(tell));
        tell();
        return Connection([connection] { connection->disconnect(); });
    });
}

/** A state that never changes. */
void addConstant(Registry &names, std::string name, Json value)
{
    names.addState(std::move(name), [value = std::move(value)](const NamedCall &, const Registry::Report &report) {
        report(NamedReply{.value = value});
        return Connection();
    });
}

void addDraft(Registry &names, Loop &loop, ApiClient &api)
{
    const auto draft = std::make_shared<MetadataDraft>(loop, api);
    const auto act = [&names, draft](const char *name, void (*action)(MetadataDraft &draft, const Json &parameters)) {
        names.addAction(name, [draft, action](const NamedCall &call) {
            action(*draft, call.parameters);
            return NamedReply{};
        });
    };
    addConstant(names, "metadata.forms", metadataForms());
    addForm(names, "metadata.draft", draft, &MetadataDraft::changed, [](const MetadataDraft &of) { return toJson(of.state()); });
    names.addState("metadata.news", [draft](const NamedCall &, const Registry::Report &report) {
        auto connection = std::make_shared<Connection>(draft->news.connect([report](const MetadataNews &news) { report(NamedReply{.value = toJson(news)}); }));
        return Connection([connection] { connection->disconnect(); });
    });
    act("metadata.receive", [](MetadataDraft &of, const Json &given) { of.receive(given["kind"].string(), given["publicId"].string(), given["item"]); });
    act("metadata.edit", [](MetadataDraft &of, const Json &given) { of.edit(given["field"].string(), given["value"]); });
    act("metadata.lock", [](MetadataDraft &of, const Json &given) { of.setLocked(given["field"].string(), given["locked"].boolean()); });
    act("metadata.save", [](MetadataDraft &of, const Json &) { of.save(); });
    act("metadata.keep", [](MetadataDraft &of, const Json &) { of.keep(); });
    act("metadata.adopt", [](MetadataDraft &of, const Json &) { of.adopt(); });
    act("metadata.leave", [](MetadataDraft &of, const Json &) { of.leave(); });
}

/** For a request that has everything in its path. */
std::expected<Json, Failure> withoutBody(const Json &)
{
    return Json::object();
}

/** The new members of an album or artist with another picture. */
Json withCover(const Json &parameters, const Json &data)
{
    Json cover;
    if (const auto url = data["url"].maybeString()) cover = Json::object({{"url", *url}});
    return Json::object({{"publicId", parameters["publicId"]}, {"coverImage", std::move(cover)}});
}

void addCovers(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    const auto add = [&](const std::string &area, const char *path) {
        routes.upload(area + ".setCover", path, "cover", withCover);
        addStep(names, loop, api, area + ".removeCover", "DELETE", path, withoutBody, withCover);
    };
    add("albums", "/api/albums/{publicId}/cover");
    add("artists", "/api/artists/{publicId}/cover");
}

std::expected<Json, Failure> updatedMovie(const Json &, const Json &data)
{
    if (data["publicId"].maybeString()) return data;
    return std::unexpected(failure("invalid_answer", "The server returned no updated movie."));
}

void addMovies(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    addSteps(names, loop, api, "movies.update", [](Steps &steps, const Json &given) {
        const auto changes = movieChanges(given["movie"], given["edited"]);
        if (!changes || changes->empty()) return steps.end(changes.transform([](const Json &) { return Json(); }));
        steps.ask(filledRequest("PATCH", "/api/movies/{movieId}", given, [&changes](const Json &) { return changes; }), [&steps, given](const Steps::Answer &answer) {
            steps.end(answer.and_then([&given](const Json &data) { return updatedMovie(given, data); }));
        });
    });
    routes.upload("movies.setArtwork", "/api/movies/{movieId}/artwork/{kind}", "image", [](const Json &given, const Json &data) -> std::expected<Json, Failure> {
        const auto url = data["url"].maybeString();
        if (!url) return std::unexpected(failure("invalid_answer", "The server returned no image URL."));
        return withArtwork(given["movie"], given["kind"].string(), *url);
    });
    addStep(names, loop, api, "movies.removeArtwork", "DELETE", "/api/movies/{movieId}/artwork/{kind}", withoutBody, [](const Json &given, const Json &) {
        return withArtwork(given["movie"], given["kind"].string(), {});
    });
}

void addDuplicates(Registry &names, NamedRoutes &routes)
{
    ResourceRequest duplicates{
        .path = "/api/admin/albums/duplicates",
        .families = {"admin-metadata"},
        .describeRow = describeDuplicates,
        .failure = "Failed to load duplicates.",
    };
    routes.read("duplicates.library", duplicates);
    duplicates.path = "/api/albums/{publicId}/duplicates";
    routes.read("duplicates.album", duplicates);
    names.addAction("albums.mergeChoice", [](const NamedCall &call) {
        return NamedReply{.value = mergeChoice(call.parameters["albums"], call.parameters["keptId"].string())};
    });
    routes.write("albums.merge", "POST", "/api/albums/merge");
}

void addMusicMatch(Registry &names, Loop &loop, ApiClient &api)
{
    const auto match = std::make_shared<MusicMatch>(loop, api);
    const auto act = [&names, match](const char *name, void (*action)(MusicMatch &match, const Json &parameters)) {
        names.addAction(name, [match, action](const NamedCall &call) {
            action(*match, call.parameters);
            return NamedReply{};
        });
    };
    addForm(names, "musicMatch", match, &MusicMatch::changed, [](const MusicMatch &of) { return toJson(of.state()); });
    addForm(names, "musicMatch.rows", match, &MusicMatch::rowsChanged, [](const MusicMatch &of) { return of.rows(); });
    act("musicMatch.open", [](MusicMatch &of, const Json &item) {
        of.open(item["itemType"].string(), item["publicId"].string(), item["title"].string(), item["artist"].string());
    });
    act("musicMatch.search", [](MusicMatch &of, const Json &given) { of.search(given["title"].string(), given["artist"].string()); });
    act("musicMatch.pick", [](MusicMatch &of, const Json &given) { of.pick(given["candidate"].string()); });
    act("musicMatch.compare", [](MusicMatch &of, const Json &) { of.compare(); });
    act("musicMatch.back", [](MusicMatch &of, const Json &) { of.back(); });
    act("musicMatch.tick", [](MusicMatch &of, const Json &given) { of.tick(given["key"].string(), given["on"].boolean()); });
    act("musicMatch.close", [](MusicMatch &of, const Json &) { of.close(); });
    names.addOperation("musicMatch.apply", [match](const NamedCall &, const Registry::Report &report) {
        const bool started = match->apply([report](std::expected<Json, Failure> result) {
            report(std::move(result).transform([](Json value) { return NamedReply{.value = std::move(value)}; }));
        });
        if (!started) report(std::unexpected(failure("busy", "Wait until the step before this one has ended.")));
        return Connection();
    });
}

ResourceRequest videoChoices(const char *collection, const char *failure)
{
    return {
        .path = "/api/admin/video-matches/{kind}/{publicId}/candidates",
        .parameters = Json::object({{"view", "choices"}, {"collection", collection}, {"page", 1}, {"limit", 50}}),
        .families = {"admin-metadata"},
        .failure = failure,
    };
}

/** The choices are read once more with each call, by a path with a query. */
void addVideoChoice(Registry &names, Loop &loop, ApiClient &api, std::string name, std::function<std::expected<Json, Failure>(const Json &given)> queryOf,
                    std::expected<Json, Failure> (*read)(const Json &data))
{
    addSteps(names, loop, api, std::move(name), [queryOf = std::move(queryOf), read](Steps &steps, Json given) {
        const auto query = queryOf(given);
        if (!query) return steps.end(std::unexpected(query.error()));
        const std::string path = withQuery("/api/admin/video-matches/{kind}/{publicId}/candidates", *query);
        steps.ask(filledPath(path, given).transform(getRequest), [&steps, read](const Steps::Answer &answer) { steps.end(answer.and_then(read)); });
    });
}

void addVideoMatches(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    addConstant(names, "videoMatches.words", videoMatchWords());
    routes.read("videoMatches.reviews", {
        .path = "/api/admin/video-matches/reviews",
        .parts = Parts::Cursor,
        .size = 50,
        .rowsIn = "items",
        .families = {"admin-metadata"},
        .describeRow = describeVideoReview,
        .failure = "Video reviews could not be loaded.",
    });
    ResourceRequest episodes = videoChoices("episodes", "Episodes could not be loaded.");
    episodes.describeValue = describeEpisodeChoices;
    routes.read("videoMatches.files", videoChoices("files", "Files could not be loaded."));
    routes.read("videoMatches.episodes", std::move(episodes));

    addVideoChoice(names, loop, api, "videoMatches.search", [](const Json &given) -> std::expected<Json, Failure> {
        const std::string title(trimmed(given["title"].string()));
        if (title.empty()) return std::unexpected(failure("invalid_value", "Enter a title to search."));
        return Json::object({{"q", title}, {"view", "search"}});
    }, videoCandidates);
    addVideoChoice(names, loop, api, "videoMatches.orderings", [](const Json &) {
        return Json::object({{"view", "choices"}, {"collection", "orderings"}, {"page", 1}, {"limit", 50}});
    }, videoOrderings);
    routes.write("videoMatches.apply", "POST", "/api/admin/video-matches/{kind}/{publicId}/apply");
    routes.write("videoMatches.setOrdering", "PUT", "/api/admin/video-matches/series/{publicId}/ordering", [](const Json &given) -> std::expected<Json, Failure> {
        const auto ordering = given["ordering"].maybeString();
        if (!ordering) return std::unexpected(failure("invalid_value", "Choose an available ordering."));
        return Json::object({{"ordering", *ordering}});
    });
    routes.write("videoMatches.assignFile", "PUT", "/api/admin/video-matches/files/{fileId}/assignment", fileAssignment);
}

} // namespace

void addMetadataNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    addDraft(names, loop, api);
    addCovers(names, routes, loop, api);
    addMovies(names, routes, loop, api);
    addDuplicates(names, routes);
    addMusicMatch(names, loop, api);
    addVideoMatches(names, routes, loop, api);
}

} // namespace baander::client
