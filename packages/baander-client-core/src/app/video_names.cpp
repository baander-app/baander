#include "baander/client/app/video_names.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/app/steps.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/movies.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/people.h"
#include "baander/client/library/series.h"
#include "baander/client/library/viewing.h"

#include <algorithm>
#include <cstddef>
#include <functional>
#include <iterator>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** The server announces a change of these late or not at all, as when a scan adds episodes one by one. */
constexpr seconds kSample{30};
constexpr const char *kNoResults = "Unable to load results. Try again.";

ResourceRequest creditsRequest(std::string path)
{
    return {.path = std::move(path), .parts = Parts::Page, .size = 50, .families = {"catalog"}, .describeRow = describeCredit,
            .sampleEvery = kSample, .failure = kNoResults};
}

void addMovieReads(NamedRoutes &routes)
{
    routes.read("movies.discovery", {.path = "/api/movies/discovery", .families = {"catalog"}, .describeValue = describeDiscovery,
                                     .failure = "Could not load the movie library. Try again."});
    routes.read("movies.list", {.path = "/api/movies/", .parts = Parts::Page, .size = 24, .families = {"catalog"}, .describeRow = describeMovie,
                                .failure = "Could not load movies. Try again."});
    // The answer also holds the member's position, which changes with their activity.
    routes.read("movies.movie", {.path = "/api/movies/{movieId}", .families = {"catalog", "activity"}, .describeValue = describeMovie,
                                 .failure = "Failed to load movie."});
    routes.read("movies.credits", creditsRequest("/api/movies/{movieId}/credits"));
    routes.read("movies.genres", {.path = "/api/movies/genres", .parts = Parts::Page, .size = 50, .families = {"catalog"},
                                  .describeRow = describeMovieGroup, .failure = "Could not load movie genres. Try again."});
    routes.read("movies.allGenres", {.path = "/api/movies/genres", .parts = Parts::Page, .whole = true, .families = {"catalog"},
                                     .describeRow = describeMovieGroup, .failure = "Try again."});
    routes.read("movies.franchises", {.path = "/api/movies/franchises", .parts = Parts::Page, .size = 24, .families = {"catalog"},
                                      .describeRow = describeMovieGroup});
    routes.read("movies.franchise", {.path = "/api/movies/franchises/{collectionId}", .parts = Parts::Page, .size = 24, .rowsIn = "movies",
                                     .families = {"catalog"}, .describeRow = describeMovie, .describeValue = describeMovieGroup,
                                     .failure = "Could not load this franchise. Try again."});
    routes.read("movies.directors", {.path = "/api/movies/directors", .parts = Parts::Page, .size = 50, .families = {"catalog"},
                                     .describeRow = describePerson, .sampleEvery = kSample, .failure = kNoResults});
    routes.read("movies.director", {.path = "/api/movies/directors/{personId}", .families = {"catalog"}, .describeValue = describePerson,
                                    .sampleEvery = kSample, .failure = kNoResults});
    routes.read("movies.directorMovies", {.path = "/api/movies/directors/{personId}/movies", .parts = Parts::Page, .size = 50,
                                          .families = {"catalog"}, .describeRow = describeMovie, .sampleEvery = kSample, .failure = kNoResults});
    routes.read("movies.people", {.path = "/api/movies/search/people", .parts = Parts::Page, .size = 50, .families = {"catalog"},
                                  .describeRow = describePerson, .sampleEvery = kSample, .failure = kNoResults});
    routes.read("movies.recent", {.path = "/api/user/movies/recent", .parts = Parts::Page, .size = 24, .families = {"activity"},
                                  .describeRow = describeMovie, .failure = "Could not load recently watched movies. Try again."});
}

void addCollections(NamedRoutes &routes)
{
    const auto theAnswer = [](const Json &, const Json &answer) { return answer; };
    const std::string notSaved = "Could not save the collection. Try again.";
    routes.read("movies.collections", {.path = "/api/movies/collections", .parts = Parts::Page, .size = 24, .families = {"catalog"},
                                       .describeRow = describeMovieGroup, .failure = "Could not load your collections. Try again."});
    routes.read("movies.collection", {.path = "/api/movies/collections/{collectionId}", .rowsIn = "movies", .families = {"catalog"},
                                      .describeRow = describeMovie, .describeValue = describeMovieGroup,
                                      .failure = "Could not load this collection. Try again."});
    routes.write("movies.createCollection", "POST", "/api/movies/collections", {.failure = "Could not create the collection. Try again."});
    routes.write("movies.renameCollection", "PATCH", "/api/movies/collections/{collectionId}", {.saved = theAnswer, .failure = notSaved});
    routes.write("movies.deleteCollection", "DELETE", "/api/movies/collections/{collectionId}", {.failure = notSaved});
    routes.write("movies.orderCollection", "PUT", "/api/movies/collections/{collectionId}/order", {
        .saved = theAnswer,
        .failure = notSaved,
        .refused = [](Failure &failure) {
            if (failure.status == 409) failure.message = "This collection changed. Reload it before changing its order.";
        },
    });
    routes.write("movies.addToCollection", "PUT", "/api/movies/collections/{collectionId}/movies/{movieId}",
                 {.failure = "Could not add the movie. Try again."});
    routes.write("movies.removeFromCollection", "DELETE", "/api/movies/collections/{collectionId}/movies/{movieId}",
                 {.failure = "Could not remove the movie. Try again."});
}

/** The parameters with the tab as the server names it. */
Json withTab(Json parameters)
{
    if (parameters["season"] == Json(kUnseasoned)) parameters.set("season", {}).set("unseasoned", true);
    return parameters;
}

/** The most episodes that the server gives in one answer. */
constexpr std::size_t kMostEpisodes = 100;

std::string seriesPath(const std::string &series)
{
    return "/api/tv/series/" + percentEncoded(series);
}

/** Reads the episodes of a tab that have a video, from this page on to the last one. */
void readEpisodes(Steps &steps, const std::string &series, const std::string &tab, std::function<void(const Json::Array &)> then,
                  int page = 1, Json::Array before = {})
{
    const Json parameters = withTab(Json::object({{"season", tab}, {"limit", kMostEpisodes}, {"page", page}}));
    steps.ask(getRequest(withQuery(seriesPath(series) + "/episodes", parameters)),
              [&steps, series, tab, then = std::move(then), page, episodes = std::move(before)](const Steps::Answer &answer) mutable {
        if (!answer) return steps.end(answer);
        for (Json episode : answer->items()) {
            describeEpisode(episode);
            if (!episode["playsVideoId"].string().empty()) episodes.push_back(std::move(episode));
        }
        if (answer->size() < kMostEpisodes) return then(episodes);
        readEpisodes(steps, series, tab, std::move(then), page + 1, std::move(episodes));
    });
}

/** Looks in the episode's own season first, and beside it only where that one ends. */
void findNeighbours(Steps &steps, const Json &episode)
{
    const std::string series = episode["seriesPublicId"].string();
    const std::string tab = episode["seasonKey"].string();
    const auto end = [&steps](const Json &previous, const Json::Array &following) {
        steps.end(Json::object({{"previous", previous}, {"following", following}}));
    };
    readEpisodes(steps, series, tab, [&steps, series, tab, end, id = episode["publicId"].string()](const Json::Array &own) {
        const auto place = std::ranges::find_if(own, [&id](const Json &one) { return one["publicId"].string() == id; });
        if (place == own.end()) return end({}, {});
        const Json previous = place == own.begin() ? Json() : *std::prev(place);
        const Json::Array following(std::next(place), own.end());
        if (!previous.isNull() && !following.empty()) return end(previous, following);
        steps.ask(getRequest(seriesPath(series)), [&steps, series, tab, end, previous, following](const Steps::Answer &answer) {
            if (!answer) return steps.end(answer);
            const SeasonsBeside beside = seasonsBeside(readSeries(*answer).value_or(Series()), tab);
            const auto goOn = [&steps, series, end, following, after = beside.after](const Json &found) {
                if (!following.empty() || after.empty()) return end(found, following);
                readEpisodes(steps, series, after, [end, found](const Json::Array &episodes) { end(found, episodes); });
            };
            if (!previous.isNull() || beside.before.empty()) return goOn(previous);
            readEpisodes(steps, series, beside.before, [goOn](const Json::Array &episodes) { goOn(episodes.empty() ? Json() : episodes.back()); });
        });
    });
}

void addSeries(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    routes.read("series.list", {.path = "/api/tv/series", .parts = Parts::Page, .size = 50, .families = {"catalog"}, .describeRow = describeSeries,
                                .sampleEvery = kSample, .failure = "Unable to load shows. Try again."});
    routes.read("series.libraries", {.path = "/api/libraries", .parameters = Json::object({{"type", "tv_show"}}), .families = {"libraries"}});
    names.addState("series.series", [&loop, &api, &live](const NamedCall &call, const Registry::Report &report) {
        struct Reading
        {
            Reading(Loop &loop, ApiClient &api, LiveUpdates &live) : page(loop, api, live) {}

            SeriesPage page;
            Scope scope;
        };
        auto reading = std::make_shared<Reading>(loop, api, live);
        const bool once = !call.commands;
        reading->scope.connect(reading->page.changed, [&page = reading->page, report, once] {
            const ResourceState state = page.state();
            if (once && (state.loading || (state.value["opensAt"].isNull() && !state.failure))) return;
            if (once && state.failure) return report(std::unexpected(*state.failure));
            report(NamedReply{.value = toJson(state)});
        });
        if (!once) {
            reading->scope.connect(*call.commands, [&page = reading->page](WatchCommand command) { page.tell(command); });
        }
        reading->page.tell(WatchCommand::Show);
        reading->page.open(call.parameters["seriesId"].string());
        return Connection([reading]() mutable { reading.reset(); });
    });
    // The answers with episodes also hold the member's positions, which change with their activity.
    routes.read("series.episodes", [](Json &parameters) -> ResourceRequest {
        parameters = withTab(std::move(parameters));
        return {.path = "/api/tv/series/{seriesId}/episodes", .parts = Parts::Page, .size = 50, .families = {"catalog", "activity"},
                .describeRow = describeEpisode, .sampleEvery = kSample, .failure = kNoResults};
    });
    names.addOperation("series.neighbours", [&loop, &api](const NamedCall &call, Registry::Report report) {
        return readEpisodesBeside(loop, api, call.parameters["episode"], std::move(report));
    });
    routes.read("series.credits", creditsRequest("/api/tv/series/{seriesId}/credits"));
    routes.read("series.episode", {.path = "/api/tv/episodes/{episodeId}", .families = {"catalog", "activity"}, .describeValue = describeEpisode,
                                   .sampleEvery = kSample, .failure = "Failed to load episode."});
    routes.read("series.episodeCredits", creditsRequest("/api/tv/episodes/{episodeId}/credits"));
    routes.read("series.introSegments", {.path = "/api/tv/episodes/{episodeId}/videos/{videoId}/intro-segments", .rowsIn = "segments",
                                         .families = {"catalog"}, .sampleEvery = seconds(5)});
}

void addPeople(NamedRoutes &routes)
{
    routes.read("people.list", {.path = "/api/people", .parts = Parts::Page, .size = 50, .families = {"catalog"}, .describeRow = describePerson,
                                .sampleEvery = kSample, .failure = kNoResults});
    routes.read("people.person", {.path = "/api/people/{personId}", .families = {"catalog"}, .describeValue = describeProfile,
                                  .sampleEvery = kSample, .failure = kNoResults});
    routes.read("people.credits", {.path = "/api/people/{personId}/credits", .parts = Parts::Page, .size = 50, .families = {"catalog"},
                                   .describeRow = describeWork, .sampleEvery = kSample, .failure = kNoResults});
}

void addViewing(NamedRoutes &routes)
{
    routes.read("viewing.continueWatching", continueWatchingRequest());
    routes.read("viewing.upNext", upNextRequest());
    routes.write("viewing.setWatched", "PUT", "/api/activity/watched/{kind}/{publicId}", {
        .saved = [](const Json &parameters, const Json &answer) {
            const bool watched = answer["watched"].boolean(parameters["watched"].boolean());
            return Json::object({{"publicId", parameters["publicId"]}, {"watched", watched}});
        },
        .failure = "Could not update the watched state. Try again.",
    });
}

} // namespace

Connection readEpisodesBeside(Loop &loop, ApiClient &api, const Json &episode, Registry::Report report)
{
    auto steps = std::make_shared<Steps>(loop, api, std::move(report));
    findNeighbours(*steps, episode);
    return Connection([steps]() mutable { steps.reset(); });
}

void addVideoNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    addMovieReads(routes);
    addCollections(routes);
    addSeries(names, routes, loop, api, live);
    addPeople(routes);
    addViewing(routes);
}

} // namespace baander::client
