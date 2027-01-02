#include "baander/client/base/uuid.h"
#include "party/party_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <map>
#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::FakePartyServer;
using test::PartyFixture;

namespace {

using Strings = std::vector<std::string>;

constexpr const char *kOtherParty = "partySaturday00000002";

/** What became of a request: nothing yet, an empty text for a success, or the failure's sentence. */
struct Outcome
{
    std::optional<std::string> text;

    PartyClient::Done done()
    {
        return [this](const std::optional<Failure> &failure) { text = failure ? failure->message : ""; };
    }
};

Json stateWith(const FakePartyServer &party, const std::map<std::string, Json> &changes)
{
    Json state = party.state();
    for (const auto &[name, value] : changes) state.set(name, value);
    return state;
}

} // namespace

TEST_CASE("a socket that opens enters the party's room without naming a device")
{
    PartyFixture f;
    f.party.followDevice = "browser-1";
    REQUIRE(f.join());
    CHECK(f.client->sessionId() == f.party.id);
    REQUIRE(f.party.heard("party.join").size() == 1);
    CHECK_FALSE(f.party.last("party.join").contains("deviceId"));

    f.server.dropSockets();
    f.clock.settle();
    CHECK_FALSE(f.client->isConnected());
    CHECK(f.client->sessionId() == f.party.id);
    REQUIRE(f.clock.advanceUntil([&] { return f.party.heard("party.join").size() == 2; }));
    CHECK_FALSE(f.party.last("party.join").contains("deviceId"));
    CHECK(f.party.followDevice == "browser-1");
}

TEST_CASE("a socket that is open already is used at once")
{
    PartyFixture f;
    f.socket.start();
    REQUIRE(f.clock.advanceUntil([&] { return f.socket.isConnected(); }));
    f.client->attach(f.api, FakePartyServer::kUser, f.socket);
    CHECK(f.client->isConnected());
    CHECK(f.clock.advanceUntil([&] { return !f.client->state().isNull(); }));
}

TEST_CASE("a new connection reads what was missed and measures the server's time again")
{
    PartyFixture f;
    REQUIRE(f.join());
    f.clock.advance(500ms);
    CHECK(f.client->serverNow() == f.party.now());
    f.server.dropSockets();
    f.party.playbackState = "playing";
    f.party.revision = 9;
    f.party.ahead += 3s;
    REQUIRE(f.clock.advanceUntil([&] { return f.client->state()["playbackState"].string() == "playing"; }));
    CHECK(f.client->serverNow() == f.party.now());
}

TEST_CASE("an older state and another party's are dropped")
{
    PartyFixture f;
    f.party.revision = 5;
    REQUIRE(f.join());
    int changes = 0;
    const Connection listener = f.client->changed.connect([&] { ++changes; });
    f.party.pushState(stateWith(f.party, {{"revision", 4}, {"playbackState", "playing"}}));
    f.party.pushState(stateWith(f.party, {{"revision", 50}, {"publicId", kOtherParty}}));
    f.party.pushState(f.client->state());
    f.clock.settle();
    CHECK(changes == 0);
    f.party.pushState(stateWith(f.party, {{"controlShared", true}}));
    f.clock.settle();
    CHECK(changes == 1);
    CHECK(f.client->state()["controlShared"].boolean());
    CHECK(f.client->state()["playbackState"].string() == "paused");
}

TEST_CASE("a failed read is repeated after ever longer waits")
{
    PartyFixture f;
    f.party.down = true;
    REQUIRE(f.connect());
    f.clock.settle();
    CHECK(f.party.asked().size() == 1);
    std::vector<int> waits;
    for (int waited = 0; waits.size() < 7;) {
        const std::size_t before = f.party.asked().size();
        f.clock.advance(1s);
        ++waited;
        if (f.party.asked().size() == before) continue;
        waits.push_back(waited);
        waited = 0;
    }
    CHECK(waits == std::vector{1, 2, 4, 8, 16, 30, 30});
    CHECK(f.client->sessionId().empty());

    f.party.down = false;
    f.clock.advance(30s);
    CHECK(f.client->state()["publicId"].string() == f.party.id);
    // The next failure begins with the short wait again.
    f.party.down = true;
    f.client->follow(f.party.id);
    f.clock.settle();
    const std::size_t before = f.party.asked().size();
    f.clock.advance(1s);
    CHECK(f.party.asked().size() == before + 1);
}

TEST_CASE("a party the server no longer lists is over")
{
    PartyFixture f;
    REQUIRE(f.join());
    f.server.dropSockets();
    f.party.takesPart = false;
    f.clock.advance(2s);
    CHECK(f.client->isConnected());
    CHECK(f.client->sessionId().empty());
    CHECK(f.client->state().isNull());
}

TEST_CASE("playing here names the device")
{
    PartyFixture f;
    CHECK_FALSE(f.client->playHere("desktop-1"));
    REQUIRE(f.join());
    CHECK(f.client->ownMember()["followDevice"].isNull());
    CHECK(f.client->playHere("desktop-1"));
    f.clock.settle();
    CHECK(f.client->ownMember()["followDevice"].string() == "desktop-1");
    CHECK(f.party.last("party.join")["deviceId"].string() == "desktop-1");
}

TEST_CASE("the host has control, and the others when it is shared")
{
    PartyFixture f;
    CHECK_FALSE(f.client->hasControl());
    REQUIRE(f.join());
    CHECK_FALSE(f.client->hasControl());
    f.party.controlShared = true;
    f.party.push();
    f.clock.settle();
    CHECK(f.client->hasControl());
    f.party.controlShared = false;
    f.party.host = FakePartyServer::kUser;
    f.party.push();
    f.clock.settle();
    CHECK(f.client->hasControl());
}

TEST_CASE("requests carry an id and need a connection")
{
    PartyFixture f;
    CHECK_FALSE(f.client->command("play"));
    REQUIRE(f.join());
    CHECK(f.client->command("seek", 12.5));
    CHECK(f.client->stepOut());
    CHECK(f.client->returnToParty());
    f.clock.settle();
    const Json command = f.party.last("party.command");
    CHECK(command["sessionId"].string() == f.party.id);
    CHECK(command["action"].string() == "seek");
    CHECK(command["position"].number() == 12.5);
    CHECK(isUuid(command["requestId"].string()));
    CHECK(isUuid(f.party.last("party.step")["requestId"].string()));
    CHECK(command["requestId"] != f.party.last("party.step")["requestId"]);
    REQUIRE(f.party.heard("party.return").size() == 1);
    CHECK(f.client->command("skip"));
    f.clock.settle();
    CHECK_FALSE(f.party.last("party.command").contains("position"));
}

TEST_CASE("a request the server had no time for is sent again, and then reported")
{
    PartyFixture f;
    REQUIRE(f.join());
    Strings refusals;
    const Connection listener = f.client->refused.connect([&](const std::string &reason, const std::string &) { refusals.push_back(reason); });
    const auto tooBusyFor = [&f](const Json &request) {
        f.server.broadcast(Json::object({{"type", "error"}, {"reason", "rate_limited"}, {"message", "Too many messages are waiting"},
                                         {"requestId", request["requestId"]}}));
        f.clock.settle();
    };
    const auto asked = [&f] { return f.party.heard("party.step").size() + f.party.heard("party.return").size(); };

    REQUIRE(f.client->stepOut());
    f.clock.settle();
    const Json step = f.party.last("party.step");
    for (std::size_t times = 1; times <= 3; ++times) {
        tooBusyFor(step);
        CHECK(asked() == times);
        f.clock.advance(1s);
        CHECK(asked() == times + 1);
        CHECK(f.party.last("party.step") == step);
        CHECK(refusals.empty());
    }
    tooBusyFor(step);
    f.clock.advance(5s);
    CHECK(asked() == 4);
    CHECK(refusals == Strings{"rate_limited"});

    // An answered request is over, and an earlier one is not repeated behind a later one.
    REQUIRE(f.client->stepOut());
    f.clock.settle();
    const Json earlier = f.party.last("party.step");
    REQUIRE(f.client->returnToParty());
    f.clock.settle();
    tooBusyFor(earlier);
    f.clock.advance(5s);
    CHECK(asked() == 6);
    CHECK(refusals == Strings{"rate_limited", "rate_limited"});

    // The refusal of another client on the same socket.
    tooBusyFor(Json::object({{"requestId", f.clock.loop.uuid()}}));
    CHECK(refusals.size() == 2);
}

TEST_CASE("a later request reports the one that waits for its repetition")
{
    for (const bool wasRepeated : {false, true}) {
        CAPTURE(wasRepeated);
        PartyFixture f;
        REQUIRE(f.join());
        Strings refusals;
        const Connection listener = f.client->refused.connect([&](const std::string &reason, const std::string &) { refusals.push_back(reason); });
        REQUIRE(f.client->stepOut());
        f.clock.settle();
        const auto tooBusy = [&f, step = f.party.last("party.step")] {
            f.server.broadcast(Json::object({{"type", "error"}, {"reason", "rate_limited"}, {"requestId", step["requestId"]}}));
            f.clock.settle();
        };
        tooBusy();
        if (wasRepeated) f.clock.advance(1s);
        REQUIRE(f.client->returnToParty());
        f.clock.settle();
        CHECK(refusals.size() == (wasRepeated ? 0 : 1));
        if (wasRepeated) tooBusy();
        f.clock.advance(5s);
        CHECK(refusals == Strings{"rate_limited"});
        CHECK(f.party.heard("party.step").size() == (wasRepeated ? 2 : 1));
        CHECK(f.party.heard("party.return").size() == 1);
    }
}

TEST_CASE("a request that waits for its repetition ends with the connection")
{
    PartyFixture f;
    REQUIRE(f.join());
    REQUIRE(f.client->stepOut());
    f.clock.settle();
    f.server.broadcast(Json::object({{"type", "error"}, {"reason", "rate_limited"}, {"requestId", f.party.last("party.step")["requestId"]}}));
    f.clock.settle();
    f.server.dropSockets();
    f.clock.advance(5s);
    CHECK(f.party.heard("party.step").size() == 1);
}

TEST_CASE("a join that nothing answers is sent again")
{
    PartyFixture f;
    f.party.answersJoins = false;
    REQUIRE(f.join());
    REQUIRE(f.client->playHere("desktop-1"));
    f.clock.settle();
    const auto asked = [&f] { return f.party.heard("party.join").size(); };
    REQUIRE(asked() == 2);

    f.clock.advance(10s);
    CHECK(asked() == 3);
    CHECK(f.party.last("party.join")["deviceId"].string() == "desktop-1");
    f.party.answersJoins = true;
    f.clock.advance(10s);
    CHECK(asked() == 4);
    f.clock.advance(60s);
    CHECK(asked() == 4);

    // A refusal is an answer too.
    f.party.answersJoins = false;
    REQUIRE(f.client->playHere("desktop-1"));
    f.server.broadcast(Json::object({{"type", "error"}, {"reason", "party_full"}}));
    f.clock.advance(60s);
    CHECK(asked() == 5);

    REQUIRE(f.client->playHere("desktop-1"));
    f.clock.advance(120s);
    CHECK(asked() == 9);
}

TEST_CASE("a join that is sent again after a later request names no device, which would undo it")
{
    PartyFixture f;
    REQUIRE(f.join());
    f.party.answersJoins = false;
    for (const bool stepsOut : {true, false}) {
        REQUIRE(f.client->playHere("desktop-1"));
        f.clock.advance(1s);
        CHECK(f.party.last("party.join")["deviceId"].string() == "desktop-1");
        const std::size_t before = f.party.heard("party.join").size();
        REQUIRE((stepsOut ? f.client->stepOut() : f.client->command("pause")));
        f.clock.advance(10s);
        CHECK(f.party.heard("party.join").size() == before + 1);
        CHECK_FALSE(f.party.last("party.join").contains("deviceId"));
    }
}

TEST_CASE("leaving on the socket ends the party here at once")
{
    PartyFixture f;
    REQUIRE(f.join());
    Outcome left;
    f.client->leave(left.done());
    CHECK(f.client->sessionId().empty());
    CHECK(f.client->state().isNull());
    CHECK_FALSE(left.text);
    f.clock.settle();
    CHECK(left.text == "");
    CHECK(f.party.heard("party.leave").size() == 1);
    CHECK_FALSE(f.party.takesPart);
}

TEST_CASE("leaving without the socket asks over HTTP")
{
    PartyFixture f;
    REQUIRE(f.join());
    f.socket.stop();
    f.client->handleSessionEnded();
    CHECK_FALSE(f.client->isConnected());

    f.party.down = true;
    Outcome refused;
    f.client->leave(refused.done());
    f.clock.settle();
    CHECK(refused.text == "Down.");
    CHECK(f.client->sessionId() == f.party.id);

    f.party.down = false;
    Outcome left;
    f.client->leave(left.done());
    f.clock.settle();
    CHECK(left.text == "");
    CHECK(f.client->sessionId().empty());
}

TEST_CASE("a party left without a connection is left on the server with the next one")
{
    PartyFixture f;
    REQUIRE(f.join());
    f.party.goOffline();
    f.clock.settle();
    Outcome left;
    f.client->leave(left.done());
    f.clock.settle();
    CHECK(left.text == "");
    CHECK(f.client->sessionId().empty());
    CHECK(f.party.takesPart);

    const std::size_t before = f.party.asked().size();
    f.party.goOnline();
    REQUIRE(f.clock.advanceUntil([&] { return f.client->isConnected(); }));
    const Strings asked = f.party.asked();
    CHECK(Strings(asked.begin() + static_cast<std::ptrdiff_t>(before), asked.end())
          == Strings{"POST /api/party/sessions/partyFriday0000000001/leave", "GET /api/party/sessions/"});
    CHECK_FALSE(f.party.takesPart);
    CHECK(f.client->sessionId().empty());
}

TEST_CASE("a party that was joined again is not left with the next connection")
{
    PartyFixture f;
    REQUIRE(f.join());
    f.party.goOffline();
    f.clock.settle();
    Outcome left;
    f.client->leave(left.done());
    f.clock.settle();
    CHECK(left.text == "");
    f.party.goOnline();
    f.client->follow(f.party.id);
    REQUIRE(f.clock.advanceUntil([&] { return !f.client->state().isNull(); }));
    CHECK(f.party.takesPart);
    CHECK(f.client->sessionId() == f.party.id);
}

TEST_CASE("a party that the last account could not leave stays with the next account")
{
    PartyFixture f;
    REQUIRE(f.join());
    f.party.goOffline();
    REQUIRE(f.clock.advanceUntil([&] { return !f.client->isConnected(); }));
    Outcome left;
    f.client->leave(left.done());
    f.client->detach();
    f.clock.settle();
    CHECK_FALSE(left.text);

    f.party.goOnline();
    f.client->attach(f.api, FakePartyServer::kHost, f.socket);
    REQUIRE(f.clock.advanceUntil([&] { return !f.client->state().isNull(); }));
    CHECK(f.party.takesPart);
    // Only the request of the last account, which nobody answered.
    CHECK(std::ranges::count(f.party.asked(), std::string("POST /api/party/sessions/partyFriday0000000001/leave")) == 1);
}

TEST_CASE("notices end and begin a party")
{
    PartyFixture f;
    REQUIRE(f.join());
    std::vector<std::pair<std::string, std::string>> notices;
    const Connection listener = f.client->noticeReceived.connect([&](const std::string &party, const std::string &notice) {
        notices.emplace_back(party, notice);
    });
    f.party.notice("party_ended", kOtherParty);
    f.party.notice("join_request");
    f.clock.settle();
    CHECK(f.client->sessionId() == f.party.id);
    f.party.notice("removed");
    f.clock.settle();
    CHECK(f.client->sessionId().empty());
    CHECK(f.client->state().isNull());
    // The account joins in a browser.
    f.party.notice("joined");
    f.clock.settle();
    CHECK(f.client->state()["publicId"].string() == f.party.id);
    CHECK_FALSE(f.party.last("party.join").contains("deviceId"));
    CHECK(notices == std::vector<std::pair<std::string, std::string>>{
        {kOtherParty, "party_ended"}, {f.party.id, "join_request"}, {f.party.id, "removed"}, {f.party.id, "joined"}});
}

TEST_CASE("only refusals of the party are reported")
{
    PartyFixture f;
    REQUIRE(f.join());
    Strings refusals;
    const Connection listener = f.client->refused.connect([&](const std::string &reason, const std::string &message) {
        refusals.push_back(reason + ": " + message);
    });
    const auto refuse = [&f](const char *reason, const char *message) {
        f.server.broadcast(Json::object({{"type", "error"}, {"reason", reason}, {"message", message}}));
    };
    refuse("unknown_type", "No.");
    refuse("party_full", "The party is full.");
    f.clock.settle();
    CHECK(refusals == Strings{"party_full: The party is full. Try again when someone leaves."});
}

TEST_CASE("the followed party's members are reported as they come and go")
{
    PartyFixture f;
    REQUIRE(f.join());
    Strings events;
    const Connection listener = f.client->memberEvent.connect(
        [&](const std::string &user, const std::string &action, const std::string &reason) { events.push_back(join({user, action, reason}, " ")); });
    const auto event = [&f](const std::string &party, const char *user, const char *action, const char *reason) {
        f.server.broadcast(Json::object({
            {"type", "party.member_event"}, {"sessionId", party}, {"userId", user}, {"action", action}, {"reason", reason}}));
    };
    event(kOtherParty, "userEve00000000000001", "join", "");
    event(f.party.id, FakePartyServer::kHost, "leave", "left");
    f.clock.settle();
    CHECK(events == Strings{"hostAnna0000000000001 leave left"});
}

TEST_CASE("songs are added in order")
{
    PartyFixture f;
    REQUIRE(f.join());
    Outcome added;
    f.client->addToQueue("song", {"song-1", "song-2"}, added.done());
    CHECK_FALSE(added.text);
    f.clock.settle();
    CHECK(added.text == "");
    CHECK(f.party.added == std::vector{Json::object({{"type", "song"}, {"id", "song-1"}}), Json::object({{"type", "song"}, {"id", "song-2"}})});
}

TEST_CASE("an addition that fails ends with the reason")
{
    PartyFixture f;
    Outcome none;
    f.client->addToQueue("song", {"song-1"}, none.done());
    CHECK_FALSE(none.text);
    f.clock.settle();
    CHECK(none.text == "You are not in a party.");

    REQUIRE(f.join());
    f.party.down = true;
    Outcome refused;
    f.client->addToQueue("song", {"song-1", "song-2"}, refused.done());
    f.clock.settle();
    CHECK(refused.text == "Down.");
    CHECK(std::ranges::count(f.party.asked(), std::string("POST /api/party/sessions/partyFriday0000000001/queue")) == 1);
}

TEST_CASE("an account that leaves forgets the party and hears of no earlier request")
{
    PartyFixture f;
    REQUIRE(f.join());
    int changes = 0;
    const Connection listener = f.client->changed.connect([&] { ++changes; });
    Outcome added;
    f.client->addToQueue("song", {"song-1"}, added.done());
    f.client->detach();
    CHECK(changes == 1);
    CHECK(f.client->sessionId().empty());
    CHECK_FALSE(f.client->isConnected());
    const std::size_t asked = f.party.asked().size();
    f.party.push();
    f.clock.advance(1min);
    CHECK(f.client->state().isNull());
    CHECK_FALSE(added.text);
    CHECK(f.party.asked().size() <= asked + 1);
    CHECK(f.party.heard("party.leave").empty());
    f.client->detach();
    CHECK(changes == 1);
}

TEST_CASE("a listener may end the client at any change")
{
    // The changes are the connection, the party it finds, and its state.
    for (int last = 1; last <= 3; ++last) {
        CAPTURE(last);
        PartyFixture f;
        int changes = 0;
        Connection listener = f.client->changed.connect([&] {
            if (++changes == last) f.client.reset();
        });
        f.socket.start();
        f.client->attach(f.api, FakePartyServer::kUser, f.socket);
        f.clock.advance(5s);
        CHECK(changes == last);
        CHECK(f.client == nullptr);
    }
    PartyFixture f;
    REQUIRE(f.join());
    const Connection listener = f.client->changed.connect([&] { f.client.reset(); });
    f.party.notice("removed");
    f.clock.settle();
    CHECK(f.client == nullptr);
}
