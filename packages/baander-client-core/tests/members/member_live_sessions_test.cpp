#include "baander/client/members/member_live_sessions.h"

#include "support/fake_playback_adapter.h"
#include "support/household.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <optional>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::Household
{
    Fixture()
    {
        add("a");
        add("b");
        sessions->setServer(address);
    }

    void start()
    {
        sessions->start();
        clock.settle();
    }

    bool isLive(const std::string &id)
    {
        const auto session = sessions->find(id);
        return session && session->endpoint().isRegistered();
    }

    test::FakeHouseholdServer servers{clock.loop};
    std::optional<MemberLiveSessions> sessions{std::in_place, access(servers), servers,
                                               PlaybackDevice{.id = "device", .name = "Hall", .capabilities = {"song"}, .pageId = "page"}};
    std::vector<std::string> started;
    std::vector<std::string> ended;
    std::vector<std::string> failed;
    Connection startedConnection = sessions->started.connect([this](const std::string &id) { started.push_back(id); });
    Connection endedConnection = sessions->ended.connect([this](const std::string &id) { ended.push_back(id); });
    Connection failedConnection = sessions->failed.connect([this](const std::string &id, const std::string &message) {
        failed.push_back(id + ": " + message);
    });
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "every signed-in member has a session on the one device")
{
    CHECK(sessions->all().empty());
    start();
    CHECK(started == std::vector<std::string>{"a", "b"});
    CHECK(isLive("a"));
    CHECK(isLive("b"));
    CHECK(servers.of("a").client()->pageId == servers.of("b").client()->pageId);
    CHECK(servers.of("a").client()->endpointId != servers.of("b").client()->endpointId);
    CHECK(failed.empty());
}

TEST_CASE_FIXTURE(Fixture, "sessions follow the members")
{
    start();
    const auto kept = sessions->find("a");
    add("c");
    clock.settle();
    CHECK(isLive("c"));
    REQUIRE(members.setNeedsApproval("b", true));
    CHECK(sessions->find("b") == nullptr);
    REQUIRE(members.setNeedsApproval("b", false));
    clock.settle();
    CHECK(isLive("b"));

    REQUIRE(members.remove("a"));
    CHECK(sessions->find("a") == nullptr);
    CHECK_FALSE(kept->socket().isConnected());
    clock.advance(1h);
    CHECK_FALSE(kept->endpoint().isRegistered());
    CHECK(started == std::vector<std::string>{"a", "b", "c", "b"});
    CHECK(ended == std::vector<std::string>{"b", "a"});
    CHECK(failed.empty());
}

TEST_CASE_FIXTURE(Fixture, "the answer to a report of a member who was removed meanwhile changes nothing")
{
    start();
    auto &server = servers.of("a");
    server.intercept = [](const auto &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (!request.path.starts_with("/api/activity")) return std::nullopt;
        return test::FakePlaybackServer::Reply{.body = Json::object({{"data", Json::object()}})};
    };
    const QueuedReport report{.path = "/api/activity/videos/video-1/progress", .body = Json::object({{"positionSeconds", 12}})};
    // Somebody still holds the session, so nothing cancels the request.
    const auto kept = sessions->find("a");
    kept->reports().add(report);
    kept->reports().add(report);
    REQUIRE(members.remove("a"));
    add("a");
    sessions->find("a")->reports().add(report);
    clock.settle();
    // One from each of the two sessions: the second report of the first one stays where it is.
    CHECK(server.bodies(report.path).size() == 2);
    CHECK(sessions->find("a")->reports().reports().empty());
    CHECK(isLive("a"));
}

TEST_CASE_FIXTURE(Fixture, "a member who signed in anew gets a session with their new key")
{
    start();
    const auto before = sessions->find("a");
    REQUIRE(files.create("new"));
    Member member = *members.find("a");
    member.key = {"new", "file"};
    REQUIRE(members.update(member));
    CHECK(sessions->find("a") != before);
    CHECK_FALSE(before->socket().isConnected());
    clock.settle();
    CHECK(isLive("a"));
}

TEST_CASE_FIXTURE(Fixture, "no member's token goes to another server")
{
    start();
    servers.origins.clear();
    const Url other = *Url::parse("https://other.baander.app");
    sessions->setServer(other);
    CHECK(sessions->all().empty());
    members.setServer(other);
    clock.advance(1h);
    CHECK(servers.origins.empty());

    // The members are still there when the device returns to their server.
    members.setServer(address);
    CHECK(sessions->all().empty());
    sessions->setServer(address);
    clock.settle();
    CHECK(isLive("a"));
    CHECK(isLive("b"));
}

TEST_CASE_FIXTURE(Fixture, "there is no session before the server is known")
{
    sessions->setServer(Url());
    members.setServer(Url());
    start();
    CHECK(members.members().size() == 2);
    CHECK(sessions->all().empty());
    sessions->setServer(address);
    CHECK(sessions->find("a")->api().server() == address);
}

TEST_CASE_FIXTURE(Fixture, "a device that plays nothing is no destination, and its members leave at once")
{
    sessions.emplace(access(servers), servers, PlaybackDevice{});
    sessions->setServer(address);
    start();
    REQUIRE(sessions->find("a") != nullptr);
    CHECK(servers.origins.empty());
    std::vector<std::string> left;
    const auto leave = [&] { sessions->leave("a", [&](const std::optional<Failure> &failure) { left.push_back(failure ? failure->code : "left"); }); };
    leave();
    leave();
    CHECK(left.empty());
    clock.settle();
    CHECK(left == std::vector<std::string>{"left", "member_leaving"});
    // Nobody waits for ever for one who goes meanwhile.
    leave();
    REQUIRE(members.remove("a"));
    clock.settle();
    CHECK(left.size() == 3);
    CHECK(servers.origins.empty());
}

TEST_CASE_FIXTURE(Fixture, "a member whose key is gone is named, and the others play on")
{
    files.keys.erase("key-a");
    start();
    CHECK(failed == std::vector<std::string>{"a: There is no key key-a."});
    CHECK(sessions->find("a") == nullptr);
    CHECK(isLive("b"));
}

TEST_CASE_FIXTURE(Fixture, "a listener may drop the sessions while they start")
{
    const Connection connection = sessions->started.connect([this](const std::string &) { sessions.reset(); });
    sessions->start();
    clock.settle();
    CHECK(started == std::vector<std::string>{"a"});
    CHECK(servers.of("a").client() == nullptr);
}

TEST_CASE_FIXTURE(Fixture, "releasing one member leaves the others connected")
{
    start();
    std::vector<std::string> answers;
    const auto leave = [&](const std::string &id) {
        sessions->leave(id, [&answers](const std::optional<Failure> &failure) { answers.push_back(failure ? failure->code : "released"); });
    };
    leave("a");
    leave("c");
    CHECK(answers.empty());
    clock.settle();
    std::ranges::sort(answers);
    CHECK(answers == std::vector<std::string>{"no_live_session", "released"});
    CHECK(std::ranges::count(servers.of("a").log, std::string("register")) == 2);
    CHECK(std::ranges::count(servers.of("b").log, std::string("register")) == 1);
}

TEST_CASE_FIXTURE(Fixture, "the end of the app is reported for every member, and nothing starts afterwards")
{
    start();
    int ended = 0;
    sessions->shutDown([&] { ++ended; });
    CHECK(ended == 0);
    clock.settle();
    CHECK(ended == 1);
    for (const char *id : {"a", "b"}) {
        CHECK(servers.of(id).bodies("/api/session/close").size() == 1);
        CHECK_FALSE(sessions->find(id)->socket().isConnected());
    }
    add("c");
    REQUIRE(members.remove("a"));
    clock.advance(1h);
    CHECK(sessions->find("c") == nullptr);
    CHECK(started == std::vector<std::string>{"a", "b"});
}

TEST_CASE_FIXTURE(Fixture, "a device that wakes has the sessions of those who are still members")
{
    start();
    const auto earlier = sessions->find("a");
    sessions->shutDown({});
    clock.settle();
    add("c");
    REQUIRE(members.remove("b"));
    start();
    CHECK(sessions->find("a") == earlier);
    CHECK(isLive("a"));
    CHECK(isLive("c"));
    CHECK(sessions->find("b") == nullptr);
    CHECK(started == std::vector<std::string>{"a", "b", "c"});
    CHECK(ended == std::vector<std::string>{"b"});
    start();
    CHECK(std::ranges::count(servers.of("a").log, std::string("register")) == 2);
}

TEST_CASE_FIXTURE(Fixture, "the end of the app leaves the title of the member who plays where the player is")
{
    test::FakePlaybackAdapter player;
    start();
    for (const auto &session : sessions->all()) session->setPlayer(&player);
    // The next stop finds nothing any more.
    player.changed = [&player] {
        if (player.state.state == "stopped") player.state.position = 0;
    };
    player.listenerPlays({"song-1"}, 0, 42.5);
    auto &server = servers.of("b");
    server.media = test::FakePlaybackServer::song("song-1");
    server.desired = server.observed = "playing";
    server.active = server.client()->incarnationId;
    ++server.revision;
    server.push();
    clock.settle();
    REQUIRE(sessions->find("b")->playsHere());

    sessions->shutDown({});
    clock.settle();
    REQUIRE(server.bodies("/api/session/close").size() == 1);
    CHECK(server.bodies("/api/session/close").front()["checkpoint"]["position"].number() == 42.5);
    CHECK_FALSE(servers.of("a").bodies("/api/session/close").front()["checkpoint"]["position"].number() == 42.5);
}

TEST_CASE_FIXTURE(Fixture, "a session that only listens keeps its connection while somebody does")
{
    sessions.emplace(access(servers), servers, PlaybackDevice{});
    sessions->setServer(address);
    start();
    const auto session = sessions->find("a");
    session->setListening(true);
    clock.settle();
    CHECK(servers.of("a").said("live.subscribe").size() == 1);
    CHECK(servers.of("a").client() == nullptr);
    session->setListening(false);
    CHECK_FALSE(session->socket().isConnected());
}

TEST_CASE_FIXTURE(Fixture, "a device without members ends at once")
{
    REQUIRE(members.remove("a"));
    REQUIRE(members.remove("b"));
    start();
    int ended = 0;
    sessions->shutDown([&] { ++ended; });
    CHECK(ended == 0);
    clock.settle();
    CHECK(ended == 1);
}
