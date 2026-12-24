#include "baander/client/app/admin_operations_names.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <string_view>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"admin-runtime", "admin-jobs", "admin-metadata", "admin-media", "admin-security", "admin-settings", "admin-alerts", "activity", "radio"};
        goLive();
        addAdminOperationsNames(names, clock.loop, api, live);
        first = http.count();
    }

    void watch(std::string_view name, Json parameters = Json::object())
    {
        commands = std::make_shared<Signal<WatchCommand>>();
        connection = names.watch(name, {.parameters = std::move(parameters), .commands = commands}, [this](NamedOutcome outcome) { take(std::move(outcome)); });
    }
    void call(std::string_view name, Json parameters = Json::object())
    {
        outcome.reset();
        connection = names.call(name, {.parameters = std::move(parameters)}, [this](NamedOutcome answer) { take(std::move(answer)); });
    }
    void take(NamedOutcome answer) { outcome = std::make_unique<NamedOutcome>(std::move(answer)); }
    const Json &value() const { return (*outcome)->value; }

    void answer(Json data) { http.last().answer(200, Json::object({{"data", std::move(data)}})); }
    std::string asked() { return http.last().target().substr(std::string_view("https://music.baander.app").size()); }
    std::size_t count() const { return http.count() - first; }

    Registry names;
    std::shared_ptr<Signal<WatchCommand>> commands;
    std::unique_ptr<NamedOutcome> outcome;
    std::size_t first = 0;
    Connection connection;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "what runs on the server is read again as often as it changes")
{
    struct Sampled
    {
        const char *name;
        const char *family;
        /** 0 for data that the server announces. */
        seconds every;
    };
    const Json report = Json::object({{"from", "a"}, {"to", "b"}});
    for (const auto &[name, family, every] : {
             Sampled{"adminLogs.sources", "admin-runtime", 5s}, Sampled{"adminSpans.list", "admin-runtime", 10s},
             Sampled{"adminDiagnostics.stats", "admin-runtime", 5s}, Sampled{"adminDiagnostics.coroutines", "admin-runtime", 5s},
             Sampled{"adminDiagnostics.workers", "admin-runtime", 5s}, Sampled{"adminDiagnostics.configuration", "admin-runtime", 30s},
             Sampled{"adminDiagnostics.rateLimiters", "admin-security", 5s}, Sampled{"adminDiagnostics.alerts", "admin-alerts", 0s},
             Sampled{"adminJobs.status", "admin-jobs", 5s},
             Sampled{"adminJobs.list", "admin-jobs", 5s}, Sampled{"adminJobs.summary", "admin-jobs", 30s},
             Sampled{"adminJobs.timing", "admin-jobs", 30s}, Sampled{"adminJobs.failures", "admin-jobs", 30s},
             Sampled{"adminQueue.status", "admin-jobs", 30s}, Sampled{"adminQueue.failed", "admin-jobs", 30s},
             Sampled{"adminScheduler.jobs", "admin-jobs", 0s}, Sampled{"adminMedia.storage", "admin-media", 5s},
             Sampled{"adminMedia.transcodes", "admin-media", 5s}, Sampled{"adminMedia.downloads", "admin-media", 5s},
             Sampled{"adminActivity.summary", "activity", 30s}, Sampled{"adminActivity.engagement", "activity", 30s},
             Sampled{"adminActivity.topTracks", "activity", 30s}, Sampled{"adminActivity.topArtists", "activity", 30s},
             Sampled{"adminRecommendations.coverage", "admin-metadata", 30s}, Sampled{"adminRecommendations.sourceQuality", "admin-metadata", 30s},
             Sampled{"adminRecommendations.freshness", "admin-metadata", 30s}, Sampled{"adminRecommendations.jobs", "admin-metadata", 5s},
             Sampled{"adminParties.list", "admin-runtime", 5s}, Sampled{"adminParties.rooms", "admin-runtime", 5s},
             Sampled{"adminRadio.stations", "radio", 0s}, Sampled{"adminRadio.countries", "radio", 0s},
         }) {
        CAPTURE(name);
        watch(name, report);
        answer(Json::object());
        const std::size_t before = count();
        pass(every > 0s ? milliseconds(every) - 100ms : 2min);
        CHECK(count() == before);
        if (every > 0s) {
            pass(400ms);
            CHECK(count() == before + 1);
            answer(Json::object());
        }
        const std::size_t sampled = count();
        change(family);
        pass(1s);
        CHECK(count() == sampled + 1);
        answer(Json::object());
        connection = {};
    }
}

TEST_CASE_FIXTURE(Fixture, "what cannot be undone is confirmed to the server")
{
    call("adminQueue.flush");
    CHECK(asked() == "/api/monitor/transport/failed/flush?confirm=true");
    CHECK(http.last().request.method == "POST");
    call("adminDiagnostics.clearRateLimiters");
    CHECK(asked() == "/api/monitor/rate-limiters/clear?confirm=true");
    CHECK(http.last().request.method == "DELETE");
}

TEST_CASE_FIXTURE(Fixture, "a refused entry sends nothing")
{
    call("adminSettings.save", Json::object({{"definition", Json::object({{"key", "k"}, {"type", "integer"}, {"max", 5}})}, {"value", "6"}}));
    REQUIRE(outcome);
    CHECK(outcome->error().message == "Value must be at most 5.");
    call("adminScheduler.create", Json::object({{"name", ""}}));
    CHECK(outcome->error().message == "Name is required.");
    call("adminLogs.query", Json::object({{"sql", "SELECT 1"}, {"filter", Json::object({{"since", "x"}})}}));
    CHECK(outcome->error().code == "invalid_filter");
    call("adminLogs.entries", Json::object({{"since", "x"}}));
    CHECK(outcome->error().code == "invalid_filter");
    CHECK(count() == 0);

    call("adminScheduler.update", Json::object({{"id", "j1"}, {"name", "Clean"}, {"expression", "0 6 * * *"}, {"jobType", "console"}, {"command", "app:clean"}}));
    CHECK(asked() == "/api/admin/scheduler/jobs/j1");
    CHECK(http.last().request.method == "PUT");
    CHECK_FALSE(Json::parse(http.last().request.body)->contains("id"));
}

TEST_CASE_FIXTURE(Fixture, "a query of the logs is sent with fixed times and answers with text")
{
    call("adminLogs.query", Json::object({{"sql", "SELECT 1"}, {"allowPartial", true}, {"filter", Json::object({{"range", "5m"}})}}));
    CHECK(asked() == "/api/admin/logs/query");
    const Json sent = *Json::parse(http.last().request.body);
    CHECK(sent["sql"] == Json("SELECT 1"));
    CHECK(sent["allowPartial"].boolean());
    CHECK(sent["filter"]["since"].string().starts_with("2026-12-22T11:55:"));
    answer(Json::object({{"columns", Json::array({"n"})}, {"rows", Json::array({Json::array({nullptr})})}}));
    CHECK(value()["rows"].at(0) == Json::array({"NULL"}));
}

TEST_CASE_FIXTURE(Fixture, "a screen follows the logs and grows them")
{
    const auto record = [](const char *id) { return Json::object({{"id", id}, {"timestamp", "2026-12-22T11:59:00Z"}}); };
    watch("adminLogs.entries", Json::object({{"range", "1h"}}));
    CHECK(value()["loading"].boolean());
    answer(Json::object({{"items", Json::array({record("b")})}, {"nextCursor", "c"}}));
    CHECK(value()["change"]["inserted"].at(0)["records"].size() == 1);
    CHECK_FALSE(value()["complete"].boolean());

    (*commands)(WatchCommand::Hold);
    pass(1min);
    CHECK(count() == 1);
    (*commands)(WatchCommand::More);
    CHECK(asked().find("cursor=c") != std::string::npos);
    answer(Json::object({{"items", Json::array({record("a")})}}));
    CHECK(value()["change"]["count"] == Json(2));
    CHECK(value()["complete"].boolean());
    (*commands)(WatchCommand::Release);
    CHECK(count() == 3);

    (*commands)(WatchCommand::Retry);
    CHECK(value()["change"]["reset"].boolean());

    call("adminLogs.entries", Json::object({{"range", "1h"}}));
    CHECK_FALSE(outcome);
    answer(Json::object({{"items", Json::array({record("b")})}}));
    CHECK(value()["value"]["count"] == Json(1));
}

TEST_CASE_FIXTURE(Fixture, "what a person enters is checked without the server")
{
    call("adminJobs.range", Json::object({{"hours", 24}}));
    CHECK(value()["from"].string().starts_with("2026-12-21T12:0"));
    call("adminActivity.range", Json::object({{"from", ""}}));
    CHECK(outcome->error().message == "Both date fields are required.");
    call("adminSpans.checkDurations", Json::object({{"min", "x"}}));
    CHECK(value()["minError"] == Json("Enter zero or more milliseconds."));
    call("adminScheduler.explain", Json::object({{"expression", "* * * * *"}}));
    CHECK(value()["text"] == Json("Runs every minute"));
    CHECK(count() == 0);
}

TEST_CASE_FIXTURE(Fixture, "the jobs grow by a cursor")
{
    watch("adminJobs.list", Json::object({{"status", "failed"}}));
    CHECK(asked() == "/api/monitor/jobs?limit=25&status=failed");
    answer(Json::object({{"items", Json::array({Json::object({{"jobId", "j1"}, {"status", "failed"}})})}, {"next_cursor", "c1"}, {"has_next_page", true}}));
    CHECK(value()["rows"].at(0)["canRetry"].boolean());
    CHECK_FALSE(value()["complete"].boolean());
    (*commands)(WatchCommand::More);
    CHECK(asked() == "/api/monitor/jobs?cursor=c1&limit=25&status=failed");
}

TEST_CASE_FIXTURE(Fixture, "the downloads grow by a cursor and keep the storage they take")
{
    watch("adminMedia.downloads");
    CHECK(asked() == "/api/admin/downloads?limit=50");
    const auto page = [this](const char *id, Json next) {
        http.last().answer(200, Json::object({{"data", Json::array({Json::object({{"id", id}, {"state", "ready"}})})},
                                              {"meta", Json::object({{"storageInUseBytes", 1000}, {"storageLimitBytes", 2000}, {"nextCursor", std::move(next)}})}}));
    };
    page("d2", "d2");
    CHECK(value()["rows"].size() == 1);
    CHECK_FALSE(value()["complete"].boolean());
    (*commands)(WatchCommand::More);
    CHECK(asked() == "/api/admin/downloads?cursor=d2&limit=50");
    page("d1", Json());
    CHECK(value()["rows"].size() == 2);
    CHECK(value()["complete"].boolean());
    CHECK(value()["value"]["storageInUseBytes"] == Json(1000));
}
