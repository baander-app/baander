#include "baander/client/members/watch_together_access.h"

#include "support/household.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Names = std::vector<std::string>;

struct Fixture : test::Household
{
    Fixture()
    {
        for (const char *id : {"a", "b", "c"}) {
            add(id);
            servers.of(id).other = [this, id = std::string(id)](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
                if (!request.path.starts_with("/api/movies/") && !request.path.starts_with("/api/tv/")) return std::nullopt;
                asked.push_back(id + ' ' + request.path);
                if (const auto refused = refusals.find(id); refused != refusals.end()) return refused->second;
                return test::FakePlaybackServer::Reply{.status = 200, .body = Json::object({{"data", Json::object({{"publicId", "x"}})}})};
            };
        }
        sessions.setServer(address);
        sessions.start();
        clock.settle();
        scope.connect(access->changed, [this] { warnings.push_back(access->warning()); });
    }

    void refuse(const std::string &id, int status) { refusals[id] = test::FakePlaybackServer::refusal(status, "No."); }

    std::function<void()> start(const std::string &name = "start")
    {
        return [this, name] { started.push_back(name); };
    }

    /** The members that the reports of a film go out for. */
    Names recipients()
    {
        reporter.watch({.videoId = "video", .titleKind = "movie", .titleId = "m"});
        return reporter.recipients();
    }

    test::FakeHouseholdServer servers{clock.loop};
    MemberLiveSessions sessions{Household::access(servers), servers, PlaybackDevice{}};
    WatchTogether group{members};
    WatchTogetherReporter reporter{group, [](const std::string &, const std::string &, const Json &) {}};
    std::optional<WatchTogetherAccess> access{std::in_place, clock.loop, members, sessions, group, reporter};
    std::map<std::string, test::FakePlaybackServer::Reply> refusals;
    Names asked;
    Names started;
    Names warnings;
    Scope scope;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a title plays at once where nobody watches together")
{
    access->beforeStart("movie", "m", start());
    CHECK(started == Names{"start"});
    clock.settle();
    CHECK(asked.empty());
    CHECK(warnings.empty());
}

TEST_CASE_FIXTURE(Fixture, "every member of the group is asked for before a title plays")
{
    REQUIRE(group.start({"a", "b"}));
    SUBCASE("a film")
    {
        access->beforeStart("movie", "arrival/1", start());
        clock.settle();
        CHECK(asked == Names{"a /api/movies/arrival%2F1", "b /api/movies/arrival%2F1"});
    }
    SUBCASE("a series")
    {
        access->beforeStart("series", "dark", start());
        clock.settle();
        CHECK(asked == Names{"a /api/tv/series/dark", "b /api/tv/series/dark"});
    }
    SUBCASE("an episode")
    {
        access->beforeStart("episode", "pilot", start());
        CHECK(started.empty());
        clock.settle();
        CHECK(asked == Names{"a /api/tv/episodes/pilot", "b /api/tv/episodes/pilot"});
    }
    CHECK(started == Names{"start"});
    CHECK(access->denied().empty());
    CHECK(warnings.empty());
    CHECK(recipients() == Names{"b"});
}

TEST_CASE_FIXTURE(Fixture, "an extra plays at once, because it counts for nobody else")
{
    REQUIRE(group.start({"a", "b"}));
    access->beforeStart("extra", "x", start());
    CHECK(started == Names{"start"});
    CHECK(access->warning().empty());
}

TEST_CASE_FIXTURE(Fixture, "members who cannot see the title are named and get no reports")
{
    REQUIRE(group.start({"a", "b", "c"}));
    Names missing{"b"};
    std::string warning = "b cannot see this title in their library and will get no credit.";
    SUBCASE("the server hides it") { refuse("b", 404); }
    SUBCASE("the server refuses it") { refuse("b", 403); }
    SUBCASE("two of them")
    {
        refuse("b", 404);
        refuse("c", 404);
        missing = {"b", "c"};
        warning = "b and c cannot see this title in their libraries and will get no credit.";
    }
    SUBCASE("all of them")
    {
        for (const char *id : {"a", "b", "c"}) refuse(id, 404);
        missing = {"a", "b", "c"};
        warning = "a, b and c cannot see this title in their libraries and will get no credit.";
    }
    access->look("movie", "m");
    clock.advanceUntil([&] { return !warnings.empty(); });
    CHECK(warnings == Names{warning});
    Names ids;
    for (const Member &member : access->denied()) ids.push_back(member.id);
    CHECK(ids == missing);
    CHECK(recipients().size() == (missing.size() == 1 ? 1 : 0));
}

TEST_CASE_FIXTURE(Fixture, "a member of whom the server says nothing is not named, keeps their reports and is asked for again")
{
    REQUIRE(group.start({"a", "b", "c"}));
    SUBCASE("because nobody answers") { refusals["b"] = {.status = 0, .body = {}, .error = HttpError::Unreachable}; }
    SUBCASE("because the server is in trouble") { refuse("b", 503); }
    refuse("c", 404);
    access->beforeStart("movie", "m", start());
    clock.advanceUntil([&] { return !started.empty(); });
    CHECK(started == Names{"start"});
    CHECK(access->warning() == "c cannot see this title in their library and will get no credit.");
    CHECK(recipients() == Names{"b"});

    refuse("b", 404);
    asked.clear();
    access->look("movie", "m");
    clock.settle();
    CHECK(asked == Names{"b /api/movies/m"});
    CHECK(access->warning() == "b and c cannot see this title in their libraries and will get no credit.");
    CHECK(recipients().empty());

    asked.clear();
    access->look("movie", "m");
    clock.settle();
    CHECK(asked.empty());
}

TEST_CASE_FIXTURE(Fixture, "a title that plays without this knowing first drops the earlier one's exclusions and a start that waits")
{
    REQUIRE(group.start({"a", "b"}));
    refuse("b", 404);
    access->look("movie", "m");
    clock.settle();
    REQUIRE(recipients().empty());

    refusals.clear();
    access->beforeStart("movie", "n", start());
    access->playing("episode", "e");
    CHECK(access->denied().empty());
    CHECK(recipients() == Names{"b"});
    clock.settle();
    CHECK(started.empty());
    CHECK(std::ranges::contains(asked, std::string("b /api/tv/episodes/e")));
}

TEST_CASE_FIXTURE(Fixture, "what the page of a title knows holds for its start, until it is forgotten")
{
    REQUIRE(group.start({"a", "b"}));
    refuse("b", 404);
    access->look("movie", "m");
    clock.settle();
    access->beforeStart("movie", "m", start());
    CHECK(started == Names{"start"});
    CHECK(asked.size() == 2);
    CHECK(recipients().empty());

    access->clear();
    CHECK(access->denied().empty());
    CHECK(warnings.back().empty());
    CHECK(recipients() == Names{"b"});
}

TEST_CASE_FIXTURE(Fixture, "another group is asked for again")
{
    REQUIRE(group.start({"a", "b"}));
    refuse("c", 404);
    access->look("movie", "m");
    clock.settle();
    CHECK(access->denied().empty());
    REQUIRE(group.start({"a", "c"}));
    access->look("movie", "m");
    clock.settle();
    CHECK(access->denied().size() == 1);
    group.end();
    access->look("movie", "m");
    CHECK(access->denied().empty());
}

TEST_CASE_FIXTURE(Fixture, "a title starts once, and the last one that was asked for")
{
    REQUIRE(group.start({"a", "b"}));
    access->beforeStart("movie", "m", start("first"));
    SUBCASE("the same title again")
    {
        access->beforeStart("movie", "m", start("second"));
        clock.settle();
        CHECK(asked.size() == 2);
    }
    SUBCASE("another title")
    {
        access->beforeStart("episode", "e", start("second"));
        clock.settle();
    }
    CHECK(started == Names{"second"});
}

TEST_CASE_FIXTURE(Fixture, "a page that is read again does not hold up the start")
{
    REQUIRE(group.start({"a", "b"}));
    access->look("series", "s");
    access->beforeStart("episode", "e", start());
    access->look("series", "s");
    clock.settle();
    CHECK(started == Names{"start"});
}

TEST_CASE_FIXTURE(Fixture, "nothing starts for a member who has left the title")
{
    REQUIRE(group.start({"a", "b"}));
    access->beforeStart("movie", "m", start());
    access->clear();
    clock.settle();
    CHECK(started.empty());
}

TEST_CASE_FIXTURE(Fixture, "a member who signs out does not hold up the start")
{
    REQUIRE(group.start({"a", "b", "c"}));
    refuse("c", 404);
    access->beforeStart("movie", "m", start());
    SUBCASE("one of three")
    {
        REQUIRE(members.setNeedsApproval("b", true));
        clock.settle();
        CHECK(access->warning() == "c cannot see this title in their library and will get no credit.");
    }
    SUBCASE("the group ends with them")
    {
        REQUIRE(members.setNeedsApproval("b", true));
        REQUIRE(members.setNeedsApproval("c", true));
        clock.settle();
        CHECK(access->denied().empty());
    }
    CHECK(started == Names{"start"});
}

TEST_CASE_FIXTURE(Fixture, "a listener may destroy it")
{
    REQUIRE(group.start({"a", "b"}));
    refuse("b", 404);
    scope.connect(access->changed, [this] { access.reset(); });
    access->beforeStart("movie", "m", start());
    clock.settle();
    CHECK_FALSE(access);
    CHECK(started.empty());
}
