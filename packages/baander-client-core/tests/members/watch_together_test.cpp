#include "baander/client/members/watch_together.h"
#include "baander/client/members/watch_together_reporter.h"

#include "support/fake_storage.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <string>
#include <tuple>
#include <vector>

using namespace baander::client;

namespace {

using Names = std::vector<std::string>;

struct Fixture
{
    test::FakeStorage storage;
    test::FakeLog log;
    MemberStore store{storage, log};
    WatchTogether group{store};
    std::vector<WatchTogetherChange> changes;
    std::vector<std::tuple<std::string, std::string, Json>> sent;
    WatchTogetherReporter reporter{group, [this](const std::string &member, const std::string &path, const Json &body) {
        sent.emplace_back(member, path, body);
    }};
    Scope scope;

    Fixture()
    {
        for (const char *id : {"alice", "ben", "cara"}) {
            REQUIRE(store.add({.id = id, .subject = std::string("subject-") + id, .displayName = id, .avatar = {}, .key = {}}));
        }
        scope.connect(group.changed, [this](const WatchTogetherChange &change) { changes.push_back(change); });
    }

    /** What changed since the last call. */
    std::vector<WatchTogetherChange> takeChanges() { return std::exchange(changes, {}); }
};

const WatchTogetherChange kAll{.members = true, .starter = true, .playing = true};

} // namespace

TEST_CASE("a group has at least two present members, and the first one starts it")
{
    Fixture f;
    CHECK(f.group.start({"alice"}).error() == "Select at least two members to watch together.");
    CHECK_FALSE(f.group.start({"alice", "alice", "nobody"}));
    REQUIRE(f.store.setNeedsApproval("cara", true));
    CHECK_FALSE(f.group.start({"alice", "cara"}));
    CHECK_FALSE(f.group.isActive());
    CHECK(f.takeChanges().empty());

    REQUIRE(f.group.start({"ben", "alice", "cara", "ben"}));
    CHECK(f.group.members() == Names{"ben", "alice"});
    CHECK(f.group.starter() == "ben");
    CHECK(f.takeChanges() == std::vector{WatchTogetherChange{.members = true, .starter = true}});

    REQUIRE(f.group.start({"ben", "alice"}, "alice"));
    CHECK(f.group.starter() == "alice");
    CHECK(f.takeChanges() == std::vector{WatchTogetherChange{.starter = true}});
    REQUIRE(f.group.start({"ben", "alice"}, "cara"));
    CHECK(f.group.starter() == "ben");
    f.takeChanges();
    REQUIRE(f.group.start({"ben", "alice"}));
    CHECK(f.takeChanges().empty());
}

TEST_CASE("films and episodes count for all, music for the starter")
{
    Fixture f;
    CHECK(f.group.credited("movie").empty());
    CHECK(f.group.credited("song").empty());
    REQUIRE(f.group.start({"ben", "alice", "cara"}));
    for (const char *kind : {"movie", "episode", "video"}) CHECK(f.group.credited(kind) == Names{"ben", "alice", "cara"});
    CHECK(f.group.credited("song") == Names{"ben"});

    f.takeChanges();
    f.group.setStarter("cara");
    f.group.setStarter("cara");
    f.group.setStarter("nobody");
    CHECK(f.group.credited("song") == Names{"cara"});
    CHECK(f.takeChanges() == std::vector{WatchTogetherChange{.starter = true}});
}

TEST_CASE("the starter stays while something plays, and two are needed to go on")
{
    Fixture f;
    REQUIRE(f.group.start({"alice", "ben", "cara"}));
    f.group.setPlaying(true);
    f.takeChanges();
    CHECK_FALSE(f.group.canLeave("alice"));
    CHECK(f.group.leave("alice").error() == "The starter cannot leave while something is playing.");
    CHECK_FALSE(f.group.canLeave("nobody"));
    CHECK(f.group.leave("nobody"));
    CHECK(f.takeChanges().empty());
    CHECK(f.group.canLeave("ben"));
    REQUIRE(f.group.leave("ben"));
    CHECK(f.group.members() == Names{"alice", "cara"});
    CHECK(f.takeChanges() == std::vector{WatchTogetherChange{.members = true}});

    f.group.setPlaying(false);
    REQUIRE(f.group.start({"alice", "ben", "cara"}));
    f.takeChanges();
    f.group.setPlaying(true);
    REQUIRE(f.group.leave("ben"));
    f.takeChanges();
    REQUIRE(f.group.leave("cara"));
    CHECK_FALSE(f.group.isActive());
    CHECK(f.group.starter().empty());
    CHECK_FALSE(f.group.isPlaying());
    CHECK(f.takeChanges() == std::vector{kAll});

    REQUIRE(f.group.start({"alice", "ben", "cara"}));
    f.takeChanges();
    REQUIRE(f.group.leave("alice"));
    CHECK_FALSE(f.group.isActive());
    CHECK(f.takeChanges() == std::vector{WatchTogetherChange{.members = true, .starter = true}});
    f.group.end();
    CHECK(f.takeChanges().empty());
}

TEST_CASE("a member who is removed or has to approve the device again leaves the group")
{
    Fixture f;
    REQUIRE(f.group.start({"alice", "ben", "cara"}));
    f.group.setPlaying(true);
    f.takeChanges();
    REQUIRE(f.store.setNeedsApproval("ben", true));
    CHECK(f.group.members() == Names{"alice", "cara"});
    CHECK(f.group.starter() == "alice");
    CHECK(f.group.isPlaying());
    CHECK(f.takeChanges() == std::vector{WatchTogetherChange{.members = true}});
    REQUIRE(f.store.setNeedsApproval("ben", false));
    CHECK(f.takeChanges().empty());
    SUBCASE("which ends when one is left")
    {
        REQUIRE(f.store.remove("cara"));
        CHECK_FALSE(f.group.isActive());
        CHECK(f.takeChanges() == std::vector{kAll});
    }
    SUBCASE("which ends without its starter")
    {
        REQUIRE(f.group.start({"alice", "ben", "cara"}));
        f.group.setPlaying(true);
        f.takeChanges();
        REQUIRE(f.store.setNeedsApproval("alice", true));
        CHECK_FALSE(f.group.isActive());
        CHECK(f.takeChanges() == std::vector{kAll});
    }
}

TEST_CASE("the starter's reports go out for the others who can open the title")
{
    Fixture f;
    const WatchedTitle episode{.videoId = "video/1", .titleKind = "episode", .titleId = "ep-1", .sourceGeneration = "gen-1"};
    const WallTime at{milliseconds(1'000'000)};
    const ProgressReport report = progressReport(episode, "progress", 30, at);
    f.reporter.watch(episode);
    f.reporter.mirror(report);
    CHECK(f.sent.empty());

    REQUIRE(f.group.start({"alice", "ben", "cara"}));
    f.reporter.setExcluded({"cara"});
    CHECK(f.reporter.recipients() == Names{"ben"});
    f.reporter.mirror(report);
    REQUIRE(f.sent.size() == 1);
    const auto &[member, path, body] = f.sent[0];
    CHECK(member == "ben");
    CHECK(path == "/api/activity/videos/video%2F1/progress");
    CHECK(body["positionSeconds"].number() == 30);
    CHECK_FALSE(body.contains("sourceGeneration"));

    f.reporter.watch({.videoId = "video-2", .titleKind = "song", .titleId = "song-1", .sourceGeneration = {}});
    f.reporter.mirror(report);
    CHECK(f.sent.size() == 1);
}

TEST_CASE("the credits of an episode are reported once each time it is watched")
{
    Fixture f;
    const WatchedTitle episode{.videoId = "video-1", .titleKind = "episode", .titleId = "ep-1", .sourceGeneration = {}};
    const WallTime at{milliseconds(1'000'000)};
    f.reporter.watch(episode);
    f.reporter.reportCredits(110, at);
    REQUIRE(f.group.start({"alice", "ben"}));
    f.reporter.reportCredits(-1, at);
    f.reporter.reportCredits(110, at);
    f.reporter.reportCredits(111, at);
    REQUIRE(f.sent.size() == 1);
    CHECK(f.sent[0] == std::tuple(std::string("ben"), std::string("/api/activity/videos/video-1/credits"),
                                  Json::object({{"episodeId", "ep-1"}, {"positionSeconds", 110.0}, {"reportedAt", "1970-01-01T00:16:40.000Z"}})));
    f.reporter.watch(episode);
    f.reporter.reportCredits(110, at);
    CHECK(f.sent.size() == 2);
    f.reporter.watch({.videoId = "video-2", .titleKind = "movie", .titleId = "movie-1", .sourceGeneration = {}});
    f.reporter.reportCredits(110, at);
    CHECK(f.sent.size() == 2);
}
