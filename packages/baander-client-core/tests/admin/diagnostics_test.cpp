#include "baander/client/admin/diagnostics.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("the statistics of the server add up its workers and name those that are missing")
{
    const auto worker = [](int id, double usage) {
        return Json::object({{"worker_id", id}, {"process", Json::object({{"uptime", 7800}})},
                             {"memory", Json::object({{"usage", usage}, {"peak", usage + 1}})}, {"coroutines", Json::object({{"coroutine_num", 3}})}});
    };
    Json stats = Json::object({
        {"workers", Json::array({worker(0, 10.255), worker(1, 20.5)})},
        {"missing_workers", Json::array({2})},
        {"worker_errors", Json::array({Json::object({{"worker_id", 3}, {"error", "gone"}})})},
        {"redis", Json::object({{"connected", true}, {"ping", true}, {"db_size", 12}, {"used_memory", 1.5}})},
        {"database", Json::object({{"connected", true}, {"deadlocks", 2}, {"transactions", 4000}, {"stats_reset", "2026-12-20T14:00:00Z"}})},
    });
    describeServerStats(stats);
    CHECK(stats["uptimeText"] == Json("2h 10m"));
    CHECK(stats["memoryText"] == Json("30.76 MB"));
    CHECK(stats["memoryPeakText"] == Json("Peak 32.76 MB"));
    CHECK(stats["workerFailures"] == Json("Worker 2 did not answer in time. Worker 3 failed: gone"));
    CHECK(stats["redisText"] == Json("Connected · ping PONG · DB size 12 · clients — · used 1.5 MB · max —"));
    CHECK(stats["databaseConnected"] == Json(true));
    CHECK(stats["databaseText"] == Json("Connected · deadlocks 2 · transactions 4000"));
    CHECK(stats["databaseCountsSince"] == Json("2026-12-20T14:00:00Z"));
    CHECK(stats["workers"].at(1)["memoryText"] == Json("20.5 / 21.5 MB"));
    CHECK(stats["workers"].at(1)["coroutineText"] == Json("3 / —"));

    Json nothing = Json::object({{"redis", Json::object({{"connected", false}, {"error", "refused"}})}, {"database", Json::object({{"connected", false}, {"error", "no route"}})}});
    describeServerStats(nothing);
    CHECK(nothing["databaseConnected"] == Json(false));
    CHECK(nothing["databaseText"] == Json("Disconnected: no route"));
    CHECK(nothing["databaseCountsSince"] == Json(""));
    CHECK(nothing["memoryText"] == Json("—"));
    CHECK(nothing["redisText"] == Json("Disconnected: refused"));
}

TEST_CASE("a health check names what fails")
{
    const auto check = [](const char *component, const char *status) { return Json::object({{"component", component}, {"status", status}}); };
    Json health = Json::object({{"status", "healthy"}, {"checks", Json::array({check("database", "healthy"), check("redis", "healthy")})}});
    describeHealth(health);
    CHECK(health["passed"].boolean());
    CHECK(health["message"] == Json("Health check passed: 2 checks healthy."));

    health = Json::object({{"status", "degraded"}, {"checks", Json::array({check("database", "healthy"), check("redis", "unhealthy")})}});
    describeHealth(health);
    CHECK_FALSE(health["passed"].boolean());
    CHECK(health["failing"] == Json::array({"redis"}));
    CHECK(health["message"] == Json("Health status: degraded · failing: redis"));
}

TEST_CASE("the results of the configuration check are sorted by what they concern")
{
    const auto result = [](const char *component, const char *status, const char *severity) {
        return Json::object({{"component", component}, {"status", status}, {"details", Json::object({{"severity", severity}})}});
    };
    Json check = Json::object({
        {"summary", Json::object({{"errors", 1}, {"warnings", 0}})},
        {"results", Json::array({result("cache", "healthy", ""), result("env_url", "unhealthy", "error"), result("app_secret", "degraded", "warning"), result("queue", "unknown", "")})},
    });
    describeConfigurationCheck(check);
    CHECK_FALSE(check["allPassed"].boolean());
    REQUIRE(check["categories"].size() == 2);
    CHECK(check["categories"].at(0)["title"] == Json("Environment Variables"));
    CHECK(check["categories"].at(0)["results"].at(0)["outcome"] == Json("FAIL"));
    CHECK(check["categories"].at(0)["results"].at(1)["outcome"] == Json("WARN"));
    CHECK(check["categories"].at(1)["results"].at(0)["outcome"] == Json("OK"));
    CHECK(check["categories"].at(1)["results"].at(1)["outcome"] == Json("N/A"));
}

TEST_CASE("rate limiters are listed by name")
{
    Json limiters = Json::object({{"limiters", Json::object({
        {"login", Json::object({{"policy", "sliding_window"}, {"limit", 5}, {"interval", "1 minute"}})},
        {"api", Json::object({{"policy", "token_bucket"}})},
    })}});
    describeRateLimiters(limiters);
    CHECK(limiters["limiters"].at(0)
          == Json::object({{"name", "api"}, {"policyText", "token_bucket"}, {"limitText", ""}, {"intervalText", "—"}, {"description", ""}}));
    CHECK(limiters["limiters"].at(1)["policyText"] == Json("Sliding Window"));
}
