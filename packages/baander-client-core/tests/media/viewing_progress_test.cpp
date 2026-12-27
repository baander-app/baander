#include "baander/client/media/viewing_progress.h"

#include "media/api_fixture.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <utility>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture
{
    /** Answers each report at once with what `takes` says, or keeps the answer when it says nothing. */
    ViewingProgress progress{clock.loop, [this](const ProgressReport &report, std::function<void(bool)> done) {
                                 sent.push_back(report);
                                 if (takes) done(*takes);
                                 else answers.push_back(std::move(done));
                             }};

    void after(milliseconds time) { clock.advance(time); }
    void tick(double position, bool playing) { progress.tick(position, playing, clock.loop.wallNow()); }
    void report(const char *action, double position) { progress.report(action, position, clock.loop.wallNow()); }
    std::vector<std::string> actions() const
    {
        std::vector<std::string> names;
        for (const ProgressReport &report : sent) names.push_back(report.body["action"].string());
        return names;
    }

    test::ManualLoop clock;
    std::optional<bool> takes = true;
    std::vector<ProgressReport> sent;
    std::vector<std::function<void(bool)>> answers;
};

const WatchedTitle kArrival{.videoId = "video-arrival", .titleKind = "movie", .titleId = "movie-arrival", .sourceGeneration = {}};

} // namespace

TEST_CASE("progress is reported after thirty seconds of played time")
{
    Fixture f;
    f.progress.watch(kArrival);
    f.tick(0, true);
    f.after(20s);
    f.tick(20, true);
    CHECK(f.sent.empty());
    f.after(10s);
    f.tick(30, true);
    REQUIRE(f.sent.size() == 1);
    CHECK(f.sent[0].videoId == "video-arrival");
    CHECK(f.sent[0].body == *Json::parse(R"({"titleKind": "movie", "titleId": "movie-arrival", "positionSeconds": 30, "action": "progress",
        "reportedAt": "2026-12-22T12:00:30.000Z"})"));

    f.after(29s);
    f.tick(59, false);
    f.after(2min);
    f.tick(59, true);
    f.after(29s);
    f.tick(88, true);
    CHECK(f.sent.size() == 1);
    f.after(1s);
    f.tick(89, true);
    CHECK(f.sent.size() == 2);
}

TEST_CASE("a pause, a seek and the end are reported at once and start the thirty seconds again")
{
    Fixture f;
    std::vector<std::string> reported;
    const Connection connection = f.progress.reported.connect([&](const ProgressReport &report) { reported.push_back(report.body["action"].string()); });
    f.progress.watch({.videoId = "video", .titleKind = "episode", .titleId = "episode", .sourceGeneration = "gen-1"});
    f.tick(0, true);
    f.after(29s);
    f.tick(29, true);
    f.report("seek", 60);
    f.after(1s);
    f.tick(61, true);
    f.report("pause", 61);
    f.report("end", 120);
    f.clock.settle();
    CHECK(f.actions() == std::vector<std::string>{"seek", "pause", "end"});
    CHECK(reported == f.actions());
    CHECK(f.sent[0].body["sourceGeneration"].string() == "gen-1");
    CHECK(f.progress.pending().empty());
}

TEST_CASE("two reports of one moment get different times")
{
    Fixture f;
    f.progress.watch(kArrival);
    f.report("pause", 10);
    f.report("seek", 20);
    f.progress.report("end", 30, f.clock.loop.wallNow() - 1h);
    f.clock.settle();
    REQUIRE(f.sent.size() == 3);
    CHECK(f.sent[0].body["reportedAt"].string() == "2026-12-22T12:00:00.000Z");
    CHECK(f.sent[1].body["reportedAt"].string() == "2026-12-22T12:00:00.001Z");
    CHECK(f.sent[2].body["reportedAt"].string() == "2026-12-22T12:00:00.002Z");
}

TEST_CASE("reports made offline are sent later in order, with the time they were made")
{
    Fixture f;
    f.progress.watch(kArrival);
    f.progress.setOnline(false);
    f.report("pause", 12);
    f.after(90s);
    f.report("seek", 60);
    f.after(10min);
    CHECK(f.sent.empty());
    CHECK(f.progress.pending().size() == 2);
    f.progress.setOnline(true);
    f.clock.settle();
    CHECK(f.actions() == std::vector<std::string>{"pause", "seek"});
    CHECK(f.sent[0].body["reportedAt"].string() == "2026-12-22T12:00:00.000Z");
    CHECK(f.sent[1].body["reportedAt"].string() == "2026-12-22T12:01:30.000Z");
}

TEST_CASE("a report that was not taken stays ahead of newer ones")
{
    Fixture f;
    f.takes = false;
    f.progress.watch(kArrival);
    f.report("pause", 5);
    f.report("seek", 10);
    f.clock.settle();
    CHECK(f.actions() == std::vector<std::string>{"pause", "pause"});
    CHECK(f.progress.pending().size() == 2);
    f.takes = true;
    f.progress.flush();
    f.clock.settle();
    CHECK(f.actions() == std::vector<std::string>{"pause", "pause", "pause", "seek"});
    CHECK(f.progress.pending().empty());
}

TEST_CASE("one report is on its way at a time, and a second answer to it is ignored")
{
    Fixture f;
    f.takes.reset();
    f.progress.watch(kArrival);
    f.report("pause", 5);
    f.report("seek", 10);
    REQUIRE(f.sent.size() == 1);
    f.answers[0](true);
    f.answers[0](true);
    CHECK(f.progress.pending().size() == 1);
    f.clock.settle();
    CHECK(f.actions() == std::vector<std::string>{"pause", "seek"});
}

TEST_CASE("an answer to a discarded report does not count for a later one")
{
    Fixture f;
    f.takes.reset();
    f.progress.watch(kArrival);
    f.report("pause", 5);
    f.progress.discardPending();
    CHECK(f.progress.pending().empty());
    f.report("pause", 10);
    REQUIRE(f.answers.size() == 2);
    f.answers[0](true);
    CHECK(f.progress.pending().size() == 1);
    f.answers[1](true);
    CHECK(f.progress.pending().empty());
}

TEST_CASE("nothing is reported without a video or for a position that is none")
{
    Fixture f;
    f.report("pause", 5);
    f.progress.watch(kArrival);
    f.report("pause", -1);
    CHECK(f.progress.pending().empty());
    f.progress.watch({});
    f.tick(0, true);
    f.after(1min);
    f.tick(60, true);
    CHECK(f.sent.empty());
}

TEST_CASE("a report is posted to the video's activity")
{
    test::ApiFixture f;
    f.api.send(progressRequest({.videoId = "a/b", .body = Json::object({{"action", "pause"}})}), [](const ApiAnswer &) {});
    CHECK(f.target(0) == "/api/activity/videos/a%2Fb/progress");
    CHECK(f.http.last().request.method == "POST");
    CHECK(f.http.last().json() == Json::object({{"action", "pause"}}));
}

TEST_CASE("a report the server refuses is settled, and one it could not take is not")
{
    const ProgressReport report{.videoId = "arrival", .body = Json::object({{"action", "pause"}})};
    test::ApiFixture f;
    std::optional<bool> taken;
    sendProgress(nullptr, report, [&taken](bool answer) { taken = answer; });
    CHECK(taken == false);
    for (const auto &[status, settled] : {std::pair(200, true), {404, true}, {422, true}, {408, false}, {429, false}, {500, false}, {503, false}}) {
        CAPTURE(status);
        taken.reset();
        sendProgress(&f.api, report, [&taken](bool answer) { taken = answer; });
        f.http.last().answer(status, status == 200 ? Json::object({{"data", Json::object()}}) : test::refusal("No."));
        f.clock.settle();
        CHECK(taken == settled);
    }
    taken.reset();
    sendProgress(&f.api, report, [&taken](bool answer) { taken = answer; });
    f.http.last().fail(HttpError::Unreachable);
    f.clock.settle();
    CHECK(taken == false);
}

TEST_CASE("only an answer of a Bånder server settles a report")
{
    test::ApiFixture f;
    const auto settles = [&f](int status, std::string body) {
        std::optional<bool> taken;
        sendProgress(&f.api, {.videoId = "arrival", .body = Json::object({{"action", "pause"}})}, [&taken](bool answer) { taken = answer; });
        f.http.last().head(status);
        f.http.last().done({.error = HttpError::None, .detail = {}, .body = std::move(body)});
        f.clock.settle();
        REQUIRE(taken);
        return *taken;
    };
    CHECK(settles(200, R"({"data": {"accepted": true}})"));
    CHECK(settles(201, R"({"data": {"publicId": "play-1"}})"));
    // So the server answers to a play that belongs to the member's party.
    CHECK(settles(204, ""));
    CHECK(settles(404, R"({"error": {"message": "Not found.", "code": 404}})"));
    CHECK(settles(403, R"({"error": {"message": "This token may not.", "code": "insufficient_scope"}})"));

    // A router, a printer or the login page of a hotel at the same address in another network, or a proxy before the server.
    constexpr const char *kPage = "<!doctype html><title>Router</title>";
    CHECK_FALSE(settles(200, kPage));
    CHECK_FALSE(settles(200, R"({"status": "ok"})"));
    CHECK_FALSE(settles(403, kPage));
    CHECK_FALSE(settles(404, kPage));
    CHECK_FALSE(settles(404, R"({"error": "Not Found"})"));
    CHECK_FALSE(settles(405, ""));
}

TEST_CASE("a listener of a report may end the reporting")
{
    test::ManualLoop clock;
    int sent = 0;
    auto progress = std::make_unique<ViewingProgress>(clock.loop, [&sent](const ProgressReport &, const auto &) { ++sent; });
    progress->watch(kArrival);
    const Connection connection = progress->reported.connect([&progress](const ProgressReport &) { progress.reset(); });
    progress->report("pause", 10, clock.loop.wallNow());
    CHECK(progress == nullptr);
    CHECK(sent == 0);
}
