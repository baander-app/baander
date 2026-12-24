#include "baander/client/app/admin_operations_names.h"

#include "baander/client/admin/analytics.h"
#include "baander/client/admin/diagnostics.h"
#include "baander/client/admin/jobs.h"
#include "baander/client/admin/log_sources.h"
#include "baander/client/admin/logs.h"
#include "baander/client/admin/media.h"
#include "baander/client/admin/scheduler.h"
#include "baander/client/admin/server_settings.h"
#include "baander/client/admin/spans.h"
#include "baander/client/base/scope.h"
#include "baander/client/library/named_routes.h"

#include <functional>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** The server announces no change of a running job, of its memory or of its queues, so they are sampled. */
constexpr seconds kRunning{5};
constexpr seconds kSpans{10};
constexpr seconds kReport{30};

/** An action that reads what a person entered and answers inside the call. */
void addCheck(Registry &names, std::string name, std::function<std::expected<Json, Failure>(const Json &entered)> check)
{
    names.addAction(std::move(name), [check = std::move(check)](const NamedCall &call) -> NamedOutcome {
        auto checked = check(call.parameters);
        if (!checked) return std::unexpected(std::move(checked.error()));
        NamedOutcome reply;
        reply->value = std::move(*checked);
        return reply;
    });
}

/** One watch of the logs. */
struct LogWatch
{
    LogWatch(Loop &loop, ApiClient &api, LiveUpdates &live, Json filter) : view(loop, api, live, std::move(filter)) {}

    void tell(WatchCommand command)
    {
        switch (command) {
        case WatchCommand::Show: return view.setShown(true);
        case WatchCommand::Hide: return view.setShown(false);
        case WatchCommand::Hold: return view.setPaused(true);
        case WatchCommand::Release: return view.setPaused(false);
        case WatchCommand::Refresh: return view.refresh();
        case WatchCommand::More: return view.more();
        case WatchCommand::Retry: return view.reload();
        case WatchCommand::PlayerClosed: return;
        }
    }

    LogView view;
    Scope scope;
};

void addLogs(Registry &names, NamedRoutes &routes, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    const auto checked = [&loop](const Json &filter) { return resolvedLogFilter(filter, loop.wallNow()); };
    names.addState("adminLogs.entries", [&loop, &api, &live, checked](const NamedCall &call, const Registry::Report &report) {
        if (auto filter = checked(call.parameters); !filter) {
            report(std::unexpected(std::move(filter.error())));
            return Connection();
        }
        auto watch = std::make_shared<LogWatch>(loop, api, live, call.parameters);
        const bool once = !call.commands;
        watch->scope.connect(watch->view.changed, [&view = watch->view, report, once] {
            if (once && view.isLoading()) return;
            if (once && view.failure()) return report(std::unexpected(*view.failure()));
            report(NamedReply{.value = view.takeState()});
        });
        if (!once) {
            watch->scope.connect(*call.commands, [watch = watch.get()](WatchCommand command) { watch->tell(command); });
        }
        watch->view.setShown(true);
        watch->view.reload();
        return Connection([watch]() mutable { watch.reset(); });
    });
    addCheck(names, "adminLogs.checkFilter", checked);
    routes.read("adminLogs.entry", {.path = "/api/admin/logs/entries/{id}", .describeValue = describeLogRecord});
    routes.read("adminLogs.sources", {.path = "/api/admin/logs/sources", .families = {"admin-runtime"},
                                      .describeValue = describeLogSources, .sampleEvery = kRunning});
    names.addOperation("adminLogs.query", [&loop, &api, checked](const NamedCall &call, const Registry::Report &report) {
        auto request = filledRequest("POST", "/api/admin/logs/query", call.parameters, [&checked](const Json &entered) {
            return checked(entered["filter"]).transform([&entered](Json filter) {
                Json query = entered;
                query.set("filter", std::move(filter));
                return query;
            });
        });
        if (!request) {
            report(std::unexpected(std::move(request.error())));
            return Connection();
        }
        return api.cancelAtEnd(api.send(std::move(*request), [&loop, report](const ApiAnswer &answer) {
            if (!answer.ok()) return report(std::unexpected(failureOf(answer, loop.wallNow())));
            NamedReply table{.value = answer.json()["data"]};
            describeLogTable(table.value);
            report(std::move(table));
        }));
    });
}

void addSpans(Registry &names, NamedRoutes &routes)
{
    routes.read("adminSpans.list", {.path = "/api/debug/spans", .families = {"admin-runtime"}, .describeRow = describeSpan,
                                    .arrange = placedInTraces, .sampleEvery = kSpans});
    routes.write("adminSpans.clear", "DELETE", "/api/debug/spans");
    names.addAction("adminSpans.checkDurations", [](const NamedCall &call) { return NamedReply{.value = spanDurations(call.parameters)}; });
}

void addSettings(NamedRoutes &routes)
{
    routes.read("adminSettings.definitions", {.path = "/api/admin/settings/definitions", .arrange = settingGroups});
    routes.write("adminSettings.save", "PATCH", "/api/admin/settings", settingToSave);
    routes.write("adminSettings.reset", "DELETE", "/api/admin/settings/{key}");
}

void addDiagnostics(NamedRoutes &routes)
{
    routes.read("adminDiagnostics.stats", {.path = "/api/debug/stats", .families = {"admin-runtime"},
                                           .describeValue = describeServerStats, .sampleEvery = kRunning});
    routes.read("adminDiagnostics.coroutines", {.path = "/api/debug/coroutines", .families = {"admin-runtime"},
                                                .describeValue = describeCoroutines, .sampleEvery = kRunning});
    routes.read("adminDiagnostics.workers", {.path = "/api/debug/workers", .families = {"admin-runtime"},
                                             .describeValue = describeWorkerPools, .sampleEvery = kRunning});
    routes.read("adminDiagnostics.health", {.path = "/api/debug/health", .describeValue = describeHealth});
    routes.read("adminDiagnostics.configuration", {.path = "/api/debug/config-check", .families = {"admin-runtime"},
                                                   .describeValue = describeConfigurationCheck, .sampleEvery = kReport});
    routes.read("adminDiagnostics.rateLimiters", {.path = "/api/monitor/rate-limiters", .families = {"admin-security"},
                                                  .describeValue = describeRateLimiters, .sampleEvery = kRunning});
    routes.write("adminDiagnostics.clearRateLimiters", "DELETE", "/api/monitor/rate-limiters/clear?confirm=true");
    routes.read("adminDiagnostics.alerts", {.path = "/api/notifications/", .parameters = Json::object({{"category", "admin_operations"}, {"limit", 10}}),
                                            .families = {"admin-alerts"}});
}

void addJobs(Registry &names, NamedRoutes &routes, Loop &loop)
{
    const auto describe = [&loop](Json &job) { describeJob(job, loop.wallNow()); };
    routes.read("adminJobs.status", {.path = "/api/monitor/status", .families = {"admin-jobs"},
                                     .describeValue = describeJobCounts, .sampleEvery = kRunning});
    routes.read("adminJobs.list", {.path = "/api/monitor/jobs", .parts = Parts::Cursor, .size = 25, .rowsIn = "items", .families = {"admin-jobs"},
                                   .describeRow = describe, .sampleEvery = kRunning, .moreFailure = "Could not load more jobs. Try again."});
    routes.read("adminJobs.job", {.path = "/api/monitor/jobs/{jobId}", .families = {"admin-jobs"}, .describeValue = describe, .sampleEvery = kRunning});
    routes.write("adminJobs.retry", "POST", "/api/monitor/jobs/{jobId}/retry");
    routes.write("adminJobs.cancel", "POST", "/api/monitor/jobs/{jobId}/cancel");

    addCheck(names, "adminJobs.range", [&loop](const Json &entered) { return jobRange(entered, loop.wallNow()); });
    routes.read("adminJobs.summary", {.path = "/api/monitor/analytics/summary", .families = {"admin-jobs"},
                                      .describeValue = describeJobSummary, .sampleEvery = kReport});
    routes.read("adminJobs.timing", {.path = "/api/monitor/analytics/timing", .families = {"admin-jobs"},
                                     .describeValue = describeJobTiming, .sampleEvery = kReport});
    routes.read("adminJobs.failures", {.path = "/api/monitor/analytics/failures", .parameters = Json::object({{"limit", 50}}), .families = {"admin-jobs"},
                                       .describeValue = describeJobFailures, .sampleEvery = kReport});

    routes.read("adminQueue.status", {.path = "/api/monitor/transport/status", .families = {"admin-jobs"},
                                      .describeValue = describeQueue, .sampleEvery = kReport});
    routes.read("adminQueue.failed", {.path = "/api/monitor/transport/failed", .parts = Parts::Page, .size = 20, .families = {"admin-jobs"},
                                      .describeRow = describeFailedMessage, .sampleEvery = kReport});
    routes.read("adminQueue.failedMessage", {.path = "/api/monitor/transport/failed/{id}", .families = {"admin-jobs"}, .describeValue = describeFailedMessage});
    routes.write("adminQueue.retry", "POST", "/api/monitor/transport/failed/{id}/retry");
    routes.write("adminQueue.delete", "DELETE", "/api/monitor/transport/failed/{id}");
    routes.write("adminQueue.flush", "POST", "/api/monitor/transport/failed/flush?confirm=true");
}

void addScheduler(Registry &names, NamedRoutes &routes)
{
    routes.read("adminScheduler.jobs", {.path = "/api/admin/scheduler/jobs", .families = {"admin-jobs"}, .describeRow = describeScheduledJob});
    routes.read("adminScheduler.job", {.path = "/api/admin/scheduler/jobs/{id}", .families = {"admin-jobs"}, .describeValue = describeScheduledJob});
    routes.read("adminScheduler.commands", {.path = "/api/admin/scheduler/jobs/commands", .describeValue = describeScheduleCommands});
    routes.write("adminScheduler.create", "POST", "/api/admin/scheduler/jobs", scheduledJobToSave);
    routes.write("adminScheduler.update", "PUT", "/api/admin/scheduler/jobs/{id}", scheduledJobToSave);
    routes.write("adminScheduler.delete", "DELETE", "/api/admin/scheduler/jobs/{id}");
    routes.write("adminScheduler.pause", "POST", "/api/admin/scheduler/jobs/{id}/pause");
    routes.write("adminScheduler.resume", "POST", "/api/admin/scheduler/jobs/{id}/resume");
    routes.write("adminScheduler.enable", "POST", "/api/admin/scheduler/jobs/{id}/enable");
    routes.write("adminScheduler.disable", "POST", "/api/admin/scheduler/jobs/{id}/disable");
    routes.write("adminScheduler.trigger", "POST", "/api/admin/scheduler/jobs/{id}/trigger");
    names.addAction("adminScheduler.explain", [](const NamedCall &call) {
        return NamedReply{.value = Json::object({{"text", scheduleText(call.parameters["expression"].string())}})};
    });
}

void addMedia(NamedRoutes &routes, Loop &loop)
{
    routes.read("adminMedia.storage", {.path = "/api/admin/media/storage-stats", .families = {"admin-media"},
                                       .describeValue = describeStorage, .sampleEvery = kRunning});
    routes.read("adminMedia.missingImages", {.path = "/api/admin/media/missing-check", .describeValue = describeMissingImages});
    routes.write("adminMedia.pruneMissing", "POST", "/api/admin/media/prune-missing");
    routes.read("adminMedia.transcodes", {.path = "/api/transcode/sessions/", .families = {"admin-media"},
                                          .describeRow = [&loop](Json &session) { describeTranscode(session, loop.wallNow()); }, .sampleEvery = kRunning});
    routes.read("adminMedia.downloads", {.path = "/api/admin/downloads", .parts = Parts::Cursor, .size = 50, .families = {"admin-media"},
                                         .describeRow = describeDownload, .describeValue = describeDownloadStorage, .sampleEvery = kRunning,
                                         .moreFailure = "Could not load more downloads. Try again."});
    routes.write("adminMedia.discardDownload", "DELETE", "/api/admin/downloads/{download}");
}

void addAnalytics(Registry &names, NamedRoutes &routes)
{
    addCheck(names, "adminActivity.range", activityRange);
    routes.read("adminActivity.summary", {.path = "/api/admin/activity/summary", .families = {"activity"},
                                          .describeValue = describeActivitySummary, .sampleEvery = kReport});
    routes.read("adminActivity.engagement", {.path = "/api/admin/activity/engagement", .families = {"activity"},
                                             .describeValue = describeEngagement, .sampleEvery = kReport});
    routes.read("adminActivity.topTracks", {.path = "/api/admin/activity/top-tracks", .families = {"activity"}, .sampleEvery = kReport});
    routes.read("adminActivity.topArtists", {.path = "/api/admin/activity/top-artists", .families = {"activity"}, .sampleEvery = kReport});

    routes.read("adminRecommendations.coverage", {.path = "/api/admin/recommendations/coverage", .families = {"admin-metadata"},
                                                  .describeValue = describeCoverage, .sampleEvery = kReport});
    routes.read("adminRecommendations.sourceQuality", {.path = "/api/admin/recommendations/source-quality", .families = {"admin-metadata"},
                                                       .describeValue = describeSourceQuality, .sampleEvery = kReport});
    routes.read("adminRecommendations.freshness", {.path = "/api/admin/recommendations/freshness", .families = {"admin-metadata"},
                                                   .describeValue = describeFreshness, .sampleEvery = kReport});
    routes.read("adminRecommendations.jobs", {.path = "/api/admin/recommendations/jobs", .parameters = Json::object({{"limit", 5}}),
                                              .families = {"admin-metadata"}, .describeRow = describeRecommendationJob, .sampleEvery = kRunning});
    routes.read("adminRecommendations.job", {.path = "/api/admin/recommendations/jobs/{publicId}", .families = {"admin-metadata"},
                                             .describeValue = describeRecommendationJob, .sampleEvery = kRunning});
    routes.write("adminRecommendations.generate", "POST", "/api/admin/recommendations/generate");
    routes.write("adminRecommendations.cancel", "DELETE", "/api/admin/recommendations/jobs/{publicId}");
    routes.write("adminRecommendations.requeue", "POST", "/api/admin/recommendations/jobs/{publicId}/requeue");
}

void addPartiesAndRadio(NamedRoutes &routes)
{
    routes.read("adminParties.list", {.path = "/api/admin/parties", .families = {"admin-runtime"}, .describeRow = describeParty, .sampleEvery = kRunning});
    routes.read("adminParties.rooms", {.path = "/api/admin/party-rooms", .families = {"admin-runtime"}, .sampleEvery = kRunning});
    routes.write("adminParties.end", "DELETE", "/api/admin/parties/{publicId}");
    routes.write("adminParties.removeMember", "DELETE", "/api/admin/parties/{publicId}/members/{userPublicId}");
    routes.write("adminParties.deleteRoom", "DELETE", "/api/admin/party-rooms/{publicId}");
    routes.read("adminRadio.stations", {.path = "/api/radio/stations", .parts = Parts::Offset, .size = 500, .families = {"radio"}, .describeRow = describeStationReport});
    routes.read("adminRadio.countries", {.path = "/api/radio/countries", .families = {"radio"}, .describeRow = describeCountry});
}

} // namespace

void addAdminOperationsNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    NamedRoutes routes(names, loop, api, live);
    addLogs(names, routes, loop, api, live);
    addSpans(names, routes);
    addSettings(routes);
    addDiagnostics(routes);
    addJobs(names, routes, loop);
    addScheduler(names, routes);
    addMedia(routes, loop);
    addAnalytics(names, routes);
    addPartiesAndRadio(routes);
}

} // namespace baander::client
