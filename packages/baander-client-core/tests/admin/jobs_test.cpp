#include "baander/client/admin/jobs.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

const WallTime kNow = *parseIsoTime("2026-12-22T12:00:00.400Z");

Json described(Json job)
{
    describeJob(job, kNow);
    return job;
}

} // namespace

TEST_CASE("the name of a job reads as words")
{
    CHECK(jobNameText("ScanLibraryCommand") == "Scan library");
    CHECK(jobNameText("ExecuteScheduledOccurrenceCommand") == "Execute scheduled occurrence");
    CHECK(jobNameText("PurgeExpiredOAuthCodesCommand") == "Purge expired OAuth codes");
    CHECK(jobNameText("ReadDVDMenuMessage") == "Read DVD menu");
    CHECK(jobNameText("ScanTVShows") == "Scan TV shows");
    CHECK(jobNameText("Scan") == "Scan");
    CHECK(jobNameText("Command") == "Command");
    CHECK(jobNameText("(unknown)") == "(unknown)");
    CHECK(jobNameText("") == "");
}

TEST_CASE("a job says how far it is and what can be done with it")
{
    Json job = described(Json::object({{"jobId", "j1"}, {"name", "ScanLibraryCommand"}, {"queue", "async"}, {"status", "running"}, {"attempt", 1},
                                       {"progress", 41.6}, {"startedAt", "2026-12-22T11:57:55Z"}, {"cancellable", true}}));
    CHECK(job["title"] == Json("Scan library"));
    CHECK(job["name"] == Json("ScanLibraryCommand"));
    CHECK(job["summary"] == Json("running · queue async · attempt 1 · 2m 5s"));
    CHECK(job["progressText"] == Json("42%"));
    CHECK(job["canCancel"].boolean());
    CHECK_FALSE(job["canRetry"].boolean());
    CHECK(job["durationText"] == Json("—"));

    job = described(Json::object({{"jobId", "j2"}, {"status", "failed"}, {"attempt", 3}, {"duration", 1.5}, {"progress", 20}}));
    CHECK(job["title"] == Json("j2"));
    CHECK(job["summary"] == Json("failed · queue — · attempt 3 · not started"));
    CHECK(job["progressText"] == Json(""));
    CHECK(job["durationText"] == Json("1.5s"));
    CHECK(job["canRetry"].boolean());
    job.set("retried", true);
    CHECK_FALSE(described(job)["canRetry"].boolean());
}

TEST_CASE("the counts of the jobs are summed")
{
    Json status = Json::object({{"counts", Json::object({{"queued", 2}, {"running", 1}, {"finished", 10}})},
                                {"running", Json::array({Json::object({{"jobId", "j1"}, {"queue", "async"}, {"progress", 5}})})}});
    describeJobCounts(status);
    CHECK(status["total"] == Json(13));
    CHECK(status["active"] == Json(3));
    CHECK(status["running"].at(0)["text"] == Json("j1 · async · 5%"));
}

TEST_CASE("the shares of the states are in one order and leave out what did not happen")
{
    Json summary = Json::object({{"statusCounts", Json::object({{"failed", 1}, {"cancelled", 0}, {"finished", 3}, {"stuck", 4}})},
                                 {"successRate", 0.75}, {"throughputPerHour", 12.34}});
    describeJobSummary(summary);
    CHECK(summary["shares"].size() == 3);
    CHECK(summary["shares"].at(0)["text"] == Json("Finished 3 (37.5%)"));
    CHECK(summary["shares"].at(1)["label"] == Json("Failed"));
    CHECK(summary["shares"].at(2)["status"] == Json("stuck"));
    CHECK(summary["successText"] == Json("75%"));
    CHECK(summary["throughputText"] == Json("12.3/hr"));
    CHECK_FALSE(summary["empty"].boolean());

    Json nothing = Json::object({{"statusCounts", Json::array()}});
    describeJobSummary(nothing);
    CHECK(nothing["empty"].boolean());
}

TEST_CASE("times and exceptions are compared with the largest")
{
    Json timing = Json::object({{"executionTimes", Json::array({Json::object({{"name", "SyncMetadataCommand"}, {"avg", 6}, {"median", 0.25}, {"p95", 125}})})},
                                {"queueLatency", Json::array({Json::object({{"avg", 0.02}})})}});
    describeJobTiming(timing);
    CHECK(timing["executionTimes"].at(0)["title"] == Json("Sync metadata"));
    CHECK(timing["executionTimes"].at(0)["averageText"] == Json("6.0s"));
    CHECK(timing["executionTimes"].at(0)["medianText"] == Json("250ms"));
    CHECK(timing["executionTimes"].at(0)["p95Text"] == Json("2m 5s"));
    CHECK(timing["executionTimes"].at(0)["medianShare"] == Json(0.002));
    CHECK(timing["executionTimes"].at(0)["p95Share"] == Json(1));
    CHECK(timing["queueLatency"].at(0)["averageText"] == Json("20ms"));

    Json failures = Json::object({{"retryFrequency", Json::object({{"retried", 1}, {"total", 4}, {"rate", 0.25}})},
                                  {"topExceptionClasses", Json::array({Json::object({{"class", "App\\Scan\\Failed"}, {"count", 2}}), Json::object({{"class", "Error"}, {"count", 1}})})},
                                  {"recentFailures", Json::array({Json::object({{"jobId", "j1"}, {"name", "SendEmailCommand"}}), Json::object({{"jobId", "j2"}})})}});
    describeJobFailures(failures);
    CHECK(failures["recentFailures"].at(0)["title"] == Json("Send email"));
    CHECK(failures["recentFailures"].at(1)["title"] == Json("j2"));
    CHECK(failures["retryText"] == Json("Retries: 1/4 (25%)"));
    CHECK(failures["topExceptionClasses"].at(0)["label"] == Json("Failed"));
    CHECK(failures["topExceptionClasses"].at(1)["share"] == Json(0.5));
}

TEST_CASE("a queue and its failed messages are described")
{
    Json queue = Json::object({{"consumerName", "worker-1"}, {"consumerRunning", true}, {"failedQueueDepth", 2}});
    describeQueue(queue);
    CHECK(queue["consumerText"] == Json("worker-1 (running)"));
    CHECK(queue["failedCount"] == Json(2));

    Json message = Json::object({{"id", "7"}, {"messageClass", "Scan"}, {"errorClass", "Failed"}, {"errorMessage", "No disk"}});
    describeFailedMessage(message);
    CHECK(message["title"] == Json("Scan · 7 · Failed"));
    CHECK(message["errorText"] == Json("Failed: No disk"));
}

TEST_CASE("a range of hours is exactly as long as it says")
{
    CHECK(*jobRange(Json::object({{"hours", 24}}), kNow) == Json::object({{"from", "2026-12-21T12:00:00Z"}, {"to", "2026-12-22T12:00:00Z"}}));
    CHECK(*jobRange(Json::object({{"from", " a "}, {"to", "b"}}), kNow) == Json::object({{"from", "a"}, {"to", "b"}}));
    CHECK(jobRange(Json::object({{"from", "a"}, {"to", " "}}), kNow).error().message == "Both range fields are required.");
}
