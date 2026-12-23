#include "baander/client/members/offline_report_queue.h"

#include "support/fake_http.h"
#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>

using namespace baander::client;

namespace {

struct Fixture : test::LiveFixture
{
    static QueuedReport report(int second)
    {
        return {.path = "/api/activity/videos/video-1/progress",
                .body = Json::object({{"reportedAt", "2026-12-22T12:00:0" + std::to_string(second) + "Z"}, {"positionSeconds", 12.5}})};
    }

    bool ready = false;
    std::optional<OfflineReportQueue> queue{std::in_place, api, [this] { return ready; }};
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "reports wait for the connection and go out one after another as they were")
{
    queue->add(report(1));
    queue->add(report(2));
    CHECK(http.count() == 0);
    ready = true;
    queue->flush();
    queue->flush();
    REQUIRE(http.count() == 1);
    CHECK(http.last().request.method == "POST");
    CHECK(http.last().request.url.path() == "/api/activity/videos/video-1/progress");
    CHECK(http.last().json() == report(1).body);

    http.last().answer(200);
    REQUIRE(http.count() == 2);
    CHECK(http.last().json() == report(2).body);
    http.last().answer(200);
    CHECK(queue->reports().empty());
    CHECK(http.count() == 2);

    queue->add(report(3));
    CHECK(http.count() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a report stays until the server has answered it")
{
    ready = true;
    queue->add(report(1));
    queue->add(report(2));
    http.last().fail(HttpError::Unreachable);
    CHECK(http.count() == 1);
    CHECK(queue->reports().size() == 2);

    queue->flush();
    CHECK(http.last().json() == report(1).body);
    http.last().answer(503);
    CHECK(http.count() == 2);

    // A refused report would be refused again.
    queue->flush();
    http.last().answer(422);
    CHECK(http.last().json() == report(2).body);
    CHECK(queue->reports().size() == 1);

    // The connection goes while a report is on its way.
    ready = false;
    queue->add(report(3));
    http.last().answer(200);
    CHECK(http.count() == 4);
    CHECK(queue->reports().size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "an answer may come when the queue has gone")
{
    ready = true;
    queue->add(report(1));
    queue->add(report(2));
    queue.reset();
    http.last().answer(200);
    CHECK(http.count() == 1);
}
