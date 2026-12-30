#include "baander/client/members/member_live_session.h"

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
        session = std::make_unique<MemberLiveSession>(clock.loop, servers, std::move(*MemberApi::open(access(servers), "a", address)),
                                                      PlaybackDevice{.id = "device", .name = "Hall", .capabilities = {"song"}, .pageId = "page"});
        session->setPlayer(&player);
        session->start();
        clock.settle();
        REQUIRE(session->endpoint().isRegistered());
    }

    /** The member plays a song on this device. */
    void play(double position)
    {
        player.listenerPlays({"song-1"}, 0, position);
        server.media = test::FakePlaybackServer::song("song-1");
        server.desired = server.observed = "playing";
        server.position = position;
        server.active = server.client()->incarnationId;
        ++server.revision;
        server.push();
        clock.settle();
    }

    void leave()
    {
        session->leave([this](const std::optional<Failure> &failure) { answers.push_back(failure ? failure->code : "released"); });
    }
    void shutDown()
    {
        session->shutDown([this] { answers.emplace_back("over"); });
    }

    std::ptrdiff_t registrations() { return std::ranges::count(server.log, std::string("register")); }
    std::vector<Json> closed() { return server.bodies("/api/session/close"); }

    test::FakeHouseholdServer servers{clock.loop};
    test::FakePlaybackServer &server = servers.of("a");
    test::FakePlaybackAdapter player;
    std::unique_ptr<MemberLiveSession> session;
    std::vector<std::string> answers;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a member can play on the shared device while they are signed in")
{
    const auto *here = server.client();
    REQUIRE(here != nullptr);
    CHECK(here->name == "Hall");
    CHECK(here->kind == "tv");
    CHECK(here->pageId == "page");
    CHECK(session->endpoint().endpoint().incarnationId == here->incarnationId);
    CHECK(session->member().id == "a");
}

TEST_CASE_FIXTURE(Fixture, "a released member's playback has stopped and is closed before the device registers again")
{
    play(42.5);
    const std::string before = server.client()->incarnationId;
    const std::string capability = server.client()->capability;
    const std::string endpoint = server.client()->endpointId;
    server.log.clear();

    leave();
    CHECK(answers.empty());
    clock.settle();
    CHECK(answers == std::vector<std::string>{"released"});
    CHECK(player.state.state == "stopped");
    CHECK(server.log == std::vector<std::string>{"stop:Hall", "stopped:Hall", "register"});
    REQUIRE(closed().size() == 1);
    CHECK(closed().front()["incarnationId"].string() == before);
    CHECK(closed().front()["checkpoint"]["position"].number() == 42.5);
    CHECK(server.active.empty());

    REQUIRE(session->endpoint().isRegistered());
    CHECK(server.client()->incarnationId != before);
    CHECK(server.client()->capability != capability);
    CHECK(server.client()->endpointId == endpoint);
    CHECK(server.client()->epoch == 2);
    const auto closing = std::ranges::find(server.requests, std::string("/api/session/close"), &test::FakePlaybackServer::Request::path);
    CHECK(closing->capability == capability);
}

TEST_CASE_FIXTURE(Fixture, "a member who plays nothing here is released without a stop")
{
    leave();
    clock.settle();
    CHECK(answers == std::vector<std::string>{"released"});
    CHECK(server.said("session.control").size() == 1);
    CHECK(server.said("session.ack").empty());
    CHECK(closed().size() == 1);
    CHECK(registrations() == 2);
}

TEST_CASE_FIXTURE(Fixture, "a server that does not stop the session delays a release by five seconds")
{
    play(10);
    server.ignoresControls = true;
    leave();
    clock.advance(4999ms);
    CHECK(player.state.state == "playing");
    CHECK(closed().empty());
    clock.advance(1ms);
    CHECK(player.state.state == "stopped");
    CHECK(answers == std::vector<std::string>{"released"});
}

TEST_CASE_FIXTURE(Fixture, "a refused stop does not delay a release")
{
    std::vector<std::string> told;
    Scope scope;
    scope.connect(session->failed, [&told](const std::string &message) { told.push_back(message); });
    play(10);
    SUBCASE("as the session has moved on and its news is still on the way") { ++server.revision; }
    SUBCASE("as the session waits for a decision") { server.transfer = Json::object({{"state", "uncertain"}}); }
    leave();
    clock.settle();
    CHECK(player.state.state == "stopped");
    CHECK(answers == std::vector<std::string>{"released"});
    REQUIRE(closed().size() == 1);
    CHECK(closed().front()["checkpoint"]["position"].number() == 10);
    CHECK(told.empty());
}

TEST_CASE_FIXTURE(Fixture, "a player that does not stop leaves the session at its last position")
{
    play(42.5);
    player.refusal = "unknown";
    leave();
    clock.advance(MemberLiveSession::kStopAnswer);
    CHECK(answers == std::vector<std::string>{"released"});
    REQUIRE(closed().size() == 1);
    CHECK(closed().front()["checkpoint"]["position"].number() == 42.5);
}

TEST_CASE_FIXTURE(Fixture, "a session without a player is closed at its last position")
{
    play(42.5);
    session->setPlayer(nullptr);
    leave();
    clock.advance(MemberLiveSession::kStopAnswer);
    CHECK(answers == std::vector<std::string>{"released"});
    CHECK(closed().front()["checkpoint"]["position"].number() == 42.5);
}

TEST_CASE_FIXTURE(Fixture, "the device registers again too when nobody waits for the release")
{
    session->leave({});
    clock.settle();
    CHECK(registrations() == 2);
    CHECK(session->endpoint().isRegistered());
    leave();
    clock.settle();
    CHECK(answers == std::vector<std::string>{"released"});
}

TEST_CASE_FIXTURE(Fixture, "reports wait until the release is over")
{
    server.intercept = [](const auto &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (!request.path.starts_with("/api/activity")) return std::nullopt;
        return test::FakePlaybackServer::Reply{.body = Json::object({{"data", Json::object()}})};
    };
    const QueuedReport report{.path = "/api/activity/videos/video-1/progress", .body = Json::object({{"positionSeconds", 12}})};
    play(10);
    leave();
    session->reports().add(report);
    CHECK(session->reports().reports().size() == 1);
    clock.settle();
    CHECK(answers == std::vector<std::string>{"released"});
    CHECK(session->reports().reports().empty());
    CHECK(server.bodies(report.path) == std::vector{report.body});

    server.dropSockets();
    clock.settle();
    session->reports().add(report);
    CHECK(server.bodies(report.path).size() == 1);
    clock.advance(1s);
    CHECK(session->endpoint().isRegistered());
    CHECK(server.bodies(report.path).size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "a new registration that the server refuses or leaves unanswered is asked for again")
{
    std::vector<std::string> failures;
    const Connection connection = session->failed.connect([&](const std::string &message) { failures.push_back(message); });
    server.refusals = {"Register this device first."};
    leave();
    clock.advance(999ms);
    CHECK(answers.empty());
    CHECK_FALSE(session->endpoint().isRegistered());
    CHECK(failures == std::vector<std::string>{"Register this device first."});
    clock.advance(1ms);
    CHECK(answers == std::vector<std::string>{"released"});
    CHECK(session->endpoint().isRegistered());

    server.refusals = {""};
    leave();
    clock.advance(MemberLiveSession::kRegistrationAnswer - 1ms);
    CHECK(answers.size() == 1);
    clock.advance(1ms);
    CHECK(answers == std::vector<std::string>{"released", "released"});
}

TEST_CASE_FIXTURE(Fixture, "a release waits for a connection that was lost, but not for long")
{
    server.intercept = [](const auto &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (request.path != "/api/ws/tickets") return std::nullopt;
        return test::FakePlaybackServer::Reply{.status = 503};
    };
    play(10);
    server.dropSockets();
    clock.settle();
    REQUIRE_FALSE(session->socket().isConnected());
    leave();
    CHECK(player.state.state == "stopped");
    clock.advance(MemberLiveSession::kConnection - 1ms);
    CHECK(answers.empty());
    CHECK(closed().size() == 1);
    SUBCASE("which comes back")
    {
        server.intercept = nullptr;
        session->socket().networkChanged();
        clock.settle();
        CHECK(session->endpoint().isRegistered());
        CHECK(answers == std::vector<std::string>{"released"});
    }
    SUBCASE("which stays away")
    {
        clock.advance(1ms);
        CHECK(answers == std::vector<std::string>{"released"});
        leave();
        clock.advance(MemberLiveSession::kConnection);
        CHECK(answers == std::vector<std::string>{"released", "released"});
        server.intercept = nullptr;
        clock.advance(1min);
        CHECK(session->endpoint().isRegistered());
    }
    clock.advance(1min);
    CHECK(answers.back() == "released");
}

TEST_CASE_FIXTURE(Fixture, "a member is released once at a time")
{
    play(10);
    leave();
    leave();
    clock.settle();
    CHECK(answers == std::vector<std::string>{"member_leaving", "released"});
    CHECK(closed().size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "the end of the app is reported and registers nothing")
{
    play(42.5);
    shutDown();
    CHECK(answers.empty());
    CHECK(player.state.state == "stopped");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"over"});
    REQUIRE(closed().size() == 1);
    CHECK(closed().front()["checkpoint"]["position"].number() == 42.5);
    CHECK_FALSE(session->socket().isConnected());
    CHECK_FALSE(session->endpoint().isRegistered());

    leave();
    shutDown();
    clock.advance(1h);
    CHECK(answers == std::vector<std::string>{"over", "shutting_down", "over"});
    CHECK(registrations() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a device that wakes registers again")
{
    play(42.5);
    session->setListening(true);
    clock.settle();
    REQUIRE(server.said("live.subscribe").size() == 1);
    shutDown();
    session->start();
    // A registration that comes before the report of the end would be closed by it.
    CHECK(closed().empty());
    clock.settle();
    CHECK(answers == std::vector<std::string>{"over"});
    CHECK(closed().size() == 1);
    CHECK(registrations() == 2);
    CHECK(session->endpoint().isRegistered());
    CHECK(server.said("live.subscribe").size() == 2);

    shutDown();
    session->start();
    shutDown();
    clock.settle();
    CHECK(answers == std::vector<std::string>{"over", "over", "over"});
    CHECK_FALSE(session->socket().isConnected());
    CHECK(registrations() == 2);
    session->start();
    clock.settle();
    CHECK(registrations() == 3);
    leave();
    clock.settle();
    CHECK(answers.back() == "released");
}

TEST_CASE_FIXTURE(Fixture, "a device that plays hears of changes for whoever reads the member's data, on its one connection")
{
    CHECK(server.said("live.subscribe").empty());
    session->setListening(true);
    clock.settle();
    CHECK(server.said("live.subscribe").size() == 1);
    session->setListening(false);
    clock.settle();
    CHECK(session->endpoint().isRegistered());
    CHECK(session->updates().state().status != LiveStatus::Off);
    session->setListening(true);
    clock.settle();
    CHECK(server.said("live.subscribe").size() == 1);
    CHECK(registrations() == 1);
}

TEST_CASE_FIXTURE(Fixture, "the end of the app overtakes a release")
{
    play(10);
    player.silent = true;
    leave();
    clock.advance(MemberLiveSession::kStopAnswer);
    REQUIRE(player.waiting.size() >= 1);
    CHECK(closed().empty());
    shutDown();
    player.silent = false;
    for (const auto &stopped : std::exchange(player.waiting, {})) stopped(PlaybackObservation{.state = "stopped", .position = 11, .volume = {}});
    clock.advance(1h);
    CHECK(answers == std::vector<std::string>{"shutting_down", "over"});
    CHECK(closed().size() == 1);
    CHECK(registrations() == 1);
}

TEST_CASE_FIXTURE(Fixture, "who waits for a release hears of it when the member goes meanwhile, once the player is silent")
{
    play(10);
    player.silent = true;
    leave();
    session->end();
    session.reset();
    clock.settle();
    CHECK(answers.empty());
    REQUIRE_FALSE(player.waiting.empty());
    player.waiting.back()(PlaybackObservation{});
    CHECK(answers.empty());
    clock.settle();
    CHECK(answers == std::vector<std::string>{"released"});
}

TEST_CASE_FIXTURE(Fixture, "a player that answers late reaches no session that is gone")
{
    play(10);
    player.silent = true;
    leave();
    clock.advance(MemberLiveSession::kStopAnswer);
    session.reset();
    for (const auto &stopped : std::exchange(player.waiting, {})) stopped(PlaybackObservation{});
    clock.settle();
    CHECK(answers.empty());
    CHECK(closed().empty());
}

TEST_CASE_FIXTURE(Fixture, "the end of a member's sign-in ends their connection")
{
    server.intercept = [](const auto &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (request.path == "/api/oauth/token") return test::FakePlaybackServer::Reply{.status = 400, .body = Json::object({{"error", "invalid_grant"}})};
        return test::FakePlaybackServer::Reply{.status = 401};
    };
    std::vector<std::string> failures;
    const Connection connection = session->failed.connect([&](const std::string &message) { failures.push_back(message); });
    session->api().send(ApiRequest{.path = "/api/albums/"}, [](const ApiAnswer &) {});
    clock.settle();
    CHECK(members.find("a")->needsApproval);
    CHECK(failures == std::vector<std::string>{"The member's sign-in ended; approve the box again."});
    CHECK_FALSE(session->socket().isConnected());
    CHECK_FALSE(session->endpoint().isRegistered());
}
