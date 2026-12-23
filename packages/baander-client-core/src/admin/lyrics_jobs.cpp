#include "baander/client/admin/lyrics_jobs.h"

#include "baander/client/admin/figures.h"

#include <cstdint>
#include <initializer_list>
#include <string>
#include <utility>

namespace baander::client {

namespace {

struct Fact
{
    const char *code;
    const char *label;
};

std::string plainText(std::int64_t count)
{
    return std::to_string(count);
}

Json factsOf(const Json &from, std::string (*text)(std::int64_t), std::initializer_list<Fact> wanted)
{
    Json facts = Json::array();
    for (const auto &[code, label] : wanted) {
        facts.append(Json::object({{"code", code}, {"label", label}, {"value", text(from[code].integer())}}));
    }
    return facts;
}

} // namespace

void describeLyricsCoverage(Json &coverage)
{
    if (!coverage.isObject()) return;
    const double percentage = coverage["coveragePercentage"].number();
    coverage.set("percentageText", percentageText(percentage));
    coverage.set("level", percentage >= 80 ? "good" : percentage >= 50 ? "fair" : "poor");
    coverage.set("facts", factsOf(coverage, groupedText, {{"totalTracks", "Total tracks"}, {"tracksWithLyrics", "With lyrics"}, {"tracksWithoutLyrics", "Without lyrics"}}));
    Json sources = Json::array();
    for (const auto &[source, count] : coverage["bySource"].members()) {
        sources.append(Json::object({{"source", source}, {"countText", groupedText(count.integer())}}));
    }
    coverage.set("sources", std::move(sources));
}

void describeLyricsSync(Json &status)
{
    if (!status.isObject()) return;
    status.set("facts", factsOf(status, plainText, {{"recentJobs", "Jobs in the past 7 days"}, {"completedJobs", "Completed jobs"}, {"failedJobs", "Failed jobs"}}));
    if (!status["latestRun"].isObject()) return;
    Json &run = status.member("latestRun");
    run.set("facts", factsOf(run, plainText, {{"queued", "Queued"}, {"found", "Found"}, {"noMatch", "No match"},
                                   {"skippedNoArtist", "Skipped for a missing artist"}, {"skippedNoLength", "Skipped for a missing length"},
                                   {"rejected", "Rejected"}, {"unavailable", "Unavailable"}}));
}

void describeLyricsFetch(Json &fetch)
{
    const auto count = [&fetch](const char *name) { return std::to_string(fetch[name].integer()); };
    std::string message = "Enqueued " + count("jobsEnqueued") + " fetch jobs. Skipped " + count("skippedNoArtist")
        + " without an artist and " + count("skippedNoLength") + " without a length.";
    fetch.set("message", std::move(message));
}

} // namespace baander::client
