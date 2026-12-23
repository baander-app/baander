#include "baander/client/app/admin_library_names.h"

#include "baander/client/admin/genres.h"
#include "baander/client/admin/intros.h"
#include "baander/client/admin/libraries.h"
#include "baander/client/admin/lyrics_jobs.h"
#include "baander/client/admin/metadata_sync.h"
#include "baander/client/api/fetch.h"
#include "baander/client/app/steps.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/text.h"
#include "baander/client/library/named_routes.h"
#include "baander/client/library/reload_schedule.h"

#include <algorithm>
#include <functional>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kLibraries = "admin.libraries";
constexpr seconds kScan{3};
constexpr seconds kAnalysis{5};
constexpr seconds kReport{30};

/** Reads an answer into the value of an operation, or refuses it. */
using AnswerRead = std::function<Steps::Answer(Json data)>;

/** An operation of one request that says more than the server answers. */
void addTold(Registry &names, Loop &loop, ApiClient &api, std::string name, std::string method, std::string path, EntryCheck check, AnswerRead read)
{
    addSteps(names, loop, api, std::move(name), [method = std::move(method), path = std::move(path), check = std::move(check), read = std::move(read)](Steps &steps, const Json &form) {
        steps.ask(filledRequest(method, path, form, check), [&steps, read](Steps::Answer answer) { steps.end(std::move(answer).and_then(read)); });
    });
}

AnswerRead described(void (*describe)(Json &))
{
    return [describe](Json data) -> Steps::Answer {
        describe(data);
        return data;
    };
}

/**
 * One watch of the libraries. A scan writes its progress without announcing it, so while the server scans
 * a library this asks every few seconds whether they have changed, and has them read again when they have.
 */
class ScanWatch
{
public:
    ScanWatch(const Registry &reads, Loop &loop, LiveUpdates &live, const NamedCall &call, Registry::Report report)
        : reads_(reads), commands_(call.commands), report_(std::move(report)), schedule_(loop, live, [this] { ask(); })
    {
        schedule_.follow({"libraries"});
        schedule_.sampleEvery(kScan);
        scope_.connect(*commands_, [this](WatchCommand command) { obey(command); });
        watched_ = reads.watch(kLibraries, call, [this](NamedOutcome outcome) { received(std::move(outcome)); });
    }

private:
    void obey(WatchCommand command)
    {
        if (command == WatchCommand::Show || command == WatchCommand::Hide) shown_ = command == WatchCommand::Show;
        if (command == WatchCommand::Hold || command == WatchCommand::Release) schedule_.setHeld(command == WatchCommand::Hold);
        schedule_.setShown(shown_ && scanning_);
    }

    void received(NamedOutcome outcome)
    {
        if (outcome) {
            libraries_ = outcome->value["rows"];
            scanning_ = std::ranges::any_of(libraries_.items(), [](const Json &library) { return library["scanning"].boolean(); });
            schedule_.setShown(shown_ && scanning_);
        }
        // The receiver may end the watch, and this with it.
        const Registry::Report report = report_;
        report(std::move(outcome));
    }

    void ask()
    {
        schedule_.started();
        asked_ = reads_.call(kLibraries, {}, [this](const NamedOutcome &now) {
            schedule_.ended(now.has_value());
            if (!now || now->value["rows"] == libraries_) return;
            const auto commands = commands_;
            (*commands)(WatchCommand::Refresh);
        });
    }

    const Registry &reads_;
    std::shared_ptr<Signal<WatchCommand>> commands_;
    Registry::Report report_;
    Json libraries_;
    bool shown_ = true;
    bool scanning_ = false;
    ReloadSchedule schedule_;
    Connection asked_;
    Connection watched_;
    Scope scope_;
};

void addLibraries(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto reads = std::make_shared<Registry>();
    NamedRoutes(*reads, loop, api, live).read(kLibraries, {.path = "/api/libraries", .families = {"libraries"}, .describeRow = describeLibrary,
                                                           .failure = "Failed to load libraries."});
    names.addState(kLibraries, [reads, &loop, &live](const NamedCall &call, Registry::Report report) {
        if (!call.commands) return reads->call(kLibraries, call, std::move(report));
        auto watch = std::make_shared<ScanWatch>(*reads, loop, live, call, std::move(report));
        return Connection([reads, watch]() mutable { watch.reset(); });
    });
    routes.read("admin.library", {.path = "/api/libraries/{id}", .families = {"libraries"}, .describeValue = describeLibrary,
                                  .failure = "Could not load this library."});
    routes.read("admin.libraryStats", {.path = "/api/libraries/{id}/stats", .families = {"libraries"}, .describeValue = describeLibraryStats,
                                       .failure = "No stats available yet."});

    addTold(names, loop, api, "libraries.checkPath", "POST", "/api/libraries/validate-path", libraryPath, checkedPath);
    routes.write("libraries.create", "POST", "/api/libraries", newLibrary);
    names.addAction("libraries.draft", [](const NamedCall &call) { return NamedReply{.value = libraryDraft(call.parameters)}; });
    routes.write("libraries.update", "PATCH", "/api/libraries/{id}", changedLibrary);
    routes.write("libraries.scan", "POST", "/api/libraries/{id}/scan");
    addTold(names, loop, api, "libraries.scanAll", "POST", "/api/libraries/scan-all", {}, described(describeScans));
    routes.write("libraries.delete", "DELETE", "/api/libraries/{id}");
}

/** Puts a song or album into a genre or takes it out. */
struct MemberChange
{
    const char *name;
    const char *method;
    const char *path;
    /** The parameter with the public ID, and what to say without one. */
    const char *id;
    const char *missing;
};

void addGenres(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    routes.read("admin.genres", {.path = "/api/genres/", .parameters = Json::object({{"flat", true}}), .families = {"admin-metadata"},
                                 .arrange = describeGenres, .failure = "Failed to load genres."});
    routes.write("genres.create", "POST", "/api/genres/", genreEntry);
    routes.write("genres.update", "PATCH", "/api/genres/{genre}", genreEntry);
    routes.write("genres.delete", "DELETE", "/api/genres/{slug}");

    const char *noSong = "Enter a song public ID.";
    const char *noAlbum = "Enter an album public ID.";
    for (const MemberChange &change : {
             MemberChange{"genres.addSong", "POST", "/api/genres/{slug}/songs", "songId", noSong},
             MemberChange{"genres.removeSong", "DELETE", "/api/genres/{slug}/songs/{songId}", "songId", noSong},
             MemberChange{"genres.addAlbum", "POST", "/api/genres/{slug}/albums", "albumId", noAlbum},
             MemberChange{"genres.removeAlbum", "DELETE", "/api/genres/{slug}/albums/{albumId}", "albumId", noAlbum},
         }) {
        addSteps(names, loop, api, change.name, [change](Steps &steps, const Json &form) {
            const Json id(trimmed(form[change.id].string()));
            if (!id.maybeString()) return steps.end(std::unexpected(failure("invalid_input", change.missing)));
            steps.ask(filledRequest(change.method, change.path, Json::object({{"slug", form["slug"]}, {change.id, id}})),
                      [&steps](Steps::Answer answer) { steps.end(std::move(answer)); });
        });
    }
}

void addLyrics(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    routes.read("admin.lyricsCoverage", {.path = "/api/admin/lyrics/coverage", .families = {"admin-metadata"}, .describeValue = describeLyricsCoverage,
                                         .sampleEvery = kReport, .failure = "Failed to load lyrics coverage."});
    routes.read("admin.lyricsSync", {.path = "/api/admin/lyrics/sync-status", .families = {"admin-metadata"}, .describeValue = describeLyricsSync,
                                     .sampleEvery = kReport, .failure = "Failed to load lyrics sync status."});
    addTold(names, loop, api, "lyrics.fetchMissing", "POST", "/api/admin/lyrics/bulk-fetch", {}, described(describeLyricsFetch));
}

void setProvider(Steps &steps, const Json &form)
{
    const auto body = [](const Json &entered) -> std::expected<Json, Failure> { return Json::object({{"enabled", entered["enabled"].boolean()}}); };
    steps.ask(filledRequest("PATCH", "/api/admin/metadata/providers/{provider}", form, body),
              [&steps, name = form["name"].string("the provider")](Steps::Answer answer) {
        if (answer) describeProvider(*answer);
        else answer.error().message.insert(0, "Could not change " + name + ". ");
        steps.end(std::move(answer));
    });
}

void addMetadata(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    routes.read("admin.metadataSync", {.path = "/api/admin/metadata/sync-status", .families = {"admin-metadata"}, .describeValue = describeMetadataSync,
                                       .sampleEvery = kReport, .failure = "Failed to load metadata status."});
    routes.read("admin.metadataProviders", {.path = "/api/admin/metadata/providers", .families = {"admin-metadata"}, .describeRow = describeProvider,
                                            .failure = "Unable to load metadata providers."});
    routes.read("admin.albumReviews", {.path = "/api/admin/metadata/match/reviews", .parts = Parts::Cursor, .size = 50, .rowsIn = "items",
                                       .families = {"admin-metadata"}, .describeRow = describeAlbumReview,
                                       .failure = "Unable to load the albums that need review.", .moreFailure = "Unable to load more albums."});
    addSteps(names, loop, api, "metadata.setProvider", setProvider);
    addSteps(names, loop, api, "metadata.sync", [](Steps &steps, const Json &form) {
        const char *jobs = form["source"].string() == "genres" ? " genre sync jobs." : " metadata sync jobs.";
        steps.ask(filledRequest("POST", "/api/admin/metadata/trigger-sync", form), [&steps, jobs](const Steps::Answer &answer) {
            steps.end(answer.transform([jobs](const Json &sync) {
                return Json::object({{"message", "Dispatched " + std::to_string(sync["jobsDispatched"].integer()) + jobs}});
            }));
        });
    });
}

void addVideoMatching(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    routes.read("videoMatches.providerOrder", {.path = "/api/admin/video-matches/libraries/{library}/provider-order", .families = {"admin-metadata"},
                                               .describeValue = describeProviderOrder, .failure = "Could not load the provider order."});
    addTold(names, loop, api, "videoMatches.setProviderOrder", "PUT", "/api/admin/video-matches/libraries/{library}/provider-order", {},
            described(describeProviderOrder));
    routes.read("videoMatches.rematchPreview", {.path = "/api/admin/video-matches/libraries/{library}/rematch-preview", .families = {"admin-metadata"},
                                                .describeValue = describeRematchPreview, .failure = "Could not load the re-match preview."});
    const auto confirmed = [](const Json &form) -> std::expected<Json, Failure> {
        return Json::object({{"confirmed", true}, {"force", form["force"].boolean()}});
    };
    addTold(names, loop, api, "videoMatches.rematch", "POST", "/api/admin/video-matches/libraries/{library}/rematch", confirmed, described(describeRematch));
}

/** After a refusal it answers with what the server has now, from which the next correction starts. */
void correctIntro(Steps &steps, const Json &form)
{
    const auto told = [&steps](bool saved, std::string message, Json intro, bool gone) {
        steps.end(Json::object({{"saved", saved}, {"message", std::move(message)}, {"intro", std::move(intro)}, {"gone", gone}}));
    };
    steps.ask(filledRequest("PUT", "/api/admin/library/{libraryId}/season/{seasonId}/intro/{episodeId}/placements/{placementId}", form, introCorrection),
              [&steps, told, form](Steps::Answer answer) {
        if (answer) {
            describeIntro(*answer);
            return told(true, "Intro updated.", std::move(*answer), false);
        }
        const Failure refusal = std::move(answer.error());
        Json season = Json::object({{"libraryId", form["libraryId"]}, {"seasonId", form["seasonId"]}});
        steps.ask(filledPath("/api/admin/library/{libraryId}/season/{seasonId}/intro", season).transform(getRequest), [told, form, refusal](const Steps::Answer &now) {
            const std::string reason = refusal.explained ? refusal.message : "Could not save the intro.";
            if (!now) return told(false, reason + " The saved values could not be loaded.", Json(), false);
            Json intro = introIn(*now, form);
            if (intro.isNull()) {
                return told(false, "This episode is no longer linked to that file edition. Close the editor and refresh the season.", Json(), true);
            }
            told(false, refusal.explained ? reason : reason + " The saved values were reloaded; try again.", std::move(intro), false);
        });
    });
}

void addIntros(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api)
{
    // The analysis writes its results without announcing them.
    routes.read("intros.settings", {.path = "/api/admin/library/{libraryId}/intro-analysis", .families = {"catalog"}, .describeValue = describeIntroSettings,
                                    .sampleEvery = kAnalysis, .failure = "Could not load intro settings. Try again."});
    routes.read("intros.season", {.path = "/api/admin/library/{libraryId}/season/{seasonId}/intro", .rowsIn = "episodes", .families = {"catalog"},
                                  .describeRow = describeIntro, .sampleEvery = kAnalysis,
                                  .failure = "Could not load season intros. Use Refresh results to try again."});
    addTold(names, loop, api, "intros.setEnabled", "PUT", "/api/admin/library/{libraryId}/intro-analysis", {}, described(describeIntroSettings));
    routes.write("intros.analyze", "POST", "/api/admin/library/{libraryId}/season/{seasonId}/intro/analyze");
    names.addAction("intros.checkCorrection", [](const NamedCall &call) -> NamedOutcome {
        return introCorrection(call.parameters).transform([](Json correction) { return NamedReply{.value = std::move(correction)}; });
    });
    addSteps(names, loop, api, "intros.correct", correctIntro);
}

} // namespace

void addAdminLibraryNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    addLibraries(names, routes, loop, api, live);
    addGenres(names, routes, loop, api);
    addLyrics(names, routes, loop, api);
    addMetadata(names, routes, loop, api);
    addVideoMatching(names, routes, loop, api);
    addIntros(names, routes, loop, api);
}

} // namespace baander::client
