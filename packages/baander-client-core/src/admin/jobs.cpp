#include "baander/client/admin/jobs.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <string>
#include <utility>

namespace baander::client {

namespace {

/** The order in which the states of jobs are shown. */
constexpr std::array<std::string_view, 5> kStates{"finished", "failed", "cancelled", "running", "queued"};

double numberOf(const Json &job, const char *name) { return job[name].number(); }

std::string percentText(double share, int decimals) { return fixedText(share * 100, decimals) + '%'; }

/** How long a job ran or waited, from the seconds that the server gives. */
std::string timeText(double seconds) { return millisecondsText(seconds * 1000); }

std::string elapsedText(const Json &job, WallTime now)
{
    const auto started = parseIsoTime(job["startedAt"].string());
    if (!started) return "not started";
    const auto finished = parseIsoTime(job["finishedAt"].string());
    return secondsText(std::chrono::duration<double>(finished.value_or(now) - *started).count());
}

bool isUpper(char letter) { return letter >= 'A' && letter <= 'Z'; }

bool isLower(char letter) { return letter >= 'a' && letter <= 'z'; }

std::string titleOf(const Json &job, std::string_view otherwise = {})
{
    const auto name = job["name"].maybeString();
    return name ? jobNameText(*name) : job["jobId"].string(std::string(otherwise));
}

std::string isoSeconds(WallTime time)
{
    return isoTime(time).substr(0, 19) + 'Z';
}

} // namespace

std::string jobNameText(std::string_view className)
{
    constexpr std::string_view kOAuth = "OAuth";
    for (const std::string_view suffix : {std::string_view("Command"), std::string_view("Message")}) {
        if (className.size() > suffix.size() && className.ends_with(suffix)) {
            className.remove_suffix(suffix.size());
            break;
        }
    }
    std::vector<std::string> words;
    while (!className.empty()) {
        std::size_t end = 1;
        if (className.starts_with(kOAuth)) {
            end = kOAuth.size();
        } else if (className.size() > 1 && isUpper(className[0]) && isUpper(className[1])) {
            while (end < className.size() && isUpper(className[end])) ++end;
            if (end < className.size() && isLower(className[end])) --end;
        } else {
            while (end < className.size() && !isUpper(className[end])) ++end;
        }
        const std::string_view word = className.substr(0, end);
        const bool spelled = word == kOAuth || (word.size() > 1 && isUpper(word[1]));
        words.push_back(words.empty() || spelled ? std::string(word) : lowered(word));
        className.remove_prefix(end);
    }
    return join(words, " ");
}

void describeJobCounts(Json &status)
{
    const Json counts = status["counts"];
    std::int64_t total = 0;
    for (const auto &[state, count] : counts.members()) total += count.integer();
    status.set("total", total);
    status.set("active", counts["queued"].integer() + counts["running"].integer());
    for (Json &job : status.member("running").mutableItems()) {
        const auto progress = job["progress"].maybeNumber();
        job.set("text", titleOf(job, "Job") + " · " + job["queue"].string()
            + (progress ? " · " + figureText(job["progress"]) + '%' : std::string()));
    }
}

void describeJob(Json &job, WallTime now)
{
    const std::string status = job["status"].string();
    const std::string elapsed = elapsedText(job, now);
    const auto duration = job["duration"].maybeNumber();
    const auto progress = job["progress"].maybeNumber();
    job.set("title", titleOf(job));
    job.set("elapsedText", elapsed);
    job.set("summary", status + " · queue " + job["queue"].maybeString().value_or("—") + " · attempt " + figureText(job["attempt"]) + " · " + elapsed);
    job.set("progressText", status == "running" && progress ? fixedText(*progress, 0) + '%' : "");
    job.set("durationText", duration ? timeText(*duration) : "—");
    job.set("canRetry", status == "failed" && !job["retried"].boolean());
    job.set("canCancel", job["cancellable"].boolean());
}

void describeJobSummary(Json &summary)
{
    const Json counts = summary["statusCounts"];
    std::int64_t total = 0;
    std::vector<std::pair<std::string, std::int64_t>> shown;
    for (const auto &[status, count] : counts.members()) {
        if (count.integer() <= 0) continue;
        total += count.integer();
        shown.emplace_back(status, count.integer());
    }
    std::ranges::stable_sort(shown, {}, [](const auto &entry) { return std::ranges::find(kStates, entry.first) - kStates.begin(); });
    Json shares = Json::array();
    for (const auto &[status, count] : shown) {
        const double share = static_cast<double>(count) / static_cast<double>(total);
        const std::string label = capitalized(status);
        shares.append(Json::object({
            {"status", status}, {"label", label}, {"count", count}, {"share", share},
            {"text", label + ' ' + std::to_string(count) + " (" + percentText(share, 1) + ')'},
        }));
    }
    const double throughput = numberOf(summary, "throughputPerHour");
    summary.set("empty", shares.empty() && throughput <= 0);
    summary.set("shares", std::move(shares));
    summary.set("successText", percentText(numberOf(summary, "successRate"), 0));
    summary.set("throughputText", fixedText(throughput, 1) + "/hr");
}

void describeJobTiming(Json &timing)
{
    constexpr std::array<std::pair<const char *, const char *>, 3> kFigures{{{"avg", "average"}, {"median", "median"}, {"p95", "p95"}}};
    double longest = 0;
    for (const Json &time : timing["executionTimes"].items()) {
        for (const auto &[figure, name] : kFigures) longest = std::max(longest, numberOf(time, figure));
    }
    for (Json &time : timing.member("executionTimes").mutableItems()) {
        time.set("title", jobNameText(time["name"].string()));
        for (const auto &[figure, name] : kFigures) {
            const double value = numberOf(time, figure);
            time.set(std::string(name) + "Text", timeText(value));
            time.set(std::string(name) + "Share", longest > 0 ? value / longest : 0.0);
        }
    }
    for (Json &latency : timing.member("queueLatency").mutableItems()) latency.set("averageText", timeText(numberOf(latency, "avg")));
}

void describeJobFailures(Json &failures)
{
    const Json retries = failures["retryFrequency"];
    failures.set("retryText", retries.isNull() ? "" : "Retries: " + figureText(retries["retried"]) + '/' + figureText(retries["total"]) + " ("
        + percentText(numberOf(retries, "rate"), 0) + ')');
    double most = 1;
    for (const Json &entry : failures["topExceptionClasses"].items()) most = std::max(most, numberOf(entry, "count"));
    for (Json &entry : failures.member("topExceptionClasses").mutableItems()) {
        const std::string name = entry["class"].string();
        entry.set("label", name.substr(name.rfind('\\') + 1));
        entry.set("share", numberOf(entry, "count") / most);
    }
    for (Json &failure : failures.member("recentFailures").mutableItems()) failure.set("title", titleOf(failure));
}

void describeQueue(Json &queue)
{
    queue.set("failedCount", queue["failedQueueDepth"].integer());
    queue.set("consumerText", queue["consumerName"].maybeString().value_or("—") + (queue["consumerRunning"].boolean() ? " (running)" : " (stopped)"));
}

void describeFailedMessage(Json &message)
{
    const auto error = message["errorClass"].maybeString();
    const auto reason = message["errorMessage"].maybeString();
    message.set("title", message["messageClass"].maybeString().value_or("Message") + " · " + figureText(message["id"]) + (error ? " · " + *error : std::string()));
    message.set("errorText", error.value_or("—") + (reason ? ": " + *reason : std::string()));
}

std::expected<Json, Failure> jobRange(const Json &entered, WallTime now)
{
    if (const auto hours = entered["hours"].maybeInteger()) {
        const auto to = std::chrono::floor<seconds>(now);
        return Json::object({{"from", isoSeconds(to - std::chrono::hours(*hours))}, {"to", isoSeconds(to)}});
    }
    const std::string from(trimmed(entered["from"].string()));
    const std::string to(trimmed(entered["to"].string()));
    if (from.empty() || to.empty()) return std::unexpected(failure("invalid_range", "Both range fields are required."));
    return Json::object({{"from", from}, {"to", to}});
}

} // namespace baander::client
