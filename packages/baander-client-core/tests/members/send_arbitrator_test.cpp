#include "baander/client/members/send_arbitrator.h"

#include "support/fake_pin_hasher.h"
#include "support/fake_playback_adapter.h"
#include "support/household.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <map>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Names = std::vector<std::string>;

const Json kSong = test::FakePlaybackServer::song("song-1");
const Json kMovie = Json::object({{"kind", "video"}, {"publicId", "video-1"}});

struct Fixture : test::Household
{
    Fixture()
    {
        for (const char *id : {"a", "b", "c"}) add(id);
        sessions.setServer(address);
        sessions.start();
        for (const auto &session : sessions.all()) session->setPlayer(&players[session->member().id]);
        clock.settle();
        scope.connect(sends->wanted, [this] { ++wakes; });
        scope.connect(sends->resumed, [this](const InterruptedPlayback &playback) { resumed.push_back(playback); });
    }

    void use(const std::string &id)
    {
        active.switchTo(id, {});
        clock.settle();
    }

    /** Another device of this member sends this to the device under test. */
    void send(const std::string &id, const Json &media = kMovie)
    {
        auto &server = servers.of(id);
        server.media = media;
        server.desired = "playing";
        server.beginTransfer(server.client()->incarnationId);
        clock.settle();
    }

    /** The server has given the transfer up, as it does for a sender who takes it back and for a device that is gone. */
    void dropTransfer(const std::string &id)
    {
        auto &server = servers.of(id);
        server.commands.clear();
        server.transfer = {};
        ++server.revision;
        server.push();
        clock.settle();
    }

    /** What the device answered the last `prepare` of this member with, empty while it has not. */
    std::string answerTo(const std::string &id)
    {
        const auto acks = servers.of(id).said("session.ack");
        const auto prepare = std::ranges::find_if(acks.rbegin(), acks.rend(), [](const Json &ack) {
            return ack["outcome"].string() == "prepared" || ack["outcome"].string() == "rejected";
        });
        if (prepare == acks.rend()) return {};
        return (*prepare)["outcome"].string() == "prepared" ? "prepared" : (*prepare)["rejectionReason"].string();
    }

    bool plays(const std::string &id) { return players[id].state.state == "playing"; }

    test::FakeHouseholdServer servers{clock.loop};
    std::map<std::string, test::FakePlaybackAdapter> players;
    MemberLiveSessions sessions{access(servers), servers,
                                PlaybackDevice{.id = "device", .name = "Hall", .capabilities = {"song", "video"}, .pageId = "page"}};
    ActiveMember active{clock.loop, members, &sessions};
    test::FakePinHasher hasher;
    PinStore pins{storage, hasher, clock.loop};
    WatchTogether group{members};
    std::optional<SendArbitrator> sends{std::in_place, clock.loop, members, active, sessions, pins, group};
    int wakes = 0;
    std::vector<InterruptedPlayback> resumed;
    Scope scope;
};

/** Somebody at the device let the send of `b` in while `a` was 42 seconds into a film. */
struct Accepted : Fixture
{
    void accept()
    {
        servers.of("a").media = kMovie;
        ++servers.of("a").revision;
        servers.of("a").push();
        use("a");
        players["a"].state = {.state = "playing", .position = 42.5, .volume = 1.0};
        send("b", kSong);
        REQUIRE(sends->accept());
        clock.settle();
    }
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a send of the member who uses the device plays at once")
{
    use("a");
    send("a");
    CHECK_FALSE(sends->question());
    CHECK(answerTo("a") == "prepared");
    CHECK(plays("a"));
    CHECK(wakes == 1);
    CHECK(sends->leavePlayer());
}

TEST_CASE_FIXTURE(Fixture, "a send of another member asks, and a no leaves everything as it was")
{
    use("a");
    players["a"].listenerPlays({"song-9"}, 0);
    int changes = 0;
    scope.connect(sends->questionChanged, [&] { ++changes; });
    send("b");
    CHECK(sends->question() == SendQuestion{.member = "b", .name = "b", .title = "Switch to b?", .message = "b sent a movie to this TV.", .left = 30s});
    CHECK(changes == 1);
    CHECK(wakes == 1);
    CHECK(answerTo("b").empty());

    CHECK(sends->decline());
    clock.settle();
    CHECK_FALSE(sends->question());
    CHECK(changes == 2);
    CHECK(answerTo("b") == "declined_at_destination");
    CHECK(active.id() == "a");
    CHECK(plays("a"));
    CHECK_FALSE(std::ranges::contains(players["b"].calls, std::string("prepare")));
    CHECK_FALSE(sends->failure());
    CHECK_FALSE(sends->decline());
    CHECK_FALSE(sends->accept());

    send("c", kSong);
    CHECK(sends->question()->message == "c sent music to this TV.");
}

TEST_CASE_FIXTURE(Fixture, "without an answer in 30 seconds it is a no")
{
    use("a");
    send("b");
    std::vector<seconds> left;
    scope.connect(sends->questionChanged, [&] { left.push_back(sends->question() ? sends->question()->left : -1s); });
    clock.advance(2s);
    CHECK(left == std::vector<seconds>{29s, 28s});
    clock.advance(27'999ms);
    CHECK(sends->question()->left == 1s);
    CHECK(answerTo("b").empty());
    clock.advance(1ms);
    CHECK(answerTo("b") == "declined_at_destination");
    CHECK(left.back() == -1s);
    const auto changes = left.size();
    clock.advance(5s);
    CHECK(left.size() == changes);
}

TEST_CASE_FIXTURE(Fixture, "a question counts the time that the device slept")
{
    use("a");
    send("b");
    clock.jump(12s);
    CHECK(sends->question()->left == 18s);
    clock.jump(18s);
    CHECK_FALSE(sends->question());
}

TEST_CASE_FIXTURE(Fixture, "one send at a time occupies the device")
{
    use("a");
    send("b");
    send("c");
    CHECK(answerTo("c") == "destination_busy");
    CHECK(sends->question()->member == "b");
    CHECK(wakes == 1);

    SUBCASE("the next one asks after the answer")
    {
        sends->decline();
        clock.settle();
        send("c");
        CHECK(sends->question()->member == "c");
    }
    SUBCASE("also while the member before is being released")
    {
        players["a"].silent = true;
        CHECK(sends->accept());
        clock.settle();
        CHECK(active.isSwitching());
        send("c", kSong);
        CHECK(servers.of("c").said("session.ack").size() == 2);
        CHECK(answerTo("c") == "destination_busy");
    }
}

TEST_CASE_FIXTURE(Accepted, "a yes hands the device to the sender and plays")
{
    accept();
    CHECK_FALSE(sends->question());
    CHECK(active.id() == "b");
    CHECK(answerTo("b") == "prepared");
    CHECK(plays("b"));
    CHECK_FALSE(plays("a"));
    CHECK(servers.of("a").bodies("/api/session/close").size() == 1);
    CHECK_FALSE(sends->failure());
    send("c");
    CHECK(sends->question()->member == "c");
}

TEST_CASE_FIXTURE(Accepted, "an accepted send that does not play offers to go on with what it interrupted")
{
    players["b"].refusal = "audio_codec_unsupported";
    accept();
    const InterruptedPlayback film{.member = "a", .name = "a", .media = kMovie, .position = 42.5, .resumeText = "Resume a's movie"};
    CHECK(sends->failure() == SendFailure{.name = "b", .message = "b's send could not be played (audio_codec_unsupported).", .interrupted = film});
    CHECK(answerTo("b") == "audio_codec_unsupported");
    CHECK(active.id() == "b");
    CHECK(resumed.empty());

    SUBCASE("which gives the device back and starts nothing")
    {
        CHECK(sends->resume());
        CHECK_FALSE(sends->failure());
        clock.settle();
        CHECK(active.id() == "a");
        CHECK(resumed == std::vector{film});
        CHECK_FALSE(plays("a"));
    }
    SUBCASE("until it is dismissed")
    {
        sends->dismissFailure();
        CHECK_FALSE(sends->failure());
        CHECK_FALSE(sends->resume());
        CHECK(active.id() == "b");
    }
    SUBCASE("until another send plays")
    {
        players["b"].refusal.clear();
        send("b");
        CHECK(plays("b"));
        CHECK_FALSE(sends->failure());
    }
    SUBCASE("unless that member has signed out meanwhile")
    {
        REQUIRE(members.setNeedsApproval("a", true));
        CHECK(sends->failure() == SendFailure{.name = "b", .message = "b's send could not be played (audio_codec_unsupported).", .interrupted = {}});
        CHECK_FALSE(sends->resume());
        CHECK_FALSE(sends->failure());
        CHECK(active.id() == "b");
    }
}

TEST_CASE_FIXTURE(Fixture, "a question ends when nobody waits for its answer")
{
    use("a");
    send("b");
    REQUIRE(sends->question());

    SUBCASE("because the server gave the transfer up")
    {
        dropTransfer("b");
        CHECK_FALSE(sends->question());
        CHECK(answerTo("b").empty());
    }
    SUBCASE("because it did so while the connection was away")
    {
        servers.of("b").dropSockets();
        dropTransfer("b");
        CHECK(sends->question());
        CHECK(clock.advanceUntil([&] { return !sends->question(); }, 10s));
    }
    SUBCASE("because the sender's sign-in ended") { REQUIRE(members.setNeedsApproval("b", true)); }
    SUBCASE("because the sender was removed") { REQUIRE(members.remove("b")); }
    CHECK_FALSE(sends->question());
    CHECK_FALSE(sends->accept());
    CHECK(active.id() == "a");
    CHECK_FALSE(sends->failure());
    send("c");
    CHECK(sends->question()->member == "c");
}

TEST_CASE_FIXTURE(Fixture, "a question stays while the connection comes back")
{
    use("a");
    send("b");
    servers.of("b").dropSockets();
    clock.advance(5s);
    REQUIRE(sessions.find("b")->endpoint().isRegistered());
    CHECK(sends->question()->left == 25s);
}

TEST_CASE_FIXTURE(Fixture, "a device that does not receive refuses every send as busy")
{
    use("a");
    send("b");
    sends->setReceiving(false);
    clock.settle();
    CHECK_FALSE(sends->question());
    CHECK(answerTo("b") == "destination_busy");
    send("a");
    CHECK(answerTo("a") == "destination_busy");
    CHECK(wakes == 1);
    sends->setReceiving(true);
    send("a");
    CHECK(plays("a"));
}

TEST_CASE_FIXTURE(Accepted, "an accepted send that is never played frees the device")
{
    players["b"].silent = true;
    accept();
    CHECK(active.id() == "b");
    send("c");
    CHECK(answerTo("c") == "destination_busy");
    CHECK_FALSE(sends->failure());

    SUBCASE("when the server gives the transfer up")
    {
        servers.of("b").dropSockets();
        dropTransfer("b");
        CHECK(clock.advanceUntil([&] { return sends->failure().has_value(); }, 10s));
    }
    SUBCASE("when the command expires without a connection")
    {
        servers.of("b").intercept = [](const auto &) { return test::FakePlaybackServer::refusal(503, "Away."); };
        servers.of("b").dropSockets();
        clock.advance(19s);
        CHECK_FALSE(sends->failure());
        clock.advance(1s);
    }
    SUBCASE("when the sender's sign-in ends") { REQUIRE(members.setNeedsApproval("b", true)); }
    REQUIRE(sends->failure());
    CHECK(sends->failure()->message == "b's send could not be played (unknown).");
    CHECK(sends->failure()->interrupted->member == "a");
    use("a");
    send("c");
    CHECK(sends->question()->member == "c");
}

TEST_CASE_FIXTURE(Fixture, "a yes that comes to nothing is told")
{
    use("a");
    send("b");
    REQUIRE(sends->question());
    sessions.shutDown({});
    CHECK(sends->accept());
    clock.settle();
    CHECK(active.id() == "a");
    CHECK_FALSE(plays("b"));
    clock.advance(20s);
    CHECK(sends->failure()->message == "b's send could not be played (unknown).");
}

TEST_CASE_FIXTURE(Fixture, "a send to a device that nobody uses plays at once")
{
    send("b");
    CHECK_FALSE(sends->question());
    CHECK(active.id() == "b");
    CHECK(plays("b"));
    CHECK(wakes == 1);
    CHECK(sends->leavePlayer());
}

TEST_CASE_FIXTURE(Fixture, "a send to a device that nobody uses opens only the player of a member with a PIN")
{
    REQUIRE(pins.change("b", {}, "2468").ok());
    send("b");
    CHECK(plays("b"));
    CHECK_FALSE(sends->leavePlayer());
    CHECK(sends->duePin()->member == "b");
}

TEST_CASE_FIXTURE(Accepted, "a yes opens only the player of a member with a PIN")
{
    REQUIRE(pins.change("b", {}, "2468").ok());
    int changes = 0;
    scope.connect(sends->pinChanged, [&] { ++changes; });
    accept();
    CHECK(plays("b"));
    CHECK_FALSE(sends->duePin());
    CHECK_FALSE(sends->enterPin("2468"));

    CHECK_FALSE(sends->leavePlayer());
    CHECK(sends->duePin() == DuePin{.member = "b", .name = "b", .message = {}});
    CHECK(changes == 1);
    CHECK_FALSE(sends->enterPin("0000"));
    CHECK(sends->duePin()->message == "That PIN is incorrect. 4 attempts left.");
    CHECK(sends->duePin()->lockedFor == 0s);

    SUBCASE("the right one lets the player close for good")
    {
        CHECK(sends->enterPin("2468"));
        CHECK_FALSE(sends->duePin());
        CHECK(sends->leavePlayer());
    }
    SUBCASE("without one the player stays")
    {
        sends->cancelPin();
        CHECK_FALSE(sends->duePin());
        CHECK_FALSE(sends->leavePlayer());
        CHECK(sends->duePin()->message.empty());
    }
    SUBCASE("too many wrong ones lock it")
    {
        for (int attempt = 0; attempt < 4; ++attempt) sends->enterPin("0000");
        CHECK(sends->duePin()->lockedFor == 60s);
    }
    SUBCASE("picking the member asked for it")
    {
        sends->memberPicked("a");
        CHECK(sends->duePin());
        sends->memberPicked("b");
        CHECK_FALSE(sends->duePin());
        CHECK(sends->leavePlayer());
    }
    SUBCASE("another member does not owe it")
    {
        use("a");
        CHECK_FALSE(sends->duePin());
        CHECK_FALSE(sends->enterPin("2468"));
        CHECK(sends->leavePlayer());
        use("b");
        CHECK(sends->leavePlayer());
    }
}

TEST_CASE_FIXTURE(Fixture, "a member who sends to themselves owes no PIN")
{
    REQUIRE(pins.change("a", {}, "2468").ok());
    use("a");
    send("a");
    CHECK(plays("a"));
    CHECK(sends->leavePlayer());
}

TEST_CASE_FIXTURE(Fixture, "a send within a group plays at once and makes the sender its starter")
{
    REQUIRE(pins.change("b", {}, "2468").ok());
    use("a");
    REQUIRE(group.start({"a", "b"}));
    send("b");
    CHECK_FALSE(sends->question());
    CHECK(plays("b"));
    CHECK(active.id() == "b");
    CHECK(group.starter() == "b");
    CHECK(group.members() == Names{"a", "b"});
    CHECK(servers.of("a").bodies("/api/session/close").size() == 1);
    CHECK(sends->leavePlayer());

    SUBCASE("and a yes to somebody else ends the group")
    {
        send("c");
        REQUIRE(sends->question());
        CHECK(group.isActive());
        CHECK(sends->accept());
        CHECK_FALSE(group.isActive());
        clock.settle();
        CHECK(active.id() == "c");
        CHECK(plays("c"));
        CHECK(servers.of("b").bodies("/api/session/close").size() == 1);
    }
    SUBCASE("a starter who does not use the device is released too")
    {
        use("a");
        send("c");
        CHECK(sends->accept());
        clock.settle();
        CHECK(plays("c"));
        CHECK(servers.of("a").bodies("/api/session/close").size() == 2);
        CHECK(servers.of("b").bodies("/api/session/close").size() == 2);
    }
}

TEST_CASE_FIXTURE(Fixture, "a group goes on without a sender who signs out during the handover")
{
    use("a");
    REQUIRE(group.start({"a", "b", "c"}));
    players["a"].silent = true;
    send("b");
    REQUIRE(active.isSwitching());
    REQUIRE(members.setNeedsApproval("b", true));
    players["a"].waiting.front()(players["a"].state);
    clock.settle();
    CHECK(active.id() == "a");
    CHECK(group.starter() == "a");
    CHECK(group.members() == Names{"a", "c"});
    CHECK_FALSE(plays("b"));
}

TEST_CASE_FIXTURE(Fixture, "listeners may destroy the arbitrator")
{
    use("a");
    SUBCASE("when it asks")
    {
        scope.connect(sends->wanted, [this] { sends.reset(); });
        send("b");
    }
    SUBCASE("when somebody answers")
    {
        send("b");
        scope.connect(sends->questionChanged, [this] { sends.reset(); });
        SUBCASE("yes") { sends->accept(); }
        SUBCASE("no") { sends->decline(); }
    }
    SUBCASE("when the member changes")
    {
        send("b");
        scope.connect(active.changed, [this] { sends.reset(); });
        sends->accept();
    }
    clock.advance(1min);
    CHECK_FALSE(sends);
}
