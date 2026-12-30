#include "baander/client/downloads/offline_progress.h"

#include "downloads/transfer_fixture.h"

#include <doctest/doctest.h>

#include <cmath>

using namespace baander::client;

namespace {

ProgressReport reportFor(const char *video, const char *time, double position)
{
    const WatchedTitle title{.videoId = video, .titleKind = "movie", .titleId = "movie_1", .sourceGeneration = {}};
    return title.report("pause", position, *parseIsoTime(time));
}

std::vector<double> positions(const std::vector<ProgressReport> &reports)
{
    std::vector<double> found;
    for (const ProgressReport &report : reports) found.push_back(report.body["positionSeconds"].number());
    return found;
}

using Positions = std::vector<double>;

} // namespace

TEST_CASE("a newer observation replaces an older one, and the oldest is sent first")
{
    test::TransferFixture f;
    {
        OfflineProgress progress(*f.manifest);
        CHECK(progress.add(f.anna, reportFor("first", "2026-12-22T11:00:00Z", 20)));
        CHECK(progress.add(f.anna, reportFor("second", "2026-12-22T10:30:00Z", 30)));
        CHECK(progress.add(f.anna, reportFor("first", "2026-12-22T10:00:00Z", 10)));
        CHECK(positions(progress.pending(f.anna)) == Positions{30, 20});
        CHECK(progress.add(f.anna, reportFor("first", "2026-12-22T12:00:00Z", 25)));
        CHECK(positions(progress.pending(f.anna)) == Positions{30, 25});
    }
    f.restart();
    CHECK(positions(OfflineProgress(*f.manifest).pending(f.anna)) == Positions{30, 25});
}

TEST_CASE("an answer settles only the report it was for")
{
    test::TransferFixture f;
    OfflineProgress progress(*f.manifest);
    const ProgressReport sent = reportFor("video", "2026-12-22T10:00:00Z", 10);
    const ProgressReport later = reportFor("video", "2026-12-22T10:05:00Z", 300);
    CHECK(progress.add(f.anna, sent));
    CHECK(progress.add(f.anna, later));
    progress.settle(f.anna, sent);
    CHECK(progress.pending(f.anna) == std::vector{later});
    progress.settle(f.anna, later);
    CHECK(progress.pending(f.anna).empty());
}

TEST_CASE("a report the server would not take is refused")
{
    test::TransferFixture f;
    OfflineProgress progress(*f.manifest);
    const auto refuses = [&](const char *video, const char *name, Json value) {
        ProgressReport report = reportFor(video, "2026-12-22T10:00:00Z", 10);
        report.body.set(name, std::move(value));
        return !progress.add(f.anna, report);
    };
    CHECK(refuses("../video", "action", "pause"));
    CHECK(refuses("video", "titleKind", "season"));
    CHECK(refuses("video", "titleId", ""));
    CHECK(refuses("video", "positionSeconds", -1));
    CHECK(refuses("video", "positionSeconds", std::nan("")));
    CHECK(refuses("video", "action", "seek"));
    CHECK(refuses("video", "reportedAt", Json()));
    CHECK(progress.pending(f.anna).empty());
    CHECK_FALSE(refuses("video", "action", "end"));
}

TEST_CASE("the progress of one account is not another's")
{
    test::TransferFixture f;
    OfflineProgress progress(*f.manifest);
    const DownloadAccount elsewhere = test::memberOf(f.anna.userId, "https://other.baander.app");
    CHECK(progress.add(elsewhere, reportFor("video", "2026-12-22T10:00:00Z", 3)));
    CHECK(progress.pending(f.anna).empty());
    CHECK(progress.pending(elsewhere).size() == 1);
    CHECK(f.manifest->accounts() == std::vector{elsewhere});
}
