#include "baander/client/playback/endpoint_client.h"
#include "support/fake_playback_adapter.h"
#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Strings = std::vector<std::string>;

const PlaybackDevice kTelevision{
    .id = "11111111-1111-4111-8111-111111111111",
    .name = "Living room TV",
    .kind = "tv",
    .capabilities = {"song", "video"},
    .pageId = "page",
};

Json movie()
{
    return Json::object({{"kind", "video"}, {"publicId", "video-1"}});
}

/** An endpoint whose server is played by the test. */
struct Fixture : test::LiveFixture
{
    Fixture()
    {
        endpoint->configure(kTelevision, "endpoint");
        endpoint->setAdapter(&player);
        listeners.push_back(endpoint->failed.connect([this](const std::string &message) { failures.push_back(message); }));
        listeners.push_back(endpoint->commandRejected.connect([this](const std::string &id, const std::string &reason) {
            rejected.push_back(id + ' ' + reason);
        }));
        socket.start();
        connect();
        endpoint->attach(api, socket);
    }

    void connect()
    {
        giveTicket();
        webSocket.last().open();
    }

    Json snapshot(int revision, Json commands = Json::array(), const char *active = nullptr) const
    {
        return Json::object({
            {"schemaVersion", 1}, {"publicId", "session"}, {"revision", revision}, {"media", movie()}, {"position", 40},
            {"currentTrackIndex", 2}, {"activeIncarnationId", active == nullptr ? Json() : Json(active)},
            {"destinations", Json::array()}, {"commands", std::move(commands)}});
    }

    void receive(Json data) { webSocket.last().receive(Json::object({{"type", "session.snapshot"}, {"data", std::move(data)}})); }

    /** The server's answer to the registration. */
    void answerRegistration(int epoch = 1, int revision = 1, Json commands = Json::array())
    {
        Json data = snapshot(revision, std::move(commands));
        const std::string number = std::to_string(epoch);
        data.set("endpoint", Json::object({
            {"destinationId", "destination"}, {"incarnationId", "incarnation-" + number}, {"epoch", epoch},
            {"capability", "capability-" + number}, {"recoveryCredential", "credential"}}));
        receive(std::move(data));
    }

    void join()
    {
        http.last().answer(200);
        answerRegistration();
    }

    Json command(const std::string &id, const char *type, int revision, Json payload = {}, int epoch = 1)
    {
        if (!payload.contains("desiredState")) payload.set("desiredState", "playing");
        if (!payload.contains("media")) payload.set("media", movie());
        return Json::object({
            {"id", id}, {"attemptId", "attempt"}, {"revision", revision},
            {"incarnationId", "incarnation-" + std::to_string(epoch)}, {"epoch", epoch}, {"type", type},
            {"payload", std::move(payload)}, {"expiresAt", isoTime(clock.host.wallNow() + 20s)}});
    }

    /** The messages of this type on the present connection. */
    std::vector<Json> said(std::string_view type)
    {
        std::vector<Json> result;
        for (const Json &message : webSocket.last().sent) {
            if (message["type"].string() == type) result.push_back(message);
        }
        return result;
    }

    /** `command outcome` or `command reason` of each acknowledgement. */
    Strings acks()
    {
        Strings result;
        for (const Json &ack : said("session.ack")) {
            result.push_back(ack["commandId"].string() + ' ' + ack["rejectionReason"].string(ack["outcome"].string()));
        }
        return result;
    }

    LiveSocket socket{clock.loop, api, webSocket};
    test::FakePlaybackAdapter player;
    std::unique_ptr<PlaybackEndpointClient> endpoint = std::make_unique<PlaybackEndpointClient>(clock.loop);
    std::vector<Connection> listeners;
    Strings failures;
    Strings rejected;
};

} // namespace

// Registering

TEST_CASE("the endpoint registers the device and then itself")
{
    Fixture f;
    CHECK(f.http.last().request.url.path() == "/api/devices");
    CHECK(f.http.last().json() == Json::object({{"deviceId", kTelevision.id}, {"name", "Living room TV"}}));
    CHECK(f.said("session.endpoint").empty());

    f.http.last().answer(200);
    CHECK(f.endpoint->isRegistrationPending());
    CHECK(f.said("session.endpoint") == std::vector{Json::object({
        {"type", "session.endpoint"}, {"deviceId", kTelevision.id}, {"endpointId", "endpoint"},
        {"kind", "tv"}, {"capabilities", Json::array({"song", "video"})}, {"pageId", "page"}})});
    CHECK_FALSE(f.endpoint->isRegistered());

    int registered = 0;
    const Connection listener = f.endpoint->registered.connect([&] { ++registered; });
    f.answerRegistration();
    CHECK(registered == 1);
    CHECK(f.endpoint->isRegistered());
    CHECK_FALSE(f.endpoint->isRegistrationPending());
    CHECK(f.endpoint->endpoint().destinationId == "destination");
    CHECK(f.endpoint->endpoint().capability == "capability-1");
    CHECK(f.endpoint->endpoint().recoveryCredential == "credential");
    CHECK(f.endpoint->revision() == 1);
    CHECK(f.endpoint->ownsIncarnation("incarnation-1"));
    CHECK(f.failures.empty());
}

TEST_CASE("a recovery tab asks for a credential")
{
    Fixture f;
    f.endpoint->setRecoveryTab("tab");
    f.http.last().answer(200);
    CHECK(f.said("session.endpoint").front()["tabId"] == Json("tab"));
    CHECK(f.said("session.endpoint").front()["localRecoveryEligible"] == Json(true));
}

TEST_CASE("a registration without an answer is repeated")
{
    Fixture f;
    f.http.last().answer(200);
    f.clock.advance(14s);
    CHECK(f.asked("/api/devices") == 1);
    f.clock.advance(1s);
    CHECK(f.asked("/api/devices") == 2);
    f.join();
    f.clock.advance(1min);
    CHECK(f.asked("/api/devices") == 2);
}

TEST_CASE("a refused registration")
{
    Fixture f;
    SUBCASE("of the device")
    {
        f.http.last().answer(403, Json::object({{"error", Json::object({{"message", "This device is blocked."}})}}));
        CHECK(f.failures == Strings{"This device is blocked."});
    }
    SUBCASE("of the endpoint")
    {
        f.http.last().answer(200);
        f.webSocket.last().receive(Json::object({{"type", "session.error"}, {"message", "Too many destinations."}}));
        CHECK(f.failures == Strings{"Too many destinations."});
        CHECK_FALSE(f.endpoint->isRegistrationPending());
    }
    f.clock.advance(20s);
    CHECK(f.asked("/api/devices") == 2);
    f.endpoint->stopRegistering();
    f.http.last().fail(HttpError::Unreachable);
    f.clock.advance(1min);
    CHECK(f.asked("/api/devices") == 2);
}

TEST_CASE("a server that does not know this kind of device is asked again at the next connection")
{
    Fixture f;
    const auto refuse = [&f](const char *message) { f.webSocket.last().receive(Json::object({{"type", "session.error"}, {"message", message}})); };
    f.http.last().answer(200);
    refuse("Unsupported playback destination kind.");
    CHECK(f.failures == Strings{"This server is older than this app, so playback cannot move between this device and your other ones. Ask the server's administrator to update it."});

    // Another message of the session on this connection starts nothing either.
    refuse("Playback coordination failed.");
    f.clock.advance(2min);
    CHECK(f.asked("/api/devices") == 1);

    f.webSocket.last().close();
    f.clock.advance(5s);
    f.connect();
    CHECK(f.asked("/api/devices") == 2);
    f.join();
    CHECK(f.endpoint->isRegistered());
}

TEST_CASE("a new connection registers the same endpoint and page again")
{
    Fixture f;
    f.join();
    int closed = 0;
    const Connection listener = f.endpoint->socketClosed.connect([&] { ++closed; });
    f.webSocket.last().close();
    CHECK(closed == 1);
    CHECK_FALSE(f.endpoint->isRegistered());
    // The last registration stays for what has to be said about it.
    CHECK(f.endpoint->endpoint().incarnationId == "incarnation-1");

    f.clock.advance(5s);
    f.connect();
    f.http.last().answer(200);
    CHECK(f.said("session.endpoint").front()["endpointId"] == Json("endpoint"));
    CHECK(f.said("session.endpoint").front()["pageId"] == Json("page"));
    f.answerRegistration(2, 2);
    CHECK(f.endpoint->endpoint().incarnationId == "incarnation-2");
    CHECK(f.endpoint->ownsIncarnation("incarnation-1"));
}

TEST_CASE("a connection that replaces one registers once")
{
    Fixture f;
    // The first request for the device is still on its way when the connection breaks.
    test::FakeHttp::Exchange &first = f.http.last();
    f.webSocket.last().close();
    f.clock.advance(5s);
    f.connect();
    CHECK(f.asked("/api/devices") == 2);
    CHECK(first.cancelled);
    first.answer(200);
    f.http.last().answer(200);
    CHECK(f.said("session.endpoint").size() == 1);
}

// Commands

TEST_CASE("a prepare that fails always names a reason")
{
    Fixture f;
    f.join();
    std::string expected;
    SUBCASE("the player's")
    {
        f.player.refusal = "audio_codec_unsupported";
        expected = "audio_codec_unsupported";
    }
    SUBCASE("one that the server does not know")
    {
        f.player.refusal = "out of tea";
        expected = "unknown";
    }
    SUBCASE("the gate's, before the player hears of it")
    {
        f.endpoint->setPrepareGate([](const PlaybackCommand &, const auto &answer) { answer("destination_busy"); });
        expected = "destination_busy";
    }
    SUBCASE("without a player")
    {
        f.endpoint->setAdapter(nullptr);
        expected = "unknown";
    }
    f.receive(f.snapshot(2, Json::array({f.command("c", "prepare", 2)})));
    CHECK(f.acks() == Strings{"c " + expected});
    CHECK(f.said("session.ack").front()["outcome"] == Json("rejected"));
    CHECK(f.rejected == Strings{"c " + expected});
    CHECK(f.player.calls.size() == (f.player.refusal.empty() ? 0 : 1));
}

TEST_CASE("a gate may take its time")
{
    Fixture f;
    f.join();
    std::function<void(std::string_view)> answer;
    f.endpoint->setPrepareGate([&](const PlaybackCommand &, std::function<void(std::string_view)> decided) { answer = std::move(decided); });
    f.receive(f.snapshot(2, Json::array({f.command("c", "prepare", 2)})));
    CHECK(f.acks().empty());
    SUBCASE("and let the command pass")
    {
        answer("");
        CHECK(f.player.calls == Strings{"prepare"});
        CHECK(f.acks() == Strings{"c prepared"});
    }
    SUBCASE("until the session has moved on")
    {
        f.receive(f.snapshot(3, Json::array({f.command("d", "pause", 3)})));
        answer("");
        CHECK(f.player.calls == Strings{"pause"});
        CHECK(f.acks() == Strings{"d paused"});
    }
    SUBCASE("until the endpoint is gone")
    {
        f.endpoint.reset();
        answer("");
        CHECK(f.player.calls.empty());
    }
}

TEST_CASE("an acknowledgement tells what the player does")
{
    Fixture f;
    f.join();
    std::vector<Json> acknowledged;
    const Connection listener = f.endpoint->commandAcknowledged.connect([&](const std::string &, const Json &ack) { acknowledged.push_back(ack); });
    f.receive(f.snapshot(2, Json::array({f.command("c", "start", 2, Json::object({{"position", 12.5}}))})));
    CHECK(acknowledged == std::vector{Json::object({
        {"type", "session.ack"}, {"commandId", "c"}, {"attemptId", "attempt"}, {"revision", 2},
        {"incarnationId", "incarnation-1"}, {"epoch", 1}, {"outcome", "started"}, {"position", 12.5}, {"volume", 1}})});
    CHECK(f.said("session.ack") == acknowledged);
}

TEST_CASE("the endpoint tells the rate of a book")
{
    Fixture f;
    f.join();
    f.player.state = {.state = "playing", .position = 40, .volume = {}, .rate = 1.5};
    f.receive(f.snapshot(2, Json::array({f.command("c", "rate", 2, Json::object({{"rate", 1.5}}))})));
    CHECK(f.said("session.ack") == std::vector{Json::object({
        {"type", "session.ack"}, {"commandId", "c"}, {"attemptId", "attempt"}, {"revision", 2},
        {"incarnationId", "incarnation-1"}, {"epoch", 1}, {"outcome", "applied"}, {"position", 40}, {"rate", 1.5}})});
    f.clock.advance(10s);
    CHECK(f.said("session.observe").back()["rate"].number() == 1.5);
}

TEST_CASE("a command whose effect did not happen is refused")
{
    Fixture f;
    f.join();
    // The player says yes and stays as it is.
    struct Stubborn final : PlaybackAdapter
    {
        void prepare(const PlaybackCommand &, Done done) override { done(state); }
        void quiesce(Done done) override { done(state); }
        void execute(const PlaybackCommand &, Done done) override { done(state); }
        void stop(Done done) override { done(state); }
        PlaybackObservation observe() override { return state; }
        PlaybackContent content() override { return {}; }
        void dropPreparation() override {}
        void silenceLostPlayback() override {}
        PlaybackObservation state{.state = "unknown", .position = 1, .volume = {}};
    } player;
    f.endpoint->setAdapter(&player);
    Json commands = Json::array();
    for (const char *type : {"quiesce", "start", "load", "advance", "play", "pause", "stop", "volume", "rate", "seek", "queue"}) {
        commands.append(f.command(type, type, 2));
    }
    f.receive(f.snapshot(2, commands));
    CHECK(f.acks() == Strings{"quiesce unknown", "start unknown", "load unknown", "advance unknown", "play unknown", "pause unknown",
                              "stop unknown", "volume unknown", "rate unknown", "seek applied", "queue applied"});
}

TEST_CASE("commands of a session without media")
{
    Fixture f;
    f.join();
    const Json paused = Json::object({{"media", "none"}, {"desiredState", "paused"}, {"position", 7}});
    const Json playing = Json::object({{"media", "none"}, {"desiredState", "playing"}, {"position", 7}});
    const Json commands = Json::array({
        f.command("prepare", "prepare", 2, paused), f.command("start", "start", 2, paused), f.command("play", "start", 2, playing),
        f.command("stop", "stop", 2, playing), f.command("quiesce", "quiesce", 2, playing), f.command("load", "load", 2, paused)});
    SUBCASE("with a player that plays something else")
    {
        f.player.listenerPlays({"a"}, 0, 3);
        f.receive(f.snapshot(2, commands));
        CHECK(f.acks() == Strings{"prepare prepared", "start started", "play unknown", "stop stopped", "quiesce quiesced", "load applied"});
        CHECK(f.player.calls == Strings{"stop", "quiesce", "load"});
    }
    SUBCASE("without a player")
    {
        f.endpoint->setAdapter(nullptr);
        f.receive(f.snapshot(2, commands));
        CHECK(f.acks() == Strings{"prepare prepared", "start started", "play unknown", "stop stopped", "quiesce quiesced", "load unknown"});
        CHECK(f.said("session.ack").front()["position"] == Json(7));
        CHECK(f.said("session.ack")[4]["position"] == Json(7));
    }
}

TEST_CASE("a command runs once however often the server names it")
{
    Fixture f;
    f.join();
    f.player.silent = true;
    f.receive(f.snapshot(2, Json::array({f.command("c", "pause", 2)})));
    CHECK(f.player.calls == Strings{"pause"});

    // The connection breaks before the player is done, and the successor gets the command again.
    f.webSocket.last().close();
    f.clock.advance(5s);
    f.connect();
    f.http.last().answer(200);
    f.answerRegistration(2, 2, Json::array({f.command("c", "pause", 2, {}, 2)}));
    CHECK(f.player.calls == Strings{"pause"});
    CHECK(f.acks().empty());
    f.player.waiting.front()(PlaybackObservation{.state = "paused", .position = 3, .volume = {}});
    REQUIRE(f.said("session.ack").size() == 1);
    CHECK(f.said("session.ack").front()["incarnationId"] == Json("incarnation-2"));

    f.receive(f.snapshot(2, Json::array({f.command("c", "pause", 2, {}, 2)})));
    CHECK(f.player.calls == Strings{"pause"});
    CHECK(f.acks() == Strings{"c paused", "c paused"});
}

TEST_CASE("commands that are not for this registration or this moment are left alone")
{
    Fixture f;
    f.join();
    Json expired = f.command("expired", "pause", 2);
    expired.set("expiresAt", isoTime(f.clock.host.wallNow()));
    Json unclear = f.command("unclear", "pause", 2);
    unclear.member("payload").set("desiredState", "asleep");
    f.receive(f.snapshot(2, Json::array({f.command("other", "pause", 2, {}, 2), f.command("earlier", "pause", 1), expired, unclear, "?"})));
    CHECK(f.player.calls.empty());
    CHECK(f.acks().empty());
}

TEST_CASE("an outcome of an earlier revision is not told")
{
    Fixture f;
    f.join();
    f.player.silent = true;
    f.receive(f.snapshot(2, Json::array({f.command("c", "pause", 2)})));
    SUBCASE("once later commands run")
    {
        f.receive(f.snapshot(3, Json::array({f.command("d", "pause", 3)})));
        f.player.waiting.front()(PlaybackObservation{.state = "paused", .position = 0, .volume = {}});
        CHECK(f.acks().empty());
    }
    SUBCASE("while a snapshot without commands leaves it to run")
    {
        f.receive(f.snapshot(3));
        f.player.waiting.front()(PlaybackObservation{.state = "paused", .position = 0, .volume = {}});
        CHECK(f.acks() == Strings{"c paused"});
    }
    SUBCASE("after the endpoint has gone")
    {
        f.endpoint.reset();
        f.player.waiting.front()(PlaybackObservation{.state = "paused", .position = 0, .volume = {}});
        CHECK(f.acks().empty());
    }
}

// Following the session

TEST_CASE("a snapshot that cannot be read is reported")
{
    Fixture f;
    f.join();
    Json wrong = f.snapshot(5);
    SUBCASE("without a revision") { wrong.remove("revision"); }
    SUBCASE("of another schema") { wrong.set("schemaVersion", 2); }
    SUBCASE("without destinations") { wrong.remove("destinations"); }
    SUBCASE("that is none") { wrong = "none"; }
    f.receive(wrong);
    CHECK(f.failures == Strings{"The server sent an invalid playback snapshot."});
    CHECK(f.endpoint->revision() == 1);
}

TEST_CASE("an older snapshot does not replace a newer one")
{
    Fixture f;
    f.join();
    int changes = 0;
    const Connection listener = f.endpoint->snapshotChanged.connect([&] { ++changes; });
    f.receive(f.snapshot(5));
    f.receive(f.snapshot(4));
    f.endpoint->acceptSnapshot(f.snapshot(5));
    CHECK(f.endpoint->revision() == 5);
    CHECK(changes == 2);
}

TEST_CASE("playback the session no longer names is silenced")
{
    Fixture f;
    f.join();
    f.receive(f.snapshot(2, Json::array(), "incarnation-1"));
    f.player.listenerPlays({"a"}, 0);
    f.receive(f.snapshot(3, Json::array(), "another"));
    CHECK(f.player.calls == Strings{"drop", "stop"});
    // What plays from now on was never the session's.
    f.player.listenerPlays({"a"}, 0);
    f.receive(f.snapshot(4));
    CHECK(f.player.calls.size() == 2);
}

TEST_CASE("a transfer that did not come about silences only what it had started")
{
    Fixture f;
    f.join();
    // On a shared device this is another member's.
    f.player.listenerPlays({"a"}, 0);
    const auto transferring = [&](int revision, Json commands) {
        return f.snapshot(revision, std::move(commands)).set("transfer", Json::object({{"targetIncarnationId", "incarnation-1"}}));
    };
    f.receive(transferring(2, Json::array({f.command("c", "prepare", 2)})));
    SUBCASE("when the destination declined it")
    {
        f.receive(f.snapshot(3));
        CHECK(f.player.calls == Strings{"prepare", "drop"});
        CHECK(f.player.state.state == "playing");
    }
    SUBCASE("when it plays already, and the server gave it up")
    {
        f.receive(transferring(3, Json::array({f.command("d", "start", 3)})));
        f.receive(f.snapshot(4));
        CHECK(f.player.calls == Strings{"prepare", "start", "drop", "stop"});
    }
}

TEST_CASE("an endpoint that has closed holds the player only once it plays again")
{
    Fixture f;
    f.join();
    f.receive(f.snapshot(2, Json::array(), "incarnation-1"));
    f.endpoint->close({}, [](bool) {});
    // The server wrote this before it had the report.
    f.receive(f.snapshot(3, Json::array(), "incarnation-1"));
    f.webSocket.last().close();
    f.clock.advance(5s);
    f.connect();
    f.http.last().answer(200);
    f.answerRegistration(4, 2);
    // On a shared device this is another member's.
    f.player.listenerPlays({"a"}, 0);
    f.receive(f.snapshot(5).set("transfer", Json::object({{"targetIncarnationId", "incarnation-2"}})));
    f.receive(f.snapshot(6));
    CHECK(f.player.calls == Strings{"drop"});
    CHECK(f.player.state.state == "playing");
}

// Reports

TEST_CASE("the endpoint reports what plays at an interval")
{
    Fixture f;
    f.join();
    f.player.state = {.state = "playing", .position = 12, .volume = 0.5};
    f.clock.advance(10s);
    CHECK(f.said("session.observe") == std::vector{Json::object({
        {"type", "session.observe"}, {"incarnationId", "incarnation-1"}, {"expectedRevision", 1}, {"observedState", "playing"},
        {"position", 12}, {"volume", 0.5}})});
    f.endpoint->setObserveInterval(1s);
    f.clock.advance(3s);
    CHECK(f.said("session.observe").size() == 4);
    f.endpoint->handleSocketClosed();
    f.clock.advance(1min);
    CHECK(f.said("session.observe").size() == 4);
}

TEST_CASE("the endpoint says that it is there while a command takes longer")
{
    Fixture f;
    f.join();
    std::function<void(std::string_view)> answer;
    f.endpoint->setPrepareGate([&](const PlaybackCommand &, std::function<void(std::string_view)> decided) { answer = std::move(decided); });
    f.receive(f.snapshot(2, Json::array({f.command("c", "prepare", 2)})));
    SUBCASE("once, after a second")
    {
        f.clock.advance(900ms);
        CHECK(f.said("session.observe").empty());
        f.clock.advance(5s);
        CHECK(f.said("session.observe").size() == 1);
    }
    SUBCASE("and not when it was done before")
    {
        answer("");
        f.clock.advance(5s);
        CHECK(f.said("session.observe").empty());
    }
}

TEST_CASE("the close report")
{
    Fixture f;
    std::optional<bool> done;
    const auto told = [&](bool ok) { done = ok; };
    SUBCASE("carries the last registration and position")
    {
        f.join();
        f.endpoint->close(33.5, told);
        CHECK(f.http.last().request.url.path() == "/api/session/close");
        CHECK(f.http.last().header("X-Baander-Playback-Endpoint") == "capability-1");
        CHECK(f.http.last().json() == Json::object({
            {"incarnationId", "incarnation-1"},
            {"checkpoint", Json::object({{"media", movie()}, {"revision", 1}, {"currentTrackIndex", 2}, {"position", 33.5}})}}));
        f.endpoint->detach();
        CHECK_FALSE(done);
        f.http.last().answer(200);
        CHECK(done == true);
    }
    SUBCASE("names the session's position without one of its own")
    {
        f.join();
        f.endpoint->close(std::nullopt, told);
        CHECK(f.http.last().json()["checkpoint"]["position"] == Json(40));
        f.http.last().answer(409);
        CHECK(done == false);
    }
    SUBCASE("is not sent before a registration")
    {
        const std::size_t asked = f.http.count();
        f.endpoint->close(1, told);
        CHECK_FALSE(done);
        f.clock.settle();
        CHECK(done == false);
        CHECK(f.http.count() == asked);
    }
}

TEST_CASE("an acknowledgement the server had no time for is told again")
{
    Fixture f;
    f.join();
    f.receive(f.snapshot(2, Json::array({f.command("c", "pause", 2)})));
    REQUIRE(f.acks() == Strings{"c paused"});
    const std::size_t observed = f.said("session.observe").size();

    const Json tooBusy = Json::object({{"type", "error"}, {"reason", "rate_limited"}, {"message", "Too many messages are waiting"}});
    f.webSocket.last().receive(tooBusy);
    f.webSocket.last().receive(tooBusy);
    CHECK(f.said("session.observe").size() == observed);
    f.clock.advance(1s);
    CHECK(f.said("session.observe").size() == observed + 1);
    f.receive(f.snapshot(2, Json::array({f.command("c", "pause", 2)})));
    CHECK(f.acks() == Strings{"c paused", "c paused"});
    CHECK(f.player.calls == Strings{"pause"});
}

TEST_CASE("a stop the server had no time for is reported")
{
    Fixture f;
    f.join();
    const std::string id = f.endpoint->sendControlStop();
    std::vector<std::string> refused;
    f.listeners.push_back(f.endpoint->controlRefused.connect([&refused](const std::string &request) { refused.push_back(request); }));
    f.webSocket.last().receive(Json::object({{"type", "error"}, {"reason", "rate_limited"}, {"message", "Too many messages are waiting"}, {"requestId", id}}));
    CHECK(refused == std::vector{id});
}

TEST_CASE("a stop asked over the socket")
{
    Fixture f;
    CHECK(f.endpoint->sendControlStop().empty());
    f.join();
    const std::string id = f.endpoint->sendControlStop();
    CHECK(f.said("session.control") == std::vector{Json::object({
        {"type", "session.control"}, {"requestId", id}, {"expectedRevision", 1}, {"action", "stop"},
        {"incarnationId", "incarnation-1"}})});

    std::vector<std::string> refused;
    f.listeners.push_back(f.endpoint->controlRefused.connect([&refused](const std::string &request) { refused.push_back(request); }));
    f.webSocket.last().receive(Json::object({{"type", "session.error"}, {"message", "Playback revision conflict."}, {"requestId", id}}));
    CHECK(refused == std::vector{id});
    CHECK(f.failures.empty());
    CHECK(f.endpoint->isRegistered());
}

TEST_CASE("a listener may detach or destroy the endpoint")
{
    for (const bool destroys : {true, false}) {
        CAPTURE(destroys);
        Fixture f;
        f.http.last().answer(200);
        const auto end = [&] {
            if (destroys) f.endpoint.reset();
            else f.endpoint->detach();
        };
        SUBCASE("when the snapshot changes") { f.listeners.push_back(f.endpoint->snapshotChanged.connect(end)); }
        SUBCASE("when it is registered") { f.listeners.push_back(f.endpoint->registered.connect(end)); }
        SUBCASE("when a command is refused")
        {
            f.player.refusal = "unknown";
            f.listeners.push_back(f.endpoint->commandRejected.connect([&](const std::string &, const std::string &) { end(); }));
        }
        SUBCASE("when a command is acknowledged")
        {
            f.listeners.push_back(f.endpoint->commandAcknowledged.connect([&](const std::string &, const Json &) { end(); }));
        }
        f.answerRegistration(1, 1, Json::array({f.command("c", "pause", 1), f.command("d", "pause", 1)}));
        CHECK(f.player.calls.size() <= 1);
        CHECK(f.acks().size() <= 1);
        if (destroys) continue;
        CHECK_FALSE(f.endpoint->isRegistered());
        CHECK(f.endpoint->snapshot().isNull());
    }
}
