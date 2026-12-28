#include "baander/client/admin/analytics.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <cmath>
#include <string>
#include <utility>

namespace baander::client {

namespace {

constexpr double kHour = 3600;
constexpr double kDay = 24 * kHour;

std::string ageText(const Json &age)
{
    const auto length = age.maybeNumber();
    if (!length) return "—";
    if (*length < kHour) return fixedText(std::floor(*length / 60), 0) + " minutes";
    if (*length < kDay) return fixedText(*length / kHour, 1) + " hours";
    return fixedText(*length / kDay, 1) + " days";
}

double shareOf(const Json &percentage) { return std::clamp(percentage.number() / 100, 0.0, 1.0); }

} // namespace

void describeActivitySummary(Json &summary)
{
    summary.set("playsText", figureText(summary["total_plays"]));
    summary.set("tracksText", figureText(summary["unique_tracks"]));
    summary.set("artistsText", figureText(summary["unique_artists"]));
    summary.set("listeningText", secondsText(summary["total_listening_time"].number()));
}

void describeEngagement(Json &engagement)
{
    engagement.set("usersText", figureText(engagement["active_users"]));
    engagement.set("playsPerUserText", fixedText(engagement["avg_plays_per_user"].number(), 1));
    engagement.set("sessionText", secondsText(std::round(engagement["avg_session_length"].number())));
}

std::expected<Json, Failure> activityRange(const Json &entered)
{
    const std::string from(trimmed(entered["from"].string()));
    const std::string to(trimmed(entered["to"].string()));
    if (from.empty() || to.empty()) return std::unexpected(failure("invalid_range", "Both date fields are required."));
    return Json::object({{"from", from}, {"to", to}});
}

void describeCoverage(Json &coverage)
{
    coverage.set("text", percentageText(coverage["coverage_percentage"].number()));
    coverage.set("share", shareOf(coverage["coverage_percentage"]));
    coverage.set("coveredText", figureText(coverage["tracks_with_recommendations"]) + " covered");
    coverage.set("uncoveredText", figureText(coverage["tracks_without_recommendations"]) + " uncovered");
    coverage.set("totalText", figureText(coverage["total_tracks"]) + " total");
    const auto measured = coverage["tracks_with_measured_sound"].maybeInteger();
    coverage.set("measuredText", measured ? groupedText(*measured) + " of " + groupedText(coverage["total_tracks"].integer()) + " songs measured for similar sound" : "");
}

void describeSourceQuality(Json &quality)
{
    Json sources = Json::array();
    for (const auto &[type, count] : quality["by_source_type"].members()) sources.append(Json::object({{"type", type}, {"count", count}}));
    quality.set("sources", std::move(sources));
    quality.set("confidenceText", percentageText(quality["avg_confidence_score"].number() * 100));
}

void describeFreshness(Json &freshness)
{
    const auto age = freshness["avg_age_seconds"].maybeNumber();
    freshness.set("ageText", ageText(freshness["avg_age_seconds"]));
    freshness.set("averageText", age ? "Avg age: " + fixedText(std::round(*age / kHour), 0) + 'h' : "");
    freshness.set("stale", age.value_or(0) > kDay);
}

void describeRecommendationJob(Json &job)
{
    const std::string status = job["status"].string();
    job.set("modeText", job["is_full"].boolean() ? "Full" : "Incremental");
    job.set("songsText", std::to_string(job["completed_songs"].integer()) + " / " + std::to_string(job["total_songs"].integer()) + " songs");
    job.set("percentText", percentageText(job["progress_percentage"].number()));
    job.set("share", shareOf(job["progress_percentage"]));
    job.set("canCancel", status == "pending" || status == "in_progress");
    job.set("canRequeue", status == "failed" || status == "cancelled");
}

} // namespace baander::client
