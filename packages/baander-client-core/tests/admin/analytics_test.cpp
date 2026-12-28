#include "baander/client/admin/analytics.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("activity is written for a person")
{
    Json summary = Json::object({{"total_plays", 12}, {"total_listening_time", 7800}});
    describeActivitySummary(summary);
    CHECK(summary["playsText"] == Json("12"));
    CHECK(summary["tracksText"] == Json("—"));
    CHECK(summary["listeningText"] == Json("2h 10m"));

    Json engagement = Json::object({{"active_users", 3}, {"avg_plays_per_user", 4.25}, {"avg_session_length", 89.6}});
    describeEngagement(engagement);
    CHECK(engagement["playsPerUserText"] == Json("4.3"));
    CHECK(engagement["sessionText"] == Json("1m 30s"));

    CHECK(activityRange(Json::object({{"from", "2026-12-01"}, {"to", ""}})).error().message == "Both date fields are required.");
    CHECK(*activityRange(Json::object({{"from", " 2026-12-01"}, {"to", "2026-12-22"}})) == Json::object({{"from", "2026-12-01"}, {"to", "2026-12-22"}}));
}

TEST_CASE("recommendations are stale after a day")
{
    const auto freshness = [](Json age) {
        Json value = Json::object({{"avg_age_seconds", std::move(age)}});
        describeFreshness(value);
        return value;
    };
    CHECK(freshness(nullptr)["ageText"] == Json("—"));
    CHECK(freshness(nullptr)["averageText"] == Json(""));
    CHECK_FALSE(freshness(nullptr)["stale"].boolean());
    CHECK(freshness(1'799)["ageText"] == Json("29 minutes"));
    CHECK(freshness(5'400)["ageText"] == Json("1.5 hours"));
    CHECK(freshness(5'400)["averageText"] == Json("Avg age: 2h"));
    CHECK_FALSE(freshness(86'400)["stale"].boolean());
    CHECK(freshness(129'600)["stale"].boolean());
    CHECK(freshness(129'600)["ageText"] == Json("1.5 days"));
}

TEST_CASE("coverage, sources and runs are described")
{
    Json coverage = Json::object({{"coverage_percentage", 62.5}, {"tracks_with_recommendations", 5}, {"tracks_without_recommendations", 3}, {"total_tracks", 8}});
    describeCoverage(coverage);
    CHECK(coverage["text"] == Json("62.5%"));
    CHECK(coverage["share"] == Json(0.625));
    CHECK(coverage["uncoveredText"] == Json("3 uncovered"));
    CHECK(coverage["measuredText"] == Json(""));

    Json measured = Json::object({{"total_tracks", 1000}, {"tracks_with_measured_sound", 412}});
    describeCoverage(measured);
    CHECK(measured["measuredText"] == Json("412 of 1,000 songs measured for similar sound"));

    Json quality = Json::object({{"avg_confidence_score", 0.875}, {"by_source_type", Json::object({{"genre", 3}})}});
    describeSourceQuality(quality);
    CHECK(quality["confidenceText"] == Json("87.5%"));
    CHECK(quality["sources"] == Json::array({Json::object({{"type", "genre"}, {"count", 3}})}));

    const auto run = [](const char *status) {
        Json job = Json::object({{"status", status}, {"is_full", true}, {"completed_songs", 5}, {"total_songs", 10}, {"progress_percentage", 150}});
        describeRecommendationJob(job);
        return job;
    };
    CHECK(run("in_progress")["modeText"] == Json("Full"));
    CHECK(run("in_progress")["songsText"] == Json("5 / 10 songs"));
    CHECK(run("in_progress")["share"] == Json(1));
    CHECK(run("in_progress")["canCancel"].boolean());
    CHECK_FALSE(run("in_progress")["canRequeue"].boolean());
    CHECK(run("cancelled")["canRequeue"].boolean());
    CHECK_FALSE(run("completed")["canRequeue"].boolean());
}
