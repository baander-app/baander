#include "baander/client/admin/diagnostics.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"

#include <array>
#include <cmath>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr auto kPolicies = std::to_array<Label>({{"sliding_window", "Sliding Window"}, {"fixed_window", "Fixed Window"}});

std::string uptimeOf(const Json &worker)
{
    const auto uptime = worker["process"]["uptime"].maybeNumber();
    return uptime ? uptimeText(*uptime) : "—";
}

std::string pairText(const Json &value, const Json &peak)
{
    return figureText(value) + " / " + figureText(peak);
}

std::string megabytes(const Json &workers, const char *figure)
{
    double total = 0;
    for (const Json &worker : workers.items()) total += worker["memory"][figure].number();
    return Json(std::round(total * 100) / 100).dump() + " MB";
}

/** Names every worker that is missing from the answer, so that a partial one never looks complete. */
std::string workerFailures(const Json &snapshot)
{
    std::vector<std::string> failures;
    for (const Json &id : snapshot["missing_workers"].items()) failures.push_back("Worker " + figureText(id) + " did not answer in time.");
    for (const Json &entry : snapshot["worker_errors"].items()) {
        failures.push_back("Worker " + figureText(entry["worker_id"]) + " failed: " + entry["error"].string());
    }
    return join(failures, " ");
}

std::string redisText(const Json &redis)
{
    if (!redis["connected"].boolean()) {
        const auto error = redis["error"].maybeString();
        return "Disconnected" + (error ? ": " + *error : std::string());
    }
    const auto memory = [&redis](const char *name) {
        return redis[name].isNull() ? std::string("—") : figureText(redis[name]) + " MB";
    };
    const Json &ping = redis["ping"];
    return std::string("Connected · ping ") + (ping.boolean() || ping.maybeString() ? "PONG" : "failed") + " · DB size " + figureText(redis["db_size"])
        + " · clients " + figureText(redis["connected_clients"]) + " · used " + memory("used_memory") + " · max " + memory("maxmemory");
}

std::string databaseText(const Json &database)
{
    if (!database["connected"].boolean()) {
        const auto error = database["error"].maybeString();
        return "Disconnected" + (error ? ": " + *error : std::string());
    }
    return "Connected · deadlocks " + figureText(database["deadlocks"]) + " · transactions " + figureText(database["transactions"]);
}

std::string outcomeOf(const Json &result)
{
    const std::string status = result["status"].string();
    const std::string severity = result["details"]["severity"].string();
    if (status == "healthy") return "OK";
    if (severity == "error" || status == "unhealthy") return "FAIL";
    return severity == "warning" ? "WARN" : "N/A";
}

bool isEnvironment(const std::string &component)
{
    return component.starts_with("env") || component == "app_secret" || component == "oauth_keys" || component == "api_keys";
}

} // namespace

void describeServerStats(Json &stats)
{
    const Json workers = stats["workers"];
    const Json redis = stats["redis"];
    stats.set("uptimeText", workers.empty() ? "—" : uptimeOf(workers.at(0)));
    stats.set("memoryText", workers.empty() ? "—" : megabytes(workers, "usage"));
    stats.set("memoryPeakText", workers.empty() ? "—" : "Peak " + megabytes(workers, "peak"));
    stats.set("redisConnected", redis["connected"].boolean());
    stats.set("redisText", redisText(redis));
    if (const Json database = stats["database"]; !database.isNull()) {
        stats.set("databaseConnected", database["connected"].boolean());
        stats.set("databaseText", databaseText(database));
        stats.set("databaseCountsSince", database["stats_reset"].string());
    }
    stats.set("workerFailures", workerFailures(stats));
    for (Json &worker : stats.member("workers").mutableItems()) {
        const Json memory = worker["memory"];
        const Json coroutines = worker["coroutines"];
        worker.set("uptimeText", uptimeOf(worker));
        worker.set("memoryText", pairText(memory["usage"], memory["peak"]) + " MB");
        worker.set("realMemoryText", pairText(memory["real"], memory["real_peak"]) + " MB");
        worker.set("coroutineText", pairText(coroutines["coroutine_num"], coroutines["coroutine_peak_num"]));
    }
}

void describeCoroutines(Json &statistics)
{
    statistics.set("workerFailures", workerFailures(statistics));
    for (Json &worker : statistics.member("workers").mutableItems()) {
        worker.set("count", figureText(worker["coroutines"]["coroutine_num"]));
        worker.set("peak", figureText(worker["coroutines"]["coroutine_peak_num"]));
        worker.set("activeCount", worker["active_cids"].size());
        worker.set("channelCount", worker["channels"].size());
    }
}

void describeWorkerPools(Json &pools)
{
    const Json &http = pools["http_workers"];
    pools.set("text", "HTTP total " + figureText(http["total"]) + " · active " + figureText(http["active"]) + " · idle " + figureText(http["idle"])
        + " · user workers " + figureText(pools["user_workers"]["total"]));
}

void describeHealth(Json &health)
{
    const Json &checks = health["checks"];
    std::vector<std::string> failing;
    for (const Json &check : checks.items()) {
        if (check["status"].string() != "healthy") failing.push_back(check["component"].string("check"));
    }
    const bool passed = failing.empty() && health["status"].string() == "healthy";
    std::string message = passed ? "Health check passed: " + std::to_string(checks.size()) + " checks healthy."
                                 : "Health status: " + health["status"].string("unknown");
    if (!failing.empty()) message += " · failing: " + join(failing, ", ");
    health.set("passed", passed);
    health.set("failing", Json::Array(failing.begin(), failing.end()));
    health.set("message", std::move(message));
}

void describeRateLimiters(Json &limiters)
{
    Json list = Json::array();
    for (const auto &[name, limiter] : limiters["limiters"].members()) {
        list.append(Json::object({
            {"name", name},
            {"policyText", labelIn(kPolicies, limiter["policy"].string())},
            {"limitText", limiter["limit"].isNull() ? "" : figureText(limiter["limit"])},
            {"intervalText", figureText(limiter["interval"])},
            {"description", limiter["description"].string()},
        }));
    }
    limiters.set("limiters", std::move(list));
}

void describeConfigurationCheck(Json &check)
{
    Json environment = Json::array();
    Json framework = Json::array();
    for (Json result : check["results"].items()) {
        result.set("outcome", outcomeOf(result));
        (isEnvironment(result["component"].string()) ? environment : framework).append(std::move(result));
    }
    Json categories = Json::array();
    if (!environment.empty()) categories.append(Json::object({{"title", "Environment Variables"}, {"results", std::move(environment)}}));
    if (!framework.empty()) categories.append(Json::object({{"title", "Framework Config"}, {"results", std::move(framework)}}));
    check.set("allPassed", check["summary"]["errors"].integer() == 0 && check["summary"]["warnings"].integer() == 0);
    check.set("categories", std::move(categories));
}

} // namespace baander::client
