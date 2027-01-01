#include "baander/client/app/podcast_names.h"

#include "baander/client/app/search_names.h"
#include "baander/client/app/spoken_library.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/podcasts.h"
#include "baander/client/library/search.h"

#include <chrono>
#include <cstddef>
#include <functional>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kShow = "/api/podcasts/shows/{showId}";
constexpr const char *kEpisode = "/api/podcasts/episodes/{episodeId}";
constexpr const char *kSubscriptions = "/api/podcasts/subscriptions";
constexpr const char *kList = "/api/podcasts/subscriptions/list";
constexpr const char *kAdministeredShow = "/api/admin/podcasts/shows/{showId}";
constexpr const char *kAdministeredEpisode = "/api/admin/podcasts/episodes/{episodeId}";

/** The server takes no larger list. */
constexpr std::size_t kLargestList = 4 * 1024 * 1024;

/** Takes the words of the dates out of the parameters. */
std::function<void(Json &)> describingWith(Json &parameters, void (*describe)(Json &, const DateWords &))
{
    return [describe, words = dateWordsOf(parameters.take("dates"))](Json &row) { describe(row, words); };
}

/** Takes who looks at a show out of the parameters. */
ShowViewer showViewerOf(Json &parameters)
{
    return {
        .isAdministrator = parameters.take("administrator").boolean(),
        .words = dateWordsOf(parameters.take("dates")),
        .utcOffset = std::chrono::minutes(parameters.take("utcOffset").integer()),
    };
}

void addReads(NamedRoutes &routes, Loop &loop, const SpokenLibrary::Shared &podcasts)
{
    // The episodes have the member's place and mark, and a show their choice. A change of the catalog reaches this family too.
    const auto episodes = [&](const char *name, std::string path, const char *failure, std::function<Json::Array(const Json::Array &)> arrange = {}) {
        routes.read(name, [path = std::move(path), failure, arrange = std::move(arrange)](Json &parameters) {
            dropEmptySearch(parameters);
            ResourceRequest request = spokenList(path.c_str(), "activity", describingWith(parameters, describePodcastEpisode), failure);
            request.moreFailure = "Could not load more episodes.";
            request.arrange = arrange;
            return request;
        }, SpokenLibrary::rules(podcasts));
    };
    episodes("podcasts.continueListening", "/api/user/continue-listening/episodes", "The episodes you started could not be loaded.");
    episodes("podcasts.episodes", "/api/podcasts/episodes", "Episodes could not be loaded.");
    episodes("podcasts.episodesBySeason", std::string(kShow) + "/episodes", "Episodes could not be loaded.", episodesBySeason);
    routes.read("podcasts.shows", [](Json &parameters) {
        dropEmptySearch(parameters);
        return spokenList("/api/podcasts/shows", "catalog", describePodcastShow, "Shows could not be loaded.");
    }, SpokenLibrary::rules(podcasts));

    const auto show = [&](const char *name, const char *path, const char *family, std::function<std::function<void(Json &)>(Json &parameters)> describing) {
        routes.read(name, [path, family, describing = std::move(describing)](Json &parameters) -> ResourceRequest {
            return {.path = path, .families = {family}, .describeValue = describing(parameters), .failure = "The show could not be loaded."};
        }, SpokenLibrary::rules(podcasts, "This show is no longer in your libraries."));
    };
    show("podcasts.show", kShow, "activity", [&loop](Json &parameters) {
        return [&loop, viewer = showViewerOf(parameters)](Json &value) {
            describePodcastShow(value);
            describeFeed(value, viewer, loop.wallNow());
        };
    });
    show("podcasts.administeredShow", kAdministeredShow, "catalog", [](Json &) { return describeAdministeredShow; });
    const auto episode = [&](const char *name, const char *path, const char *family) {
        routes.read(name, [path, family](Json &parameters) -> ResourceRequest {
            return {.path = path, .families = {family}, .describeValue = describingWith(parameters, describePodcastEpisode), .failure = "The episode could not be loaded."};
        }, SpokenLibrary::rules(podcasts, "This episode is no longer in your libraries."));
    };
    episode("podcasts.episode", kEpisode, "activity");
    episode("podcasts.administeredEpisode", kAdministeredEpisode, "catalog");
    routes.read("podcasts.review", [](Json &parameters) {
        return spokenList("/api/admin/podcasts/review", "catalog", describingWith(parameters, describePodcastReview), "Podcast reviews could not be loaded.");
    }, SpokenLibrary::rules(podcasts));
}

void addSubscriptions(Registry &names, NamedRoutes &routes, const SpokenLibrary::Shared &podcasts)
{
    routes.read("podcasts.subscriptions", [](Json &parameters) -> ResourceRequest {
        const bool isAdministrator = parameters.take("administrator").boolean();
        return {.path = kSubscriptions, .families = {"catalog", "libraries"}, .describeValue = [isAdministrator](Json &value) { describeSubscriptions(value, isAdministrator); },
                .failure = "Your subscriptions could not be loaded."};
    }, SpokenLibrary::rules(podcasts));
    // The server reads the feed before it answers, and says itself what is wrong with an address.
    SpokenLibrary::addChange(names, podcasts, "podcasts.subscribe", {"library"}, "POST", kSubscriptions, newSubscription,
                             [](const Json &) { return "The podcast could not be added. Try again."; });
    SpokenLibrary::addChange(names, podcasts, "podcasts.endSubscription", {"showId"}, "DELETE", std::string(kShow) + "/subscription",
                             [](const Json &) { return Json::object(); }, [](const Json &) { return "The subscription could not be ended. Try again."; });
    names.addAction("podcasts.endQuestion", [](const NamedCall &call) {
        return NamedReply{.value = endQuestion(call.parameters["show"], call.parameters["libraries"])};
    });
}

void addLists(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api, const SpokenLibrary::Shared &podcasts)
{
    SpokenLibrary::addFile(routes, podcasts, "podcasts.bringList", std::string(kList) + "?library={library}", {
        .largest = kLargestList,
        .tooLarge = "This file is too large for a list of podcasts.",
        .unreadable = "This file is empty or cannot be read.",
        .failure = "The list could not be brought. Try again.",
    }, [](const Json &brought) { return Json::object({{"message", broughtText(brought)}}); });
    SpokenLibrary::addChange(names, podcasts, "podcasts.endList", {"part"}, "DELETE", std::string(kList) + "/{part}", [](const Json &) { return Json::object(); },
                             [](const Json &given) {
                                 return given["part"].string() == "waiting" ? "The rest of the list could not be stopped. Try again."
                                                                            : "The note could not be removed. Try again.";
                             });
    names.addOperation("podcasts.exportList", [&loop, &api](const NamedCall &, const Registry::Report &report) {
        ApiRequest request;
        request.path = kList;
        request.headers = {{"Accept", "*/*"}};
        return api.cancelAtEnd(api.send(std::move(request), [&loop, report](const ApiAnswer &answer) {
            if (answer.ok()) return report(NamedReply{.body = answer.body, .bodyType = std::string(answer.header("Content-Type"))});
            const Failure failed = failureOf(answer, loop.wallNow());
            report(refused(failed.code, "Your subscriptions could not be saved. Try again."));
        }));
    });
}

void addListening(Registry &names, const SpokenLibrary::Shared &podcasts)
{
    SpokenLibrary::addChange(names, podcasts, "podcasts.setFinished", {"episodeId", "finished"}, "PUT", std::string(kEpisode) + "/finished",
                             [](const Json &given) { return Json::object({{"finished", given["finished"].boolean()}}); }, markFailure("episode"));
    SpokenLibrary::addChange(names, podcasts, "podcasts.setOrder", {"showId", "oldestFirst"}, "PUT", std::string(kShow) + "/order",
                             [](const Json &given) { return Json::object({{"oldestFirst", given["oldestFirst"].boolean()}}); },
                             [](const Json &) { return "Could not change the order of the show. Try again."; });
    SpokenLibrary::addChange(names, podcasts, "podcasts.setMessages", {"showId", "notify"}, "PUT", std::string(kShow) + "/messages",
                             [](const Json &given) { return Json::object({{"notify", given["notify"].boolean()}}); },
                             [](const Json &) { return "Could not change the notifications of the show. Try again."; });
    // Only a client that plays has the operation. The speed is saved in any case.
    SpokenLibrary::addChange(names, podcasts, "podcasts.setSpeed", {"showId"}, "PUT", std::string(kShow) + "/speed",
                             [](const Json &given) { return Json::object({{"speed", given["speed"]}}); },
                             [](const Json &) { return "Could not change the speed of the show. Try again."; },
                             [&names](const Json &given) {
                                 const Connection told = names.call("spoken.followShow", {.parameters = Json::object({{"show", given["showId"]}})}, [](const NamedOutcome &) {});
                             });
}

void addCorrections(Registry &names, NamedRoutes &routes, const SpokenLibrary::Shared &podcasts)
{
    SpokenLibrary::addChange(names, podcasts, "podcasts.correctShow", {"showId", "fields"}, "PATCH", kAdministeredShow,
                             [](const Json &given) { return podcastShowChanges(given["show"], given["fields"]); }, correctionFailure);
    SpokenLibrary::addChange(names, podcasts, "podcasts.correctEpisode", {"episodeId", "fields"}, "PATCH", kAdministeredEpisode,
                             [](const Json &given) { return podcastEpisodeChanges(given["episode"], given["fields"]); }, correctionFailure);
    SpokenLibrary::addCover(routes, podcasts, "podcasts.setCover", std::string(kAdministeredShow) + "/cover");
    names.addAction("podcasts.showForm", [](const NamedCall &call) {
        return NamedReply{.value = podcastShowForm(call.parameters["show"], call.parameters["fields"])};
    });
    names.addAction("podcasts.episodeForm", [](const NamedCall &call) {
        return NamedReply{.value = podcastEpisodeForm(call.parameters["episode"], call.parameters["fields"])};
    });
}

} // namespace

void addPodcastNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto podcasts = std::make_shared<SpokenLibrary>(loop, api);
    NamedRoutes routes(names, loop, api, live);
    addReads(routes, loop, podcasts);
    addSubscriptions(names, routes, podcasts);
    addLists(names, routes, loop, api, podcasts);
    addSearch(names, loop, api, live, "search.podcasts", {
        .lists = podcastSearch,
        .follow = SpokenLibrary::rules(podcasts).follow,
        .complete = [](ResourceState &state, const Json &) { state.value.set("message", podcastSearchMessage(state)); },
    });
    addListening(names, podcasts);
    addCorrections(names, routes, podcasts);
}

} // namespace baander::client
