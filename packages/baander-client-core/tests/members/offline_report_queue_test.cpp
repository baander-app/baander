#include "baander/client/members/offline_report_queue.h"

#include "support/fake_http.h"
#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <deque>
#include <optional>
#include <vector>

using namespace baander::client;

namespace {

const Json kTaken = Json::object({{"data", Json::object()}});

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

    http.last().answer(200, kTaken);
    REQUIRE(http.count() == 2);
    CHECK(http.last().json() == report(2).body);
    http.last().answer(200, kTaken);
    CHECK(queue->reports().empty());
    CHECK(http.count() == 2);

    queue->add(report(3));
    CHECK(http.count() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a queue says when the server has all reports")
{
    int settled = 0;
    const Connection connection = queue->settled.connect([&settled] { ++settled; });
    ready = true;
    queue->add(report(1));
    queue->add(report(2));
    http.last().answer(200, kTaken);
    CHECK(settled == 0);
    http.last().answer(503, Json::object());
    CHECK(settled == 0);
    queue->flush();
    http.last().answer(200, kTaken);
    CHECK(settled == 1);
}

TEST_CASE_FIXTURE(Fixture, "what states how things are takes the place of an earlier report that waits")
{
    const auto place = [](int book, int second) {
        return QueuedReport{.path = "/api/audiobooks/book-" + std::to_string(book) + "/position", .body = Json::object({{"offsetMs", second}}), .method = "PUT"};
    };
    Json kept;
    queue->keep({}, [&](const Json &waiting) { kept = waiting; });
    queue->add(place(1, 10));
    queue->add(report(1));
    queue->add(place(2, 5));
    queue->add(place(1, 40));
    CHECK(std::vector(queue->reports().begin(), queue->reports().end()) == std::vector{report(1), place(2, 5), place(1, 40)});

    // The one that is on its way stays, because the server may already have it.
    ready = true;
    queue->flush();
    http.last().answer(200, kTaken);
    CHECK(http.last().request.method == "PUT");
    CHECK(http.last().json() == place(2, 5).body);
    queue->add(place(2, 6));
    CHECK(queue->reports().size() == 3);

    // The next run of the app sends them as they are.
    queue.emplace(api, [this] { return ready; });
    ready = false;
    queue->keep(kept, [](const Json &) {});
    CHECK(std::vector(queue->reports().begin(), queue->reports().end()) == std::vector{place(2, 5), place(1, 40), place(2, 6)});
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
    http.last().answer(422, Json::object({{"error", Json::object({{"message", "Invalid."}})}}));
    CHECK(http.last().json() == report(2).body);
    CHECK(queue->reports().size() == 1);

    // The connection goes while a report is on its way.
    ready = false;
    queue->add(report(3));
    http.last().answer(200, kTaken);
    CHECK(http.count() == 4);
    CHECK(queue->reports().size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a report that the account, the clock or a busy server holds up is sent again")
{
    ready = true;
    queue->add(report(1));
    SUBCASE("a sign-in that is over") { http.last().answer(401); }
    SUBCASE("a wrong clock")
    {
        http.last().answer(403, Json::object({{"error", Json::object({{"details", Json::object({{"reason", "dpop_wrong_time"}})}})}}));
    }
    SUBCASE("too many requests") { http.last().answer(429); }
    SUBCASE("another place that the network leads to") { http.last().answer(302); }
    SUBCASE("something else at the server's address") { http.last().answer(404); }
    CHECK(queue->reports().size() == 1);
    const std::size_t before = http.count();
    queue->flush();
    CHECK(http.count() > before);
}

TEST_CASE_FIXTURE(Fixture, "a queue that is kept saves each change before it sends, and the next one begins with it")
{
    std::vector<Json> saves;
    const auto save = [&](const Json &reports) { saves.push_back(reports); };
    queue->keep({}, save);
    ready = true;
    queue->add(report(1));
    CHECK(saves.size() == 1);
    queue->add(report(2));
    REQUIRE(saves.size() == 2);

    queue.emplace(api, [this] { return ready; });
    queue->keep(saves.back(), save);
    CHECK(queue->reports() == std::deque{report(1), report(2)});
    queue->flush();
    http.last().answer(200, kTaken);
    CHECK(saves.back().items().size() == 1);
    http.last().answer(200, kTaken);
    CHECK(saves.back() == Json::array());
}

TEST_CASE_FIXTURE(Fixture, "another connection sends the report again whose answer does not come")
{
    ready = true;
    queue->add(report(1));
    auto &first = http.last();
    queue->networkChanged();
    REQUIRE(http.count() == 2);
    first.answer(200, kTaken);
    CHECK(queue->reports().size() == 1);
    http.last().answer(200, kTaken);
    CHECK(queue->reports().empty());
}

TEST_CASE_FIXTURE(Fixture, "an account that leaves the device leaves no report behind")
{
    int saves = 0;
    queue->keep(Json::array({Json::object({{"path", report(1).path}, {"body", report(1).body}})}), [&](const Json &) { ++saves; });
    ready = true;
    queue->flush();
    queue->discard();
    http.last().answer(200, kTaken);
    queue->add(report(2));
    queue->flush();
    CHECK(queue->reports().empty());
    CHECK(http.count() == 1);
    CHECK(saves == 0);
}

TEST_CASE_FIXTURE(Fixture, "the last reports go out when the account leaves, whatever the server does with the one before")
{
    ready = true;
    queue->add(report(1));
    queue->add(report(2));
    queue->add(report(3));
    REQUIRE(http.count() == 1);
    queue->discard();
    CHECK(http.count() == 3);
    CHECK(http.last().json() == report(3).body);

    // Nobody is signed in any more.
    queue.emplace(api, [this] { return ready; });
    ready = false;
    queue->add(report(4));
    queue->discard();
    CHECK(http.count() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a report that the server never takes gives way at last")
{
    ready = true;
    for (std::size_t i = 0; i < OfflineReportQueue::kMost; ++i) {
        queue->add(report(1));
        http.last().answer(500);
    }
    CHECK(queue->reports().size() == OfflineReportQueue::kMost);
    queue->add(report(2));
    CHECK(queue->reports().size() == OfflineReportQueue::kMost);
    CHECK(queue->reports().back() == report(2));
}

TEST_CASE_FIXTURE(Fixture, "an answer may come when the queue has gone")
{
    ready = true;
    queue->add(report(1));
    queue->add(report(2));
    queue.reset();
    http.last().answer(200, kTaken);
    CHECK(http.count() == 1);
}
