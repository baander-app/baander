#include "baander/client/members/active_member.h"

#include "support/fake_playback_adapter.h"
#include "support/household.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>

using namespace baander::client;

namespace {

struct Fixture : test::Household
{
    Fixture()
    {
        add("a");
        add("b");
        sessions.setServer(address);
        sessions.start();
        for (const auto &session : sessions.all()) session->setPlayer(&player);
        clock.settle();
    }

    void switchTo(const std::string &id)
    {
        active->switchTo(id, [this, id](const std::optional<Failure> &failure) { answers.push_back(id + (failure ? ": " + failure->code : "")); });
    }

    test::FakeHouseholdServer servers{clock.loop};
    test::FakePlaybackAdapter player;
    MemberLiveSessions sessions{access(servers), servers, PlaybackDevice{.id = "device", .name = "Hall", .capabilities = {"song"}, .pageId = "page"}};
    std::optional<ActiveMember> active{std::in_place, clock.loop, members, &sessions};
    std::vector<std::string> answers;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "the next member takes over when the one before is released")
{
    switchTo("a");
    CHECK(active->id() == "a");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"a"});

    auto &server = servers.of("a");
    server.log.clear();
    const Connection connection = active->changed.connect([&] { server.log.push_back("active:" + active->id()); });
    player.listenerPlays({"song-1"}, 0, 20);
    switchTo("b");
    CHECK(active->isSwitching());
    CHECK(active->id() == "a");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"a", "b"});
    CHECK(active->id() == "b");
    CHECK_FALSE(active->isSwitching());
    CHECK(player.state.state == "stopped");
    CHECK(server.log == std::vector<std::string>{"register", "active:b"});
}

TEST_CASE_FIXTURE(Fixture, "only one switch runs at a time")
{
    switchTo("a");
    clock.settle();
    switchTo("b");
    // Staying is a switch too: otherwise the one that runs would still put the other member in.
    switchTo("a");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"a", "a: member_leaving", "b"});
    CHECK(active->id() == "b");
}

TEST_CASE_FIXTURE(Fixture, "nobody takes over who is unknown, has to approve the device or went meanwhile")
{
    switchTo("a");
    switchTo("c");
    REQUIRE(members.setNeedsApproval("b", true));
    switchTo("b");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"a", "c: member_not_found", "b: approval_needed"});

    REQUIRE(members.setNeedsApproval("b", false));
    switchTo("b");
    REQUIRE(members.remove("b"));
    clock.settle();
    CHECK(answers.back() == "b: member_not_found");
    CHECK(active->id() == "a");
}

TEST_CASE_FIXTURE(Fixture, "a member who goes is no longer active, and the one who was to follow still does")
{
    switchTo("a");
    clock.settle();
    REQUIRE(members.remove("a"));
    CHECK(active->id().empty());
    CHECK_FALSE(active->member());

    add("a");
    for (const auto &session : sessions.all()) session->setPlayer(&player);
    switchTo("a");
    clock.settle();
    switchTo("b");
    REQUIRE(members.remove("a"));
    CHECK(active->id().empty());
    clock.settle();
    CHECK(answers.back() == "b");
    CHECK(active->id() == "b");
}

TEST_CASE_FIXTURE(Fixture, "the member may leave the device to nobody")
{
    const auto leave = [this] { active->leave([this](const std::optional<Failure> &failure) { answers.push_back(failure ? failure->code : "left"); }); };
    leave();
    clock.settle();
    switchTo("a");
    clock.settle();
    player.listenerPlays({"song-1"}, 0, 20);
    leave();
    CHECK(active->isSwitching());
    CHECK(active->id() == "a");
    leave();
    clock.settle();
    CHECK(answers == std::vector<std::string>{"left", "a", "member_leaving", "left"});
    CHECK(active->id().empty());
    CHECK(player.state.state == "stopped");
}

TEST_CASE_FIXTURE(Fixture, "a device that is given up during a switch belongs to nobody afterwards")
{
    switchTo("a");
    clock.settle();
    switchTo("b");
    active->vacate();
    CHECK(active->id().empty());
    clock.settle();
    CHECK(active->id().empty());
    CHECK(answers == std::vector<std::string>{"a", "b: member_leaving"});

    switchTo("b");
    clock.settle();
    CHECK(active->id() == "b");
}

TEST_CASE_FIXTURE(Fixture, "a release that ends late reaches nobody who is gone")
{
    switchTo("a");
    clock.settle();
    switchTo("b");
    active.reset();
    clock.settle();
    CHECK(answers == std::vector<std::string>{"a"});
}

TEST_CASE_FIXTURE(Fixture, "without live sessions the next member takes over at once")
{
    active.emplace(clock.loop, members, nullptr);
    switchTo("a");
    switchTo("b");
    CHECK(active->id() == "b");
    CHECK(answers.empty());
    clock.settle();
    CHECK(answers == std::vector<std::string>{"a", "b"});
}
