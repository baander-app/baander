#include "baander/client/playback/session_client.h"
#include "support/fake_keys.h"
#include "support/fake_playback_adapter.h"
#include "support/fake_playback_server.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"
#include "support/print.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <iterator>
#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::FakePlaybackServer;

namespace {

using Action = PlaybackIntent::Action;
using Strings = std::vector<std::string>;

constexpr const char *kDevice = "618f6691-9cdc-42b9-952a-ade227b8b697";
constexpr const char *kAccount = "https://music.baander.app user_anna0000000000001";
constexpr const char *kRecord = "playback-recovery/215c30382d99df479e4b34c7dc2c62942f7093c3780fef112e279e6991ae041c.json";

/** The server, the clock and what the device under test has stored. */
struct World
{
    test::ManualLoop clock;
    FakePlaybackServer server{clock.loop};
    test::FakeStorage storage;
    bool locked = false;

    template<class Condition>
    bool until(Condition holds)
    {
        return clock.advanceUntil(std::move(holds));
    }
};

struct ProcessLock final : InstallationLock
{
    explicit ProcessLock(bool &locked) : locked_(locked) {}
    ~ProcessLock() override
    {
        if (held_) locked_ = false;
    }
    bool hold() override { return held_ = !std::exchange(locked_, true); }

private:
    bool &locked_;
    bool held_ = false;
};

struct Mirror
{
    int index = 0;
    bool playing = false;
    Strings titles;

    friend bool operator==(const Mirror &, const Mirror &) = default;
};

/** One run of the app on the device whose entries are in the world's storage. */
struct Program
{
    explicit Program(World &in, PlaybackSessionTimings timings = {}, std::string kind = "browser")
        : world(in)
        , lock(in.locked)
        , store(in.clock.loop, in.storage, log, lock, kDevice)
    {
        api.setServer(*Url::parse("https://music.baander.app"));
        api.setKey(std::make_shared<test::FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
        songs.setApiClient(&api);
        const PlaybackDevice device{.id = kDevice,
                                    .name = "Study",
                                    .kind = std::move(kind),
                                    .capabilities = {"song", "video", "spoken", "volume"},
                                    .pageId = in.clock.loop.uuid()};
        session = std::make_unique<PlaybackSessionClient>(in.clock.loop, log, authority, player, songs, store, device, timings);
        player.changed = [this] {
            if (session) session->localPlaybackChanged();
        };
        listeners.push_back(session->failed.connect([this](const std::string &message) { failures.push_back(message); }));
        listeners.push_back(session->mirrorRequested.connect([this](const Json::Array &tracks, int index, bool playing) {
            Mirror mirror{.index = index, .playing = playing, .titles = {}};
            for (const Json &track : tracks) mirror.titles.push_back(track["title"].string());
            mirrors.push_back(std::move(mirror));
        }));
        listeners.push_back(session->mirrorEnded.connect([this](bool keep) { mirrorEnds.push_back(keep); }));
        listeners.push_back(session->releaseRequested.connect([this] {
            ++releases;
            player.stop([](const PlaybackOutcome &) {});
        }));
        listeners.push_back(session->playRequested.connect([this](const PlaybackIntent &intent) { played.push_back(intent); }));
    }

    void start()
    {
        socket.start();
        session->attach(api, kAccount, socket);
    }

    /** Joins and waits until the server knows this device. */
    bool join()
    {
        start();
        return until([this] { return session->isConnected(); });
    }

    template<class Condition>
    bool until(Condition holds)
    {
        return world.until(std::move(holds));
    }
    bool untilRemote() { return until([this] { return session->isRemote(); }); }
    /** Until the session knows what plays here and waits for nothing. */
    bool untilPublished()
    {
        return until([this] { return world.server.clientIsActive() && world.server.commands.empty() && !session->isBusy(); });
    }

    std::string incarnationOf(std::string_view name) const
    {
        for (const PlaybackDestination &destination : session->destinations()) {
            if (destination.name == name) return destination.incarnationId;
        }
        return {};
    }

    bool offer(Action action, double value = 0) { return authority.offer({.action = action, .value = value}); }

    World &world;
    ProcessLock lock;
    test::FakeLog log;
    ApiClient api{world.clock.loop, world.server};
    LiveSocket socket{world.clock.loop, api, world.server};
    PlaybackAuthority authority;
    SongLookup songs{world.clock.loop};
    test::FakePlaybackAdapter player;
    RecoveryStore store;
    std::unique_ptr<PlaybackSessionClient> session;
    std::vector<Connection> listeners;
    Strings failures;
    std::vector<Mirror> mirrors;
    std::vector<bool> mirrorEnds;
    std::vector<PlaybackIntent> played;
    int releases = 0;
};

Json::Array tracks(const Strings &ids)
{
    Json::Array result;
    for (const std::string &id : ids) result.push_back(Json::object({{"publicId", id}, {"title", "Title " + id}}));
    return result;
}

PlaybackIntent album(const Strings &ids, int index = 0)
{
    return {.action = Action::Load, .media = FakePlaybackServer::song(ids.at(static_cast<std::size_t>(index))), .tracks = tracks(ids), .index = index};
}

PlaybackIntent film(double position = 0)
{
    const Json viewing = Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}});
    return {.action = Action::Load, .media = Json::object({{"kind", "video"}, {"publicId", "video-1"}, {"viewing", viewing}}), .value = position};
}

/** Refuses requests to this path. */
auto refusing(std::string path, int status, std::string message)
{
    return [=](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        if (request.path != path) return std::nullopt;
        return FakePlaybackServer::refusal(status, message);
    };
}

} // namespace

// What plays here

TEST_CASE("playback here becomes the session's")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a", "b"}, 1, 12);

    REQUIRE(program.untilPublished());
    CHECK(world.server.media == FakePlaybackServer::song("b"));
    CHECK(world.server.queue == Json::array({"a", "b"}));
    CHECK(world.server.index == 1);
    CHECK(world.server.position == 12);
    CHECK(world.server.desired == "playing");
    // Publishing states what already happens; the player was asked nothing.
    CHECK(program.player.calls.empty());
    CHECK_FALSE(program.session->isRemote());

    program.player.listenerSets("paused");
    CHECK(program.until([&] { return world.server.desired == "paused"; }));
    CHECK(program.player.calls.empty());
    CHECK(program.failures.empty());
}

TEST_CASE("stopped playback here releases the session")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.untilPublished());

    program.player.listenerSets("stopped");
    CHECK(program.until([&] { return world.server.active.empty(); }));
    CHECK(world.server.media == FakePlaybackServer::song("a"));
    CHECK(world.server.queue == Json::array({"a"}));
}

TEST_CASE("changes of the queue and of the track here are published")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a", "b"}, 0, 5);
    REQUIRE(program.untilPublished());

    program.player.held.queue.push_back("c");
    program.player.changed();
    CHECK(program.until([&] { return world.server.queue.size() == 3 && world.server.commands.empty(); }));
    program.player.listenerPlays({"a", "b", "c"}, 2, 0);
    CHECK(program.until([&] { return world.server.index == 2 && world.server.commands.empty(); }));
    CHECK(world.server.actions() == Strings{"load", "queue", "load"});
    CHECK(program.player.calls.empty());
    CHECK(program.failures.empty());
}

TEST_CASE("a refused publication is not repeated at once and shown to nobody")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    world.server.intercept = refusing("/api/session/control", 422, "No.");
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.until([&] { return world.server.actions().size() == 1; }));
    program.player.changed();
    world.clock.advance(20s);
    CHECK(world.server.actions().size() == 1);
    CHECK(program.failures.empty());
    CHECK(program.log.lines == Strings{"Playback here could not be published: No."});

    // Another track is another publication, and the same one is tried again after a while.
    program.player.listenerPlays({"b"}, 0);
    world.clock.advance(1s);
    CHECK(world.server.actions().size() == 2);
    world.clock.advance(30s);
    program.player.changed();
    world.clock.advance(1s);
    CHECK(world.server.actions().size() == 3);
}

TEST_CASE("changed subtitles of a video here are published")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    Json video = Json::object({{"kind", "video"}, {"publicId", "video-1"}});
    program.player.held = {.media = video, .queue = {}, .index = 0, .loaded = true, .busy = true};
    program.player.listenerSets("playing");
    REQUIRE(program.untilPublished());

    program.player.held.media.set("selectedSubtitleKey", "external:1");
    program.player.changed();
    CHECK(program.until([&] { return world.server.media["selectedSubtitleKey"].string() == "external:1"; }));
    CHECK(world.server.actions() == Strings{"load", "subtitle"});
    CHECK(world.server.bodies("/api/session/control").back()["persistSubtitlePreference"] == Json(false));
}

TEST_CASE("a jump of the position is reported at once and playing on is not")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.untilPublished());
    program.session->localPositionChanged();
    world.clock.settle();
    const std::size_t reports = world.server.said("session.observe").size();

    world.clock.advance(2s);
    program.player.state.position = 7;
    program.session->localPositionChanged();
    world.clock.settle();
    CHECK(world.server.said("session.observe").size() == reports);

    program.player.state.position = 60;
    program.session->localPositionChanged();
    world.clock.settle();
    REQUIRE(world.server.said("session.observe").size() == reports + 1);
    CHECK(world.server.said("session.observe").back()["position"] == Json(60));
}

TEST_CASE("a book that plays at a rate of its own reports only jumps")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 100);
    program.player.state.rate = 2;
    REQUIRE(program.untilPublished());
    program.session->localPositionChanged();
    world.clock.settle();
    const std::size_t reports = world.server.said("session.observe").size();
    const auto playOn = [&](int seconds) {
        for (int second = 0; second < seconds; ++second) {
            world.clock.advance(1s);
            program.player.state.position += *program.player.state.rate;
            program.session->localPositionChanged();
            world.clock.settle();
        }
    };

    // All of this lies between two of the regular reports.
    playOn(3);
    CHECK(world.server.said("session.observe").size() == reports);

    program.player.state.rate = 3;
    playOn(3);
    program.player.state.rate = 0.5;
    playOn(3);
    CHECK(world.server.said("session.observe").size() == reports);

    program.player.state.position += 60;
    program.session->localPositionChanged();
    world.clock.settle();
    CHECK(world.server.said("session.observe").size() == reports + 1);
}

// Moving playback

TEST_CASE("a transfer stops playback here only once the destination is ready")
{
    World world;
    Program program(world);
    world.server.addDevice("Kitchen").silent = true;
    REQUIRE(program.join());
    program.player.listenerPlays({"a", "b"}, 0, 30);
    REQUIRE(program.untilPublished());

    int ownerChanges = 0;
    const Connection owners = program.authority.ownerChanged.connect([&] { ++ownerChanges; });
    program.session->transferTo(program.incarnationOf("Kitchen"));
    REQUIRE(program.until([&] { return world.server.hasCommandFor("Kitchen", "prepare"); }));
    CHECK(program.session->transferState() == "preparing");
    CHECK(program.player.state.state == "playing");
    CHECK(program.session->isBusy());

    world.server.answerFor("Kitchen");
    REQUIRE(program.until([&] { return world.server.hasCommandFor("Kitchen", "start"); }));
    CHECK(program.player.state.state == "paused");
    CHECK(program.player.calls == Strings{"quiesce"});

    // Only the destination's own confirmation ends playback here.
    world.server.answerFor("Kitchen");
    REQUIRE(program.untilRemote());
    CHECK(program.player.state.state == "stopped");
    CHECK(program.releases == 1);
    CHECK(program.session->activeName() == "Kitchen");
    CHECK(program.authority.owner() == PlaybackOwner::Remote);
    CHECK(ownerChanges == 1);
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(program.failures.empty());
}

TEST_CASE("a refused transfer leaves playback here as it was")
{
    World world;
    Program program(world);
    world.server.addDevice("TV", "tv").silent = true;
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 30);
    REQUIRE(program.untilPublished());

    program.session->transferTo(program.incarnationOf("TV"));
    REQUIRE(program.until([&] { return world.server.hasCommandFor("TV", "prepare"); }));
    std::string expected;
    SUBCASE("by a person there")
    {
        world.server.answerFor("TV", false, "declined_at_destination");
        expected = "The destination declined.";
    }
    SUBCASE("for what it plays")
    {
        world.server.answerFor("TV", false, "destination_busy");
        expected = "The destination is busy.";
    }
    SUBCASE("for the media")
    {
        world.server.answerFor("TV", false, "media_unavailable");
        expected = "The destination cannot reach this title.";
    }
    CHECK(program.until([&] { return !program.failures.empty(); }));
    CHECK(program.failures == Strings{expected});
    CHECK(program.session->message() == expected);
    CHECK(program.player.state.state == "playing");
    CHECK(program.player.calls.empty());
    CHECK(world.server.clientIsActive());
}

TEST_CASE("an uncertain transfer")
{
    World world;
    Program program(world);
    world.server.addDevice("Kitchen").silent = true;
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 30);
    REQUIRE(program.untilPublished());
    program.session->transferTo(program.incarnationOf("Kitchen"));
    REQUIRE(program.until([&] { return world.server.hasCommandFor("Kitchen", "prepare"); }));
    world.server.answerFor("Kitchen");
    REQUIRE(program.until([&] { return world.server.hasCommandFor("Kitchen", "start"); }));
    world.server.makeUncertain();
    REQUIRE(program.until([&] { return !program.failures.empty(); }));
    CHECK(program.session->transferState() == "uncertain");

    SUBCASE("offers to ask the destination and to play here anyway")
    {
        CHECK_FALSE(program.session->isOverridable());
        // Playing here now could mean two devices playing, so the listener is asked first.
        CHECK(program.offer(Action::Play));
        CHECK(program.player.state.state == "paused");
        CHECK(program.failures.size() == 2);

        program.session->checkDestination();
        REQUIRE(program.until([&] { return world.server.hasCommandFor("Kitchen", "stop"); }));
        world.server.makeUncertain();
        world.server.setAvailable("Kitchen", false);
        REQUIRE(program.until([&] { return program.session->isOverridable(); }));
        CHECK(program.session->transferTargetGone());

        program.session->playHereAnyway();
        // It starts the Play that was refused.
        REQUIRE(program.until([&] { return world.server.clientIsActive() && program.player.calls.back() == "start"; }));
        CHECK(program.player.state == PlaybackObservation{.state = "playing", .position = 30, .volume = 1.0});
        CHECK(program.authority.owner() == PlaybackOwner::Local);
        for (const FakePlaybackServer::Request &request : world.server.requests) {
            if (request.path == "/api/session/override") CHECK(request.capability == world.server.client()->capability);
        }
        CHECK(world.server.bodies("/api/session/override").size() == 1);
    }
    SUBCASE("ends with the destination's own stop")
    {
        program.session->checkDestination();
        REQUIRE(program.until([&] { return world.server.hasCommandFor("Kitchen", "stop"); }));
        world.server.answerFor("Kitchen");
        CHECK(program.until([&] { return program.session->transferState().empty(); }));
        CHECK(program.authority.owner() == PlaybackOwner::Local);
        CHECK_FALSE(program.offer(Action::Play));
    }
}

TEST_CASE("playback the session does not know is published before it moves")
{
    World world;
    world.server.addDevice("Kitchen");
    Program program(world);
    REQUIRE(program.join());
    program.player.held = {.media = FakePlaybackServer::song("b"), .queue = {"a", "b"}, .index = 1, .loaded = true, .busy = true};
    program.player.state = {.state = "paused", .position = 44, .volume = 1.0};
    program.player.changed();
    world.clock.advance(1s);
    CHECK(world.server.active.empty());

    program.session->transferTo(program.incarnationOf("Kitchen"));
    CHECK(program.until([&] { return world.server.active == world.server.device("Kitchen").incarnationId; }));
    CHECK(world.server.media == FakePlaybackServer::song("b"));
    CHECK(world.server.position == 44);
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(program.failures.empty());
}

TEST_CASE("an incoming transfer starts the player at its queue and position")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a", "b", "c"}, 2, 95);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    world.server.beginTransfer(world.server.client()->incarnationId);
    REQUIRE(program.until([&] { return world.server.clientIsActive(); }));
    CHECK(program.player.calls == Strings{"prepare", "start"});
    CHECK(program.player.held.queue == Strings{"a", "b", "c"});
    CHECK(program.player.held.index == 2);
    CHECK(program.player.state == PlaybackObservation{.state = "playing", .position = 95, .volume = 1.0});
    CHECK_FALSE(program.session->isRemote());
    CHECK(program.authority.owner() == PlaybackOwner::Local);
    // The queue that came along is this device's own now.
    CHECK(program.mirrorEnds == std::vector<bool>{true});
    // Nothing is sent back about playback the session itself started here.
    world.clock.advance(5s);
    CHECK(world.server.actions().empty());
}

TEST_CASE("playback comes back from another device")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    program.session->playHere();
    REQUIRE(program.until([&] { return world.server.clientIsActive(); }));
    CHECK(program.player.state.position == 40);
    CHECK(world.server.device("Kitchen").observed == "paused");
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(program.failures.empty());
}

TEST_CASE("playback that ends elsewhere gives this device's queue back")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    world.server.active.clear();
    ++world.server.revision;
    world.server.push();
    CHECK(program.until([&] { return !program.session->isRemote(); }));
    CHECK(program.mirrorEnds == std::vector<bool>{false});
    CHECK(program.authority.owner() == PlaybackOwner::Local);
    CHECK(program.session->isResumable());
}

TEST_CASE("another device that takes the session silences playback here")
{
    World world;
    world.server.addDevice("Kitchen");
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.untilPublished());

    world.server.playOn("Kitchen", {"z"}, 0, 0);
    CHECK(program.untilRemote());
    CHECK(program.player.state.state == "stopped");
}

TEST_CASE("playback started without the server stays here")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"z"}, 0, 0);
    Program program(world);
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.join());

    world.clock.advance(5s);
    CHECK(program.player.state.state == "playing");
    CHECK_FALSE(program.session->isRemote());
    CHECK(program.authority.owner() == PlaybackOwner::Local);
    CHECK(world.server.device("Kitchen").observed == "playing");
    program.session->transferTo(program.incarnationOf("Kitchen"));
    CHECK(program.failures == Strings{"Another device is playing too. Stop playback on one of them first."});
}

// Starting a title on a device

TEST_CASE("a film started on another device is never loaded here")
{
    World world;
    world.server.addDevice("TV", "tv");
    Program program(world, {}, "mobile");
    REQUIRE(program.join());
    SUBCASE("while nothing plays") {}
    SUBCASE("while this device plays music")
    {
        program.player.listenerPlays({"a"}, 0, 5);
        REQUIRE(program.untilPublished());
    }
    SUBCASE("while this device plays what the session has no part in")
    {
        program.player.held = {.busy = true};
        program.player.listenerSets("playing");
    }
    SUBCASE("while a third device plays")
    {
        world.server.addDevice("Kitchen");
        world.server.playOn("Kitchen", {"a"}, 0, 5);
        REQUIRE(program.untilRemote());
    }
    SUBCASE("while the television plays already")
    {
        world.server.playOn("TV", {"a"}, 0, 5);
        REQUIRE(program.untilRemote());
    }
    program.session->startOn(program.incarnationOf("TV"), film(600));
    CHECK(program.session->isBusy());

    REQUIRE(program.until([&] { return program.session->activeName() == "TV" && program.session->remoteKind() == "video" && !program.session->isBusy(); }));
    CHECK(world.server.media == film().media);
    CHECK(world.server.device("TV").observed == "playing");
    CHECK(program.session->position() == doctest::Approx(600));
    CHECK(std::ranges::none_of(program.player.calls, [](const std::string &call) { return call == "prepare" || call == "start" || call == "load"; }));
    CHECK(program.player.state.state == "stopped");
    for (const FakePlaybackServer::Endpoint &endpoint : world.server.endpoints) {
        if (endpoint.name != "TV") CHECK(endpoint.observed != "playing");
    }
    CHECK(program.failures.empty());

    CHECK(program.offer(Action::Pause));
    CHECK(program.until([&] { return world.server.device("TV").observed == "paused"; }));
}

TEST_CASE("a refused start leaves what plays as it was")
{
    World world;
    world.server.addDevice("TV", "tv").silent = true;
    Program program(world, {}, "mobile");
    REQUIRE(program.join());
    std::string playing = "TV";
    SUBCASE("on the television itself")
    {
        world.server.playOn("TV", {"a", "b"}, 1, 5);
        REQUIRE(program.untilRemote());
    }
    SUBCASE("on this device")
    {
        program.player.listenerPlays({"a", "b"}, 1, 5);
        REQUIRE(program.untilPublished());
        playing = "Study";
    }
    program.session->startOn(program.incarnationOf("TV"), film());
    REQUIRE(program.until([&] { return world.server.hasCommandFor("TV", "prepare"); }));
    world.server.answerFor("TV", false, "declined_at_destination");

    CHECK(program.until([&] { return !program.failures.empty(); }));
    CHECK(program.failures == Strings{"The destination declined."});
    CHECK(program.session->message() == "The destination declined.");
    CHECK(world.server.media == FakePlaybackServer::song("b"));
    CHECK(world.server.observed == "playing");
    CHECK((playing == "TV" ? program.session->activeName() == "TV" : world.server.clientIsActive()));
    CHECK(program.player.calls.empty());
}

TEST_CASE("a title is not started beside a device that may still be playing")
{
    World world;
    world.server.addDevice("TV", "tv");
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 5);
    Program program(world, {}, "mobile");
    REQUIRE(program.join());
    world.server.setAvailable("Kitchen", false);
    REQUIRE(program.until([&] { return program.session->isUnconfirmed(); }));
    program.session->startOn(program.incarnationOf("TV"), film());
    REQUIRE(program.failures.size() == 1);
    CHECK(program.failures.front().starts_with("Kitchen does not answer"));
    CHECK(world.server.bodies("/api/session/transfer").empty());
}

TEST_CASE("what is chosen on a phone plays there at once unless another device is playing")
{
    World world;
    world.server.addDevice("Desktop");
    std::string kind = "mobile";
    std::string state = "paused";
    bool here = false;
    PlaybackIntent chosen = album({"c", "d"}, 1);
    SUBCASE("beside one that is paused") { here = true; }
    SUBCASE("beside one that has stopped")
    {
        state = "stopped";
        here = true;
    }
    SUBCASE("beside one that plays") { state = "playing"; }
    SUBCASE("while a desktop app leaves it to one that is paused") { kind = "browser"; }
    SUBCASE("while the song after a removed one stays with the queue") { chosen.keepState = true; }
    SUBCASE("while a cleared queue comes back where it was") { chosen.comesBack = true; }
    world.server.playOn("Desktop", {"a", "b"}, 0, 5, state);
    Program program(world, {}, kind);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    CHECK(program.authority.offer(chosen) == !here);
    if (here) {
        program.player.listenerPlays({"c", "d"}, 1);
        CHECK_FALSE(program.session->isRemote());
        // The queue that the listener chose is this device's own.
        CHECK(program.mirrorEnds == std::vector<bool>{true});
    }
    REQUIRE(program.until([&] { return world.server.media == FakePlaybackServer::song("d") && !program.session->isBusy(); }));
    CHECK(world.server.index == 1);
    CHECK(program.session->activeName() == (here ? "" : "Desktop"));
    CHECK(program.player.calls.empty());
    CHECK(program.failures.empty());
    if (!here) return;

    REQUIRE(program.untilPublished());
    CHECK(world.server.queue == Json::array({"c", "d"}));
    CHECK(world.server.desired == "playing");
    CHECK(world.server.actions().empty());
    program.session->transferTo(program.incarnationOf("Desktop"));
    CHECK(program.until([&] { return program.session->activeName() == "Desktop" && world.server.device("Desktop").observed == "playing"; }));
    CHECK(world.server.media == FakePlaybackServer::song("d"));
    CHECK(program.player.state.state == "stopped");
}

TEST_CASE("playback of a phone beside a device that is not playing")
{
    World world;
    world.server.addDevice("Desktop");
    world.server.playOn("Desktop", {"a"}, 0, 5, "paused");
    Program program(world, {}, "mobile");
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    SUBCASE("moves as soon as it has begun")
    {
        CHECK_FALSE(program.authority.offer(album({"c"})));
        program.player.listenerPlays({"c"}, 0, 7);
        program.session->transferTo(program.incarnationOf("Desktop"));
        CHECK(program.until([&] { return program.session->activeName() == "Desktop" && world.server.device("Desktop").observed == "playing"; }));
        CHECK(world.server.media == FakePlaybackServer::song("c"));
        CHECK(world.server.position == 7);
        CHECK(program.player.calls == Strings{"quiesce", "stop", "drop"});
        CHECK(program.failures.empty());
    }
    SUBCASE("moves while the session still hears of it")
    {
        world.server.addDevice("TV", "tv");
        world.server.device("Desktop").silent = true;
        world.clock.settle();
        CHECK_FALSE(program.authority.offer(album({"c"})));
        program.player.listenerPlays({"c"}, 0);
        REQUIRE(program.until([&] { return world.server.hasCommandFor("Desktop", "quiesce"); }));
        SUBCASE("as it is") { program.session->transferTo(program.incarnationOf("TV")); }
        SUBCASE("for another title") { program.session->startOn(program.incarnationOf("TV"), album({"d"})); }
        world.server.answerFor("Desktop");
        CHECK(program.until([&] { return program.session->activeName() == "TV" && world.server.device("TV").observed == "playing"; }));
        CHECK(program.player.calls == Strings{"quiesce", "stop", "drop"});
        CHECK(program.failures.empty());
    }
    SUBCASE("goes on when that device does not answer")
    {
        world.server.device("Desktop").silent = true;
        CHECK_FALSE(program.authority.offer(album({"c"})));
        program.player.listenerPlays({"c"}, 0);
        REQUIRE(program.until([&] { return world.server.hasCommandFor("Desktop", "quiesce"); }));
        world.server.answerFor("Desktop", false);
        REQUIRE(program.until([&] { return world.server.transfer.empty(); }));
        world.clock.advance(5s);
        CHECK(program.player.state.state == "playing");
        CHECK(program.player.calls == Strings{"drop"});
        CHECK_FALSE(program.session->isRemote());
        // Nobody asked for the publication, so nobody hears of it.
        CHECK(program.failures.empty());
        CHECK(world.server.media == FakePlaybackServer::song("a"));
    }
    SUBCASE("begins without a connection and is published with the next one")
    {
        world.server.dropSockets();
        world.clock.settle();
        REQUIRE_FALSE(program.session->isConnected());
        CHECK_FALSE(program.authority.offer(album({"c"})));
        program.player.listenerPlays({"c"}, 0);
        CHECK(program.until([&] { return world.server.clientIsActive() && world.server.media == FakePlaybackServer::song("c"); }));
        CHECK(program.player.state.state == "playing");
    }
    SUBCASE("does not take the session from one that has begun to play meanwhile")
    {
        world.server.dropSockets();
        world.clock.settle();
        CHECK_FALSE(program.authority.offer(album({"c"})));
        program.player.listenerPlays({"c"}, 0);
        world.server.playOn("Desktop", {"a"}, 0, 5);
        REQUIRE(program.until([&] { return program.session->isConnected(); }));
        world.clock.advance(5s);
        CHECK(world.server.device("Desktop").observed == "playing");
        CHECK(world.server.media == FakePlaybackServer::song("a"));
        CHECK(program.player.state.state == "playing");
    }
    SUBCASE("does not take the session from one that begins to play in that moment")
    {
        // The other device's play reaches the server just before the phone's request, which is refused for its revision.
        world.server.intercept = [&, begun = false](const FakePlaybackServer::Request &request) mutable -> std::optional<FakePlaybackServer::Reply> {
            if (request.path == "/api/session/transfer" && !std::exchange(begun, true)) world.server.playOn("Desktop", {"a"}, 0, 5);
            return std::nullopt;
        };
        CHECK_FALSE(program.authority.offer(album({"c"})));
        program.player.listenerPlays({"c"}, 0);
        bool moves = false;
        SUBCASE("for what it plays") {}
        SUBCASE("to move on from there")
        {
            world.server.addDevice("TV", "tv");
            world.clock.settle();
            program.session->transferTo(program.incarnationOf("TV"));
            moves = true;
        }
        world.clock.advance(5s);
        CHECK(world.server.bodies("/api/session/transfer").size() == 1);
        CHECK(world.server.device("Desktop").observed == "playing");
        CHECK(world.server.media == FakePlaybackServer::song("a"));
        CHECK(program.player.state.state == "playing");
        CHECK(program.failures == (moves ? Strings{"Another device is playing too. Stop playback on one of them first."} : Strings{}));
    }
}

namespace {

/** The other device's play reaches the server just before this device's request to `path`, which is refused for its revision. */
void beginTogether(const std::string &kind, const std::string &path)
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.addDevice("TV", "tv");
    Program program(world, {}, kind);
    REQUIRE(program.join());
    world.server.intercept = [&, begun = false](const FakePlaybackServer::Request &request) mutable -> std::optional<FakePlaybackServer::Reply> {
        if (request.path == path && !std::exchange(begun, true)) world.server.playOn("Kitchen", {"z"}, 0, 5);
        return std::nullopt;
    };
    bool moves = false;
    program.player.listenerPlays({"c"}, 0);
    SUBCASE("for what it plays") {}
    SUBCASE("to move on from there")
    {
        program.session->transferTo(program.incarnationOf("TV"));
        moves = true;
    }
    world.clock.advance(5s);
    CHECK(world.server.active == world.server.device("Kitchen").incarnationId);
    CHECK(world.server.device("Kitchen").observed == "playing");
    CHECK(world.server.media == FakePlaybackServer::song("z"));
    CHECK(world.server.bodies("/api/session/control").size() == 1);
    CHECK(world.server.bodies("/api/session/transfer").size() == (path == "/api/session/transfer" ? 1 : 0));
    CHECK(program.player.state.state == "playing");
    CHECK(program.player.held.media == FakePlaybackServer::song("c"));
    CHECK(program.failures == (moves ? Strings{"Another device is playing too. Stop playback on one of them first."} : Strings{}));
}

} // namespace

TEST_CASE("playback that begins here leaves a device alone that begins in the same moment")
{
    SUBCASE("before the session of a computer has the title") { beginTogether("browser", "/api/session/control"); }
    SUBCASE("before a computer has the session") { beginTogether("browser", "/api/session/transfer"); }
    SUBCASE("before the session of a phone has the title") { beginTogether("mobile", "/api/session/control"); }
    SUBCASE("before a phone has the session") { beginTogether("mobile", "/api/session/transfer"); }
}

TEST_CASE("a pause here does not reach a device that has taken the session in the same moment")
{
    World world;
    world.server.addDevice("Kitchen");
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.untilPublished());
    world.server.intercept = [&, begun = false](const FakePlaybackServer::Request &request) mutable -> std::optional<FakePlaybackServer::Reply> {
        if (request.path == "/api/session/control" && !std::exchange(begun, true)) world.server.playOn("Kitchen", {"z"}, 0, 5);
        return std::nullopt;
    };
    program.player.listenerSets("paused");
    world.clock.advance(5s);
    CHECK(world.server.bodies("/api/session/control").back()["action"] == Json("pause"));
    CHECK(world.server.device("Kitchen").observed == "playing");
    CHECK(world.server.active == world.server.device("Kitchen").incarnationId);
}

TEST_CASE("a title named for this device while another one plays")
{
    World world;
    world.server.addDevice("Kitchen");
    PlaybackIntent chosen = album({"c"});
    bool keeps = true;
    SUBCASE("is music, whose queue stays when a film played there")
    {
        world.server.playOn("Kitchen", {"video-9"}, 0, 5);
        world.server.queue = Json::array();
        world.server.media = Json::object({{"kind", "video"}, {"publicId", "video-9"}});
    }
    SUBCASE("is a film, which brings back the earlier queue")
    {
        world.server.playOn("Kitchen", {"a"}, 0, 5);
        chosen = film();
        keeps = false;
    }
    Program program(world, {}, "mobile");
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    program.session->startHere([&] { CHECK(program.authority.offer(chosen)); });
    REQUIRE(program.until([&] { return world.server.clientIsActive(); }));
    CHECK(world.server.device("Kitchen").observed == "paused");
    CHECK(program.player.held.media == chosen.media);
    CHECK(program.mirrorEnds == std::vector<bool>{keeps});
}

TEST_CASE("a title that does not start on this device leaves the other device's queue shown")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a", "b"}, 0, 5);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.until([&] { return program.mirrors.size() == 1; }));
    program.player.refusal = "media_unavailable";
    program.session->startHere([&] { CHECK(program.authority.offer(album({"c"}))); });
    CHECK(program.until([&] { return !program.failures.empty(); }));
    CHECK(program.failures == Strings{"The destination cannot reach this title."});
    CHECK(program.session->isRemote());
    CHECK(world.server.device("Kitchen").observed == "playing");
    REQUIRE(program.mirrors.size() == 2);
    CHECK(program.mirrors.back() == program.mirrors.front());
}

TEST_CASE("this device can be named for a title while another one plays")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 5);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    program.session->startHere([&] { CHECK(program.authority.offer(album({"c"}))); });
    CHECK(program.until([&] { return world.server.clientIsActive() && !program.session->isBusy(); }));
    CHECK(world.server.device("Kitchen").observed == "paused");
    CHECK(program.player.held.media == FakePlaybackServer::song("c"));

    // It holds for that start only.
    world.server.playOn("Kitchen", {"a"}, 0, 5);
    REQUIRE(program.untilRemote());
    CHECK(program.authority.offer(album({"d"})));
    CHECK(program.until([&] { return world.server.media == FakePlaybackServer::song("d") && !program.session->isBusy(); }));
    CHECK(program.session->activeName() == "Kitchen");
}

TEST_CASE("a refused control says why the other device refused")
{
    World world;
    world.server.addDevice("Phone", "mobile").silent = true;
    world.server.playOn("Phone", {"a"}, 0, 5);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    CHECK(program.authority.offer(film()));
    REQUIRE(program.until([&] { return world.server.hasCommandFor("Phone", "load"); }));
    std::string expected;
    SUBCASE("when it names a reason")
    {
        world.server.answerFor("Phone", false, "destination_busy");
        expected = "The destination is busy.";
    }
    SUBCASE("when it names none")
    {
        world.server.answerFor("Phone", false, "unknown");
        expected = "The destination rejected the playback request.";
    }
    CHECK(program.until([&] { return !program.failures.empty(); }));
    CHECK(program.failures == Strings{expected});
}

// Another device plays

TEST_CASE("another device's playback is shown and controlled")
{
    World world;
    world.server.addDevice("Kitchen").volume = 0.4;
    world.server.playOn("Kitchen", {"a", "b", "c"}, 1, 60);
    Program program(world);
    REQUIRE(program.join());

    REQUIRE(program.until([&] { return !program.mirrors.empty(); }));
    CHECK(program.mirrors.front() == Mirror{.index = 1, .playing = true, .titles = {"Title a", "Title b", "Title c"}});
    CHECK(program.session->isRemote());
    CHECK(program.session->isPlaying());
    CHECK(program.session->remoteKind() == "song");
    CHECK(program.session->duration() == 200);
    CHECK(program.session->volume() == 0.4);
    CHECK(program.session->destinations() == std::vector<PlaybackDestination>{
        {.incarnationId = world.server.client()->incarnationId, .name = "Study", .kind = "browser", .local = true,
         .active = false, .compatible = true, .plays = {"song", "video", "spoken"}},
        {.incarnationId = world.server.device("Kitchen").incarnationId, .name = "Kitchen", .kind = "browser", .local = false,
         .active = true, .compatible = true, .plays = {"song", "video"}},
    });

    int moved = 0;
    const Connection moves = program.session->positionChanged.connect([&] { ++moved; });
    const double before = program.session->position();
    world.clock.advance(3s);
    CHECK(program.session->position() == doctest::Approx(before + 3));
    CHECK(moved == 6);

    CHECK(program.offer(Action::Pause));
    CHECK(program.until([&] { return !program.session->isPlaying(); }));
    CHECK(world.server.device("Kitchen").observed == "paused");
    CHECK(program.offer(Action::Seek, 90));
    CHECK(program.session->position() == 90);
    CHECK(program.until([&] { return world.server.device("Kitchen").position == 90; }));
    CHECK(program.offer(Action::Volume, 0.7));
    CHECK(program.session->volume() == 0.7);
    CHECK(program.until([&] { return world.server.device("Kitchen").volume == 0.7; }));
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(program.session->volume() == 0.7);

    CHECK(program.authority.offer({.action = Action::Next, .tracks = tracks({"a", "b", "c"}), .index = 2}));
    CHECK(program.until([&] { return world.server.index == 2 && program.session->isPlaying(); }));
    CHECK(world.server.media == FakePlaybackServer::song("c"));
    CHECK(program.mirrors.back().index == 2);
    CHECK(world.server.actions() == Strings{"pause", "seek", "volume", "load"});
    CHECK(program.player.calls.empty());
    CHECK(program.failures.empty());
}

TEST_CASE("going back restarts a track that has played")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a", "b"}, 1, 60, "paused");
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    const PlaybackIntent back{.action = Action::Previous, .tracks = tracks({"a", "b"}), .index = 0};
    CHECK(program.authority.offer(back));
    CHECK(program.until([&] { return world.server.position == 0 && !program.session->isBusy(); }));
    CHECK(world.server.index == 1);
    CHECK(program.session->position() == 0);
    CHECK(program.authority.offer(back));
    CHECK(program.until([&] { return world.server.index == 0; }));
}

TEST_CASE("only the last of several waiting seeks is asked")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    CHECK(program.offer(Action::Pause));
    for (const double second : {70.0, 80.0, 90.0}) CHECK(program.offer(Action::Seek, second));
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(world.server.actions() == Strings{"pause", "seek"});
    CHECK(world.server.device("Kitchen").position == 90);
}

TEST_CASE("what only this device can play starts here and pauses the other")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    CHECK_FALSE(program.authority.offer({.action = Action::Load, .start = [] {}}));
    CHECK(program.until([&] { return world.server.device("Kitchen").observed == "paused"; }));
    CHECK(world.server.actions() == Strings{"pause"});
}

TEST_CASE("a video on the other device is named")
{
    World world;
    world.server.addDevice("TV", "tv");
    world.server.playOn("TV", {"video-1"}, 0, 600);
    world.server.queue = Json::array();
    world.server.media = Json::object({
        {"kind", "video"}, {"publicId", "video-1"},
        {"viewing", Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}})}});
    ++world.server.revision;
    Program program(world);
    REQUIRE(program.join());
    CHECK(program.until([&] { return program.session->videoTitle() == "Arrival"; }));
    CHECK(program.session->videoArtworkUrl() == "/api/movies/movie-1/poster");
    CHECK(program.session->duration() == 6960);
    CHECK(program.session->remoteKind() == "video");
}

/** The phone plays a book, an hour into it. */
void playBook(World &world, std::optional<double> rate)
{
    world.server.addDevice("Phone", "mobile").capabilities = Json::array({"song", "video", "spoken"});
    world.server.playOn("Phone", {"a", "b"}, 1, 3600);
    world.server.media = Json::object({{"kind", "spoken"}, {"publicId", "book-1"}});
    world.server.rate = rate;
    ++world.server.revision;
}

TEST_CASE("the time of a book on another device moves at its rate")
{
    World world;
    double rate = 1;
    std::optional<double> told;
    SUBCASE("at one and a half times") { told = rate = 1.5; }
    SUBCASE("at half the pace") { told = rate = 0.5; }
    SUBCASE("at its own pace when the server names no rate") {}
    playBook(world, told);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    CHECK(program.session->remoteKind() == "spoken");
    CHECK(program.session->rate() == rate);
    const double before = program.session->position();
    world.clock.advance(10s);
    CHECK(program.session->position() == doctest::Approx(before + 10 * rate));
}

TEST_CASE("a rate from here reaches the device that plays the book and moves the time from where it is")
{
    World world;
    playBook(world, 1);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    world.clock.advance(10s);
    const double before = program.session->position();

    CHECK(program.offer(Action::Rate, 1.9));
    CHECK(program.offer(Action::Rate, 1.95));
    CHECK(program.offer(Action::Rate, 2));
    CHECK(program.until([&] { return program.session->rate() == 2 && !program.session->isBusy(); }));

    CHECK(world.server.actions() == Strings{"rate", "rate"});
    CHECK(world.server.bodies("/api/session/control").back()["rate"].number() == 2);
    CHECK(program.failures.empty());
    const double at = program.session->position();
    CHECK(before >= 3610);
    world.clock.advance(10s);
    CHECK(program.session->position() == doctest::Approx(at + 20));
}

TEST_CASE("a rate that the phone's own listener chose goes on from the time that is shown")
{
    World world;
    playBook(world, 1);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    world.clock.advance(8s);
    const double before = program.session->position();
    // The report has the same position as the one before, because only the rate is news.
    world.server.rate = 1.5;
    world.server.push();
    CHECK(program.until([&] { return program.session->rate() == 1.5; }));
    CHECK(program.session->position() == doctest::Approx(before));
    world.clock.advance(10s);
    CHECK(program.session->position() == doctest::Approx(before + 15));
}

TEST_CASE("a book on the other device is named")
{
    World world;
    playBook(world, 1.5);
    world.server.addDevice("TV", "tv");
    Program program(world);
    REQUIRE(program.join());
    CHECK(program.until([&] { return program.session->spokenItem().has_value(); }));
    CHECK(program.session->spokenItem()->title == "The Lighthouse Keeper");
    CHECK(program.session->spokenItem()->files.size() == 2);
    CHECK(program.session->duration() == 7200);
    // The kitchen's queue stands beside it.
    CHECK(program.mirrors.back().titles == Strings{"Title a", "Title b"});
    const std::vector<PlaybackDestination> devices = program.session->destinations();
    CHECK(devices.front() == PlaybackDestination{.incarnationId = world.server.client()->incarnationId, .name = "Study", .kind = "browser",
                                                 .local = true, .active = false, .compatible = true, .plays = {"song", "video", "spoken"}});
    // The TV cannot take the book over.
    CHECK(devices.back() == PlaybackDestination{.incarnationId = world.server.device("TV").incarnationId, .name = "TV", .kind = "tv",
                                                .local = false, .active = false, .compatible = false, .plays = {"song", "video"}});
}

TEST_CASE("a title that the device with the playback cannot play starts here")
{
    World world;
    world.server.addDevice("TV", "tv");
    std::string kind = "mobile";
    std::string state = "playing";
    SUBCASE("on a phone beside a TV that plays") {}
    SUBCASE("on a computer beside a TV that plays") { kind = "browser"; }
    SUBCASE("on a computer beside a TV that is paused")
    {
        kind = "browser";
        state = "paused";
    }
    world.server.playOn("TV", {"a", "b"}, 0, 5, state);
    Program program(world, {}, kind);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    const PlaybackIntent book{.action = Action::Load, .media = Json::object({{"kind", "spoken"}, {"publicId", "book-1"}}), .value = 90, .rate = 1.25};
    CHECK(program.authority.offer(book));
    REQUIRE(program.until([&] { return world.server.clientIsActive() && !program.session->isBusy(); }));
    CHECK(world.server.media == book.media);
    CHECK(world.server.position == 90);
    CHECK(world.server.rate == 1.25);
    CHECK(world.server.desired == "playing");
    CHECK(world.server.device("TV").observed == "paused");
    CHECK(program.player.held.media == book.media);
    CHECK(program.player.state.state == "playing");
    CHECK(program.failures.empty());
    CHECK(world.server.bodies("/api/session/control").empty());

    // What the TV can play goes there, as before.
    world.server.playOn("TV", {"a", "b"}, 0, 5);
    REQUIRE(program.untilRemote());
    CHECK(program.authority.offer(album({"c"})));
    CHECK(program.until([&] { return world.server.media == FakePlaybackServer::song("c"); }));
    CHECK(program.session->activeName() == "TV");
}

TEST_CASE("clearing the queue leaves a book on the other device alone")
{
    World world;
    playBook(world, 1.5);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    CHECK(program.authority.offer({.action = Action::Queue}));
    CHECK(program.until([&] { return world.server.queue.size() == 0 && !program.session->isBusy(); }));
    CHECK(world.server.actions() == Strings{"queue"});
    CHECK(program.session->isPlaying());
}

// Requests

TEST_CASE("a conflict rebuilds the request on the session's new revision once")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    bool first = true;
    world.server.intercept = [&](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        if (request.path != "/api/session/control" || !std::exchange(first, false)) return std::nullopt;
        ++world.server.revision;
        return FakePlaybackServer::refusal(409, "Playback revision conflict.");
    };
    CHECK(program.offer(Action::Pause));
    CHECK(program.until([&] { return world.server.device("Kitchen").observed == "paused" && !program.session->isBusy(); }));

    const std::vector<Json> bodies = world.server.bodies("/api/session/control");
    REQUIRE(bodies.size() >= 2);
    CHECK(world.server.actions() == Strings{"pause", "pause"});
    CHECK(bodies[1]["expectedRevision"].integer() == bodies[0]["expectedRevision"].integer() + 1);
    CHECK(world.server.bodies("/api/session/snapshot").size() == 1);
    CHECK(program.failures.empty());
}

TEST_CASE("a conflict on the same revision is a refusal")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    world.server.intercept = refusing("/api/session/control", 409, "Playback controls wait for transfer reconciliation.");
    CHECK(program.offer(Action::Pause));
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(program.failures == Strings{"Playback controls wait for transfer reconciliation."});
    CHECK(world.server.bodies("/api/session/control").size() == 1);
}

TEST_CASE("an answer that a snapshot overtook is asked for again at once")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world, {.poll = 60s});
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    world.server.controlDelay = 100ms;
    CHECK(program.offer(Action::Pause));
    world.clock.advance(50ms);
    CHECK_FALSE(program.session->isPlaying());
    CHECK(program.session->isBusy());
    world.clock.advance(200ms);
    CHECK_FALSE(program.session->isBusy());
    CHECK(world.server.actions() == Strings{"pause"});
    CHECK(program.failures.empty());
}

TEST_CASE("a repeated request keeps its id")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    int failures = 2;
    std::optional<FakePlaybackServer::Reply> lost;
    SUBCASE("after an error of the server") { lost = FakePlaybackServer::refusal(503, "Later."); }
    SUBCASE("after an answer that broke off")
    {
        // The status said yes, and the body with the outcome never arrived whole.
        lost = FakePlaybackServer::Reply{.status = 200, .body = {}, .delay = 0ms, .error = HttpError::Interrupted};
    }
    world.server.intercept = [&](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        return request.path == "/api/session/control" && failures-- > 0 ? lost : std::nullopt;
    };
    CHECK(program.offer(Action::Pause));
    CHECK(program.until([&] { return world.server.device("Kitchen").observed == "paused"; }));
    const std::vector<Json> bodies = world.server.bodies("/api/session/control");
    CHECK(bodies.size() >= 3);
    for (const Json &body : bodies) CHECK(body["requestId"] == bodies.front()["requestId"]);
    CHECK(program.failures.empty());
}

TEST_CASE("a control without an outcome fails after a while")
{
    World world;
    world.server.addDevice("Kitchen").silent = true;
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    CHECK(program.offer(Action::Pause));
    world.clock.advance(29s);
    CHECK(program.session->isBusy());
    CHECK(program.failures.empty());
    world.clock.advance(10s);
    CHECK_FALSE(program.session->isBusy());
    CHECK(program.failures == Strings{"The destination did not answer the playback request. Nothing changed there; try again."});
}

TEST_CASE("a refused change puts the other device's queue back")
{
    World world;
    Program program(world);
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a", "b"}, 0, 60);
    REQUIRE(program.join());
    REQUIRE(program.until([&] { return program.mirrors.size() == 1; }));

    world.server.intercept = refusing("/api/session/control", 422, "The queue is too long.");
    CHECK(program.authority.offer({.action = Action::Queue, .tracks = tracks({"a", "x"}), .index = 0}));
    CHECK(program.until([&] { return !program.failures.empty(); }));
    CHECK(program.failures == Strings{"The queue is too long."});
    REQUIRE(program.mirrors.size() == 2);
    CHECK(program.mirrors.back() == program.mirrors.front());
}

TEST_CASE("a load refused for a lost device")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"y", "z"}, 1, 0);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    world.server.setAvailable("Kitchen", false);
    REQUIRE(program.until([&] { return program.session->isUnconfirmed(); }));
    CHECK(program.session->isOverridable());
    CHECK_FALSE(program.session->isPlaying());

    Strings order;
    const Connection mirrored = program.session->mirrorRequested.connect([&](const Json::Array &, int, bool) { order.emplace_back("mirror"); });
    const Connection failed = program.session->failed.connect([&](const std::string &) { order.emplace_back("failed"); });
    const PlaybackIntent load{.action = Action::Load, .media = FakePlaybackServer::song("a"), .tracks = tracks({"a"}), .index = 0};

    SUBCASE("shows the other device's queue before it says why")
    {
        CHECK(program.authority.offer(load));
        CHECK(order == Strings{"mirror", "failed"});
        CHECK(program.mirrors.back() == Mirror{.index = 1, .playing = false, .titles = {"Title y", "Title z"}});
        CHECK(program.failures.size() == 1);
    }
    SUBCASE("does so while the songs of that queue are not known")
    {
        program.songs.setApiClient(nullptr);
        CHECK(program.authority.offer(load));
        CHECK(order == Strings{"mirror", "failed"});
        CHECK(program.mirrors.back() == Mirror{.index = 1, .playing = false, .titles = {"Unknown track", "Unknown track"}});
    }
    SUBCASE("starts once the listener overrides the device")
    {
        CHECK(program.authority.offer(load));
        program.session->playHereAnyway();
        CHECK(program.until([&] { return !program.played.empty(); }));
        REQUIRE(program.played.size() == 1);
        CHECK(program.played.front().media == FakePlaybackServer::song("a"));
        CHECK(world.server.active.empty());
    }
    SUBCASE("is forgotten after a while")
    {
        CHECK(program.authority.offer(load));
        world.clock.advance(121s);
        program.session->playHereAnyway();
        CHECK(program.until([&] { return world.server.active.empty() && !program.session->isBusy(); }));
        CHECK(program.played.empty());
    }
}

TEST_CASE("a device that gives no sign of life while a control waits for it")
{
    const std::string unanswered = "Kitchen does not answer, and it may still be playing. Stop it there, or choose Play here anyway.";
    World world;
    world.server.addDevice("Kitchen").silent = true;
    world.server.playOn("Kitchen", {"a", "b"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    const auto lapse = [&] {
        world.clock.advance(1s);
        CHECK(program.session->isBusy());
        CHECK(program.failures.empty());
        world.server.setAvailable("Kitchen", false);
        REQUIRE(program.until([&] { return !program.session->isBusy(); }));
        CHECK(program.failures == Strings{unanswered});
        CHECK(program.session->message() == unanswered);
        CHECK(program.session->isOverridable());
    };

    SUBCASE("the control and those behind it end at once, and only the first was sent")
    {
        CHECK(program.offer(Action::Seek, 120));
        CHECK(program.offer(Action::Volume, 0.5));
        CHECK(program.offer(Action::Pause));
        lapse();
        world.clock.advance(40s);
        CHECK(world.server.actions() == Strings{"seek"});
        CHECK(program.failures.size() == 1);

        program.session->playHereAnyway();
        CHECK(program.until([&] { return world.server.active.empty() && !program.session->isBusy(); }));
        world.clock.advance(5s);
        CHECK(world.server.active.empty());
        CHECK(program.player.calls.empty());
    }
    SUBCASE("a seek goes on here once the listener lets the device go")
    {
        CHECK(program.offer(Action::Seek, 120));
        lapse();
        program.session->playHereAnyway();
        CHECK(program.until([&] { return world.server.clientIsActive(); }));
        CHECK(world.server.actions() == Strings{"seek", "play"});
    }
    SUBCASE("a title that waited starts here then")
    {
        CHECK(program.offer(Action::Seek, 120));
        CHECK(program.authority.offer({.action = Action::Load, .media = FakePlaybackServer::song("x"), .tracks = tracks({"x"}), .index = 0}));
        lapse();
        program.session->playHereAnyway();
        CHECK(program.until([&] { return !program.played.empty(); }));
        CHECK(program.played.front().media == FakePlaybackServer::song("x"));
    }
    SUBCASE("a device that answers after all goes on")
    {
        CHECK(program.offer(Action::Pause));
        lapse();
        world.server.answerFor("Kitchen");
        world.server.setAvailable("Kitchen", true);
        CHECK(program.until([&] { return !program.session->isUnconfirmed(); }));
        CHECK(program.session->message().empty());
        world.server.device("Kitchen").silent = false;
        CHECK(program.offer(Action::Play));
        CHECK(program.until([&] { return program.session->isPlaying(); }));
        CHECK(program.failures.size() == 1);
        CHECK(program.session->message().empty());
    }
    SUBCASE("what a device played after all is not started here when it goes later")
    {
        CHECK(program.authority.offer(album({"x"})));
        lapse();
        world.server.answerFor("Kitchen");
        world.server.setAvailable("Kitchen", true);
        CHECK(program.until([&] { return !program.session->isUnconfirmed(); }));
        world.clock.advance(60s);
        world.server.setAvailable("Kitchen", false);
        REQUIRE(program.until([&] { return program.session->isOverridable(); }));

        program.session->playHereAnyway();
        CHECK(program.until([&] { return world.server.active.empty() && !program.session->isBusy(); }));
        world.clock.advance(5s);
        CHECK(program.played.empty());
        CHECK(world.server.active.empty());
    }
    SUBCASE("a volume that waited is not shown any more")
    {
        world.server.device("Kitchen").volume = 0.8;
        CHECK(program.offer(Action::Seek, 120));
        CHECK(program.offer(Action::Volume, 0.2));
        CHECK(program.session->volume() == 0.2);
        lapse();
        world.server.answerFor("Kitchen");
        world.server.setAvailable("Kitchen", true);
        CHECK(program.until([&] { return !program.session->isUnconfirmed(); }));
        CHECK(program.session->volume() == 0.8);
        CHECK(world.server.actions() == Strings{"seek"});
    }
}

TEST_CASE("the queue of a device comes back when a title for it is given up")
{
    World world;
    world.server.addDevice("Kitchen").silent = true;
    // Its playing state does not change with the lapse, so nothing else shows the queue again.
    world.server.playOn("Kitchen", {"a", "b"}, 0, 60, "paused");
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.until([&] { return program.mirrors.size() == 1; }));
    // The session has taken over the queue of a title that it was asked for.
    Strings queue{"Title x"};
    SUBCASE("which was asked for") {}
    SUBCASE("which waited behind another request")
    {
        CHECK(program.offer(Action::Volume, 0.5));
        queue = {"Title a", "Title b"};
    }
    CHECK(program.authority.offer(album({"x"})));
    world.clock.advance(1s);
    world.server.setAvailable("Kitchen", false);
    REQUIRE(program.until([&] { return !program.session->isBusy(); }));
    REQUIRE(program.mirrors.size() > 1);
    CHECK(program.mirrors.back().titles == queue);
    CHECK(world.server.actions().size() == 1);
}

TEST_CASE("a refused override tells why, and the next one still starts what the listener wanted")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    world.server.setAvailable("Kitchen", false);
    REQUIRE(program.until([&] { return program.session->isOverridable(); }));
    CHECK(program.authority.offer(album({"x"})));
    world.server.intercept = refusing("/api/session/override", 409, "Connect this browser before playing here.");
    program.session->playHereAnyway();
    CHECK(program.until([&] { return program.failures.size() == 2; }));
    CHECK(program.failures.back() == "Connect this browser before playing here.");

    world.server.intercept = nullptr;
    program.session->playHereAnyway();
    REQUIRE(program.until([&] { return !program.played.empty(); }));
    CHECK(program.played.front().media == FakePlaybackServer::song("x"));
}

TEST_CASE("a pause drops what a lost device kept from playing")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 60);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    world.server.setAvailable("Kitchen", false);
    REQUIRE(program.until([&] { return program.session->isOverridable(); }));
    CHECK(program.offer(Action::Play));
    CHECK(program.offer(Action::Pause));

    program.session->playHereAnyway();
    CHECK(program.until([&] { return world.server.active.empty() && !program.session->isBusy(); }));
    world.clock.advance(5s);
    CHECK(world.server.active.empty());
    CHECK(program.player.calls.empty());
}

TEST_CASE("playback that is to come here from a device that gives no sign of life")
{
    World world;
    std::string state;
    SUBCASE("which played") { state = "playing"; }
    SUBCASE("which was paused") { state = "paused"; }
    world.server.addDevice("Kitchen").silent = true;
    world.server.playOn("Kitchen", {"a"}, 0, 60, state);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.until([&] { return program.session->isRemote(); }));
    program.session->playHere();
    REQUIRE(program.until([&] { return program.session->transferState() == "quiescing"; }));
    world.server.setAvailable("Kitchen", false);
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(program.failures == Strings{"Kitchen does not answer, and it may still be playing. Stop it there, or choose Play here anyway."});

    program.session->playHereAnyway();
    CHECK(program.until([&] { return world.server.active.empty() || world.server.clientIsActive(); }));
    CHECK(program.until([&] { return !program.session->isBusy(); }));
    CHECK(world.server.clientIsActive() == (state == "playing"));
    CHECK((program.player.state.state == "playing") == (state == "playing"));
}

TEST_CASE("an override without a refused request starts nothing")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"z"}, 0, 20);
    Program program(world);
    REQUIRE(program.join());
    world.server.setAvailable("Kitchen", false);
    REQUIRE(program.until([&] { return program.session->isOverridable(); }));

    program.session->playHereAnyway();
    CHECK(program.until([&] { return world.server.active.empty() && !program.session->isBusy(); }));
    CHECK_FALSE(program.session->isRemote());
    world.clock.advance(5s);
    CHECK(world.server.active.empty());
    CHECK(program.player.calls.empty());
    CHECK(program.session->isResumable());
}

TEST_CASE("a phone that has gone is let go on the listener's word")
{
    World world;
    world.server.addDevice("Phone", "mobile");
    world.server.playOn("Phone", {"z"}, 0, 20);
    Program program(world);
    REQUIRE(program.join());
    world.server.setAvailable("Phone", false);
    REQUIRE(program.until([&] { return program.session->isUnconfirmed(); }));
    CHECK(program.session->isOverridable());
}

// Connections

TEST_CASE("a lost connection keeps remote playback and refuses controls")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());

    program.socket.stop();
    program.session->handleSessionEnded();
    CHECK_FALSE(program.session->isConnected());
    CHECK(program.session->isRemote());
    CHECK(program.offer(Action::Pause));
    CHECK(program.failures == Strings{"Connection lost. Remote playback may still be active."});
    CHECK(world.server.actions().empty());
}

TEST_CASE("a reconnect keeps playback here")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.untilPublished());
    const std::string before = world.server.active;

    world.server.dropSockets();
    world.clock.settle();
    CHECK_FALSE(program.session->isConnected());
    CHECK(program.until([&] { return program.session->isConnected(); }));
    CHECK(world.server.active != before);
    CHECK(world.server.clientIsActive());
    CHECK(program.player.state.state == "playing");
    CHECK(program.player.calls.empty());
}

namespace {

/** A device plays, loses its connection and comes back after somebody chose "Play here anyway" on another one. */
void comeBackAfterOverride(const std::string &kind)
{
    World world;
    world.server.addDevice("Kitchen");
    Program program(world, {}, kind);
    REQUIRE(program.join());
    program.player.listenerPlays({"a", "b"}, 0, 5);
    REQUIRE(program.untilPublished());
    world.server.intercept = [](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        if (request.path != "/api/ws/tickets") return std::nullopt;
        return FakePlaybackServer::Reply{.status = 0, .error = HttpError::Unreachable};
    };
    world.server.dropSockets();
    world.clock.settle();
    world.server.lapseClients();
    world.server.releaseGoneRunner();
    const auto comeBack = [&] {
        world.server.intercept = nullptr;
        REQUIRE(program.until([&] { return program.session->isConnected(); }));
        world.clock.advance(5s);
    };
    const std::string kitchen = world.server.device("Kitchen").incarnationId;

    SUBCASE("falls silent when it never stopped")
    {
        // It went on with the next song.
        program.player.listenerPlays({"a", "b"}, 1);
        std::string active;
        SUBCASE("although no device has the session yet") {}
        SUBCASE("beside a device that is paused")
        {
            world.server.playOn("Kitchen", {"z"}, 0, 20, "paused");
            active = kitchen;
        }
        SUBCASE("while playback moves to another device")
        {
            world.server.device("Kitchen").silent = true;
            world.server.beginTransfer(kitchen);
        }
        SUBCASE("while nobody knows whether another device plays")
        {
            world.server.device("Kitchen").silent = true;
            world.server.beginTransfer(kitchen);
            world.server.makeUncertain();
        }
        const Json media = world.server.media;
        const std::size_t asked = world.server.requests.size();
        comeBack();
        CHECK(program.player.state.state == "stopped");
        CHECK(world.server.media == media);
        CHECK(world.server.active == active);
        CHECK(std::ranges::none_of(world.server.requests.begin() + static_cast<std::ptrdiff_t>(asked), world.server.requests.end(),
                                   [](const FakePlaybackServer::Request &request) {
            return request.path == "/api/session/control" || request.path == "/api/session/transfer";
        }));
    }
    SUBCASE("goes on when somebody has started it again")
    {
        program.player.listenerSets("paused");
        program.player.listenerSets("playing");
        comeBack();
        CHECK(program.player.state.state == "playing");
        CHECK(world.server.clientIsActive());
        CHECK(world.server.desired == "playing");
    }
    SUBCASE("goes on while playback moves to another device, until that one plays")
    {
        program.player.listenerSets("paused");
        program.player.listenerSets("playing");
        world.server.device("Kitchen").silent = true;
        world.server.beginTransfer(kitchen, {}, Json::object({{"media", FakePlaybackServer::song("z")}, {"desiredState", "playing"}}));
        comeBack();
        CHECK(program.player.state.state == "playing");
        world.server.answerFor("Kitchen");
        world.clock.settle();
        world.server.answerFor("Kitchen");
        world.clock.advance(5s);
        CHECK(world.server.active == kitchen);
        CHECK(program.player.state.state == "stopped");
    }
}

} // namespace

TEST_CASE("a device that is back after somebody ended its hold elsewhere")
{
    SUBCASE("a computer") { comeBackAfterOverride("browser"); }
    SUBCASE("a phone") { comeBackAfterOverride("mobile"); }
}

TEST_CASE("leaving reports where playback here was")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.untilPublished());
    program.player.state.position = 33;
    CHECK(world.storage.entries.contains(kRecord));

    bool reported = false;
    program.session->leave([&] { reported = true; });
    CHECK_FALSE(program.session->isConnected());
    CHECK_FALSE(reported);
    world.clock.settle();
    CHECK(reported);
    CHECK(world.server.active.empty());
    CHECK(world.server.position == 33);
    CHECK(program.authority.owner() == PlaybackOwner::Local);
    // A clean end leaves nothing to recover.
    CHECK_FALSE(world.storage.entries.contains(kRecord));

    reported = false;
    program.session->leave([&] { reported = true; });
    CHECK_FALSE(reported);
    world.clock.settle();
    CHECK(reported);
}

TEST_CASE("an answer that comes after leaving changes nothing")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    world.server.controlDelay = 1s;
    CHECK(program.offer(Action::Pause));
    world.clock.settle();

    SUBCASE("with a report") { program.session->leave(); }
    SUBCASE("because the connection's objects go") { program.session->detach(); }
    CHECK_FALSE(program.session->isRemote());
    CHECK(program.authority.owner() == PlaybackOwner::Local);
    CHECK(program.mirrorEnds == std::vector<bool>{false});
    world.clock.advance(1min);
    CHECK_FALSE(program.session->isBusy());
    CHECK_FALSE(program.session->isConnected());
    CHECK(program.failures.empty());
}

// Recovery

TEST_CASE("a restart brings an interrupted song back paused")
{
    World world;
    {
        Program program(world);
        REQUIRE(program.join());
        program.player.listenerPlays({"a", "b"}, 1, 5);
        REQUIRE(program.untilPublished());
        program.player.state.position = 71;
        program.session->localPositionChanged();
    }
    world.server.lapseClients();

    Program program(world);
    REQUIRE(program.join());
    const std::vector<Json> bodies = world.server.bodies("/api/session/recover-local");
    REQUIRE(bodies.size() == 1);
    CHECK(bodies.front()["checkpoint"]["position"] == Json(71));
    CHECK_FALSE(bodies.front().contains("recoveryExpiresAt"));
    CHECK(program.until([&] { return world.server.clientIsActive(); }));
    // The earlier playback is settled before this run registers as its successor.
    Strings settled;
    std::ranges::copy_if(world.server.log, std::back_inserter(settled), [](const std::string &entry) { return entry.starts_with("re"); });
    CHECK(settled == Strings{"register", "recover", "register"});
    CHECK(program.player.held.queue == Strings{"a", "b"});
    CHECK(program.player.held.index == 1);
    CHECK(program.player.state == PlaybackObservation{.state = "paused", .position = 71, .volume = 1.0});
    CHECK(program.failures.empty());
}

TEST_CASE("a restart brings an interrupted book back paused, and no film")
{
    bool comesBack = false;
    std::string kind;
    SUBCASE("a book")
    {
        kind = "spoken";
        comesBack = true;
    }
    SUBCASE("a film") { kind = "video"; }
    const Json media = Json::object({{"kind", kind}, {"publicId", "item-1"}});

    World world;
    {
        Program program(world);
        REQUIRE(program.join());
        program.player.held = {.media = media, .loaded = true, .busy = true};
        program.player.state = {.state = "playing", .position = 5, .volume = 1.0};
        program.player.changed();
        REQUIRE(program.untilPublished());
        program.player.state.position = 18'760;
        program.session->localPositionChanged();
    }
    world.server.lapseClients();

    Program program(world);
    REQUIRE(program.join());
    program.until([&] { return world.server.clientIsActive(); });
    CHECK(world.server.clientIsActive() == comesBack);
    CHECK(program.failures.empty());
    if (comesBack) {
        CHECK(program.player.held.media == media);
        CHECK(program.player.state == PlaybackObservation{.state = "paused", .position = 18'760, .volume = 1.0});
    } else {
        CHECK(program.player.calls.empty());
    }
}

namespace {

/** The app ends while this plays, and starts again without a connection. */
void restartOffline(const std::string &kind)
{
    const bool isBook = kind == "spoken";
    const Json media = Json::object({{"kind", kind}, {"publicId", "item-1"}});
    World world;
    {
        Program program(world);
        REQUIRE(program.join());
        CHECK_FALSE(program.session->awaitsSpoken());
        program.player.held = {.media = media, .queue = {"item-1"}, .loaded = true, .busy = true};
        program.player.state = {.state = "playing", .position = 5, .volume = 1.0};
        program.player.changed();
        REQUIRE(program.untilPublished());
    }
    world.server.lapseClients();
    world.server.intercept = [](const auto &) { return FakePlaybackServer::Reply{.status = 0, .error = HttpError::Unreachable}; };
    Program program(world);
    program.start();
    world.clock.advance(1min);
    CHECK(program.session->awaitsSpoken() == isBook);

    SUBCASE("until it comes with the connection")
    {
        world.server.intercept = nullptr;
        bool isEarly = false;
        REQUIRE(program.until([&] {
            const bool isBack = program.player.held.loaded;
            isEarly = isEarly || (isBook && !isBack && !program.session->awaitsSpoken());
            return isBack && world.server.clientIsActive();
        }));
        CHECK_FALSE(isEarly);
        CHECK(program.player.held.media == media);
    }
    SUBCASE("until another device turns out to have the session")
    {
        world.server.addDevice("Kitchen");
        world.server.playOn("Kitchen", {"z"}, 0, 0);
        world.server.intercept = nullptr;
        REQUIRE(program.untilRemote());
    }
    SUBCASE("until the server refuses to give it back")
    {
        world.server.intercept = refusing("/api/session/recover-local", 409, "Local recovery is unavailable.");
        REQUIRE(program.until([&] { return program.session->isConnected(); }));
    }
    SUBCASE("until something else is played") { program.player.listenerPlays({"c"}, 0); }
    CHECK_FALSE(program.session->awaitsSpoken());
}

} // namespace

TEST_CASE("a book comes back after a connection that broke while it was asked for, and is given up only while one stands")
{
    World world;
    const Json media = Json::object({{"kind", "spoken"}, {"publicId", "item-1"}});
    {
        Program program(world);
        REQUIRE(program.join());
        program.player.held = {.media = media, .queue = {}, .loaded = true, .busy = true};
        program.player.state = {.state = "playing", .position = 5, .volume = 1.0};
        program.player.changed();
        REQUIRE(program.untilPublished());
    }
    world.server.lapseClients();
    int asked = 0;
    bool isGone = false;
    seconds gone{0};
    std::string broken = "/api/session/recover-local";
    SUBCASE("while it is on its way here, and for longer than a transfer may take")
    {
        broken = "/api/session/transfer";
        gone = 5min;
    }
    SUBCASE("for a moment") { gone = 1s; }
    SUBCASE("until the second attempt") { gone = 3s; }
    SUBCASE("for longer than the attempts take") { gone = 30s; }
    SUBCASE("three times")
    {
        gone = 30s;
        asked = -2;
    }
    SUBCASE("not at all, but the server answers with errors") {}
    const bool breaks = gone > 0s;
    world.server.intercept = [&](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        if (isGone) return FakePlaybackServer::Reply{.status = 0, .error = HttpError::Unreachable};
        if (request.path != broken) return std::nullopt;
        if (!breaks) return FakePlaybackServer::Reply{.status = 503, .body = Json::object()};
        if (++asked > 1) return std::nullopt;
        isGone = true;
        return FakePlaybackServer::Reply{.status = 0, .error = HttpError::Unreachable};
    };
    Program program(world);
    program.start();
    if (!breaks) {
        CHECK(program.until([&] { return program.session->isRecoveryRetryable(); }));
        CHECK_FALSE(program.session->awaitsSpoken());
        CHECK(program.until([&] { return program.session->isConnected(); }));
        CHECK_FALSE(program.player.held.loaded);
        return;
    }
    const MonotonicTime longest = world.clock.loop.now() + 10min;
    while (!program.player.held.loaded && world.clock.loop.now() < longest) {
        world.clock.advance(100ms);
        if (!isGone) continue;
        world.server.dropSockets();
        world.clock.advance(gone);
        CHECK(program.session->awaitsSpoken());
        CHECK_FALSE(program.session->isRecoveryRetryable());
        isGone = false;
    }
    CHECK(program.player.held.media == media);
    CHECK(program.player.state.state == "paused");
    CHECK(program.until([&] { return world.server.clientIsActive(); }));
    CHECK_FALSE(program.session->awaitsSpoken());
}

TEST_CASE("a restart says that a book played last, and no song")
{
    SUBCASE("a book") { restartOffline("spoken"); }
    SUBCASE("a song") { restartOffline("song"); }
}

TEST_CASE("an entry of an earlier client is recovered")
{
    World world;
    world.storage = test::storedByEarlierClient();
    REQUIRE(world.storage.entries.contains(kRecord));
    const Json stored = *Json::parse(world.storage.entries.find(kRecord)->second);
    Program program(world);
    // The earlier client registered as this tab, so the server knows the installation by it.
    CHECK(program.session->endpointId() == stored["tabId"].string());
    program.start();
    REQUIRE(program.until([&] { return !world.server.bodies("/api/session/recover-local").empty(); }));
    const Json body = world.server.bodies("/api/session/recover-local").front();
    CHECK(body == Json::object({
        {"tabId", "0504c2cd-edff-58e7-9b9c-8db6f09e2077"},
        {"incarnationId", stored["incarnationId"]},
        {"recoveryCredential", stored["recoveryCredential"]},
        {"checkpoint", Json::object({
            {"media", FakePlaybackServer::song("song_2")}, {"revision", 4}, {"currentTrackIndex", 1}, {"position", 71.25}})},
    }));
}

TEST_CASE("a second process does not recover the session")
{
    World world;
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 5);
    REQUIRE(program.untilPublished());
    const std::string playing = world.server.active;
    const std::string stored = world.storage.entries.find(kRecord)->second;

    Program second(world);
    CHECK(second.session->endpointId() != program.session->endpointId());
    REQUIRE(second.join());
    CHECK(second.untilRemote());
    CHECK(world.server.active == playing);
    CHECK(program.player.state.state == "playing");
    CHECK(world.server.bodies("/api/session/recover-local").empty());
    CHECK(world.storage.entries.find(kRecord)->second == stored);
    CHECK_FALSE(world.server.said("session.endpoint").back().contains("tabId"));
}

TEST_CASE("a recovery that brings nothing back")
{
    World world;
    {
        Program program(world);
        REQUIRE(program.join());
        program.player.listenerPlays({"a"}, 0, 5);
        REQUIRE(program.untilPublished());
    }
    world.server.lapseClients();
    // Another device has taken the session since and is gone too.
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"z"}, 0, 0);
    world.server.setAvailable("Kitchen", false);

    SUBCASE("because the server refused it says that playback is unconfirmed")
    {
        world.server.intercept = refusing("/api/session/recover-local", 409, "Recovery refused.");
        Program program(world);
        REQUIRE(program.join());
        CHECK(program.session->recoveryMessage() == "The server refused the recovery of previous playback. It remains unconfirmed.");
        CHECK(program.player.calls.empty());
        CHECK_FALSE(program.session->isRecoveryRetryable());
    }
    SUBCASE("because it is too late is not asked for")
    {
        world.clock.host.setWallTime(world.clock.host.wallNow() + std::chrono::days(31));
        Program program(world);
        REQUIRE(program.join());
        CHECK(world.server.bodies("/api/session/recover-local").empty());
        CHECK(program.session->recoveryMessage() == "The recovery of previous playback has expired. It remains unconfirmed.");
        CHECK(program.player.calls.empty());
    }
    SUBCASE("because nobody answers can be tried again")
    {
        bool down = true;
        world.server.intercept = [&](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
            if (!down || request.path != "/api/session/recover-local") return std::nullopt;
            return FakePlaybackServer::refusal(503, "Later.");
        };
        Program program(world);
        program.start();
        world.clock.settle();
        CHECK(program.session->recoveryMessage() == "Checking previous local playback…");
        REQUIRE(program.until([&] { return program.session->isConnected(); }));
        CHECK(world.server.bodies("/api/session/recover-local").size() == 3);
        CHECK(program.session->isRecoveryRetryable());
        CHECK(program.session->recoveryMessage() == "The server did not answer the check of previous local playback.");
        down = false;
        program.session->retryRecovery();
        world.clock.settle();
        CHECK(world.server.bodies("/api/session/recover-local").size() == 4);
        // This run has registered since, which retired the incarnation that the record names.
        CHECK_FALSE(program.session->isRecoveryRetryable());
        CHECK(program.session->recoveryMessage() == "The server refused the recovery of previous playback. It remains unconfirmed.");
    }
}

// Parties

TEST_CASE("a party keeps the session from the player")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    Program program(world);
    REQUIRE(program.join());
    REQUIRE(program.untilRemote());
    std::vector<Action> led;
    program.authority.take(PlaybackOwner::Party, [&](const PlaybackIntent &intent) {
        led.push_back(intent.action);
        return true;
    });
    CHECK(program.offer(Action::Pause));
    CHECK(led == std::vector{Action::Pause});

    world.server.beginTransfer(world.server.client()->incarnationId);
    CHECK(program.until([&] { return world.server.transfer.empty(); }));
    CHECK_FALSE(world.server.clientIsActive());
    CHECK(program.player.calls == Strings{"drop"});
    // The other device still plays, so it owns playback again once the party is over.
    program.authority.release(PlaybackOwner::Party);
    CHECK(program.authority.owner() == PlaybackOwner::Remote);
}

TEST_CASE("what a party plays is not the session's")
{
    World world;
    world.server.addDevice("Kitchen");
    Program program(world);
    REQUIRE(program.join());
    program.player.listenerPlays({"a"}, 0, 20);
    REQUIRE(program.untilPublished());
    program.authority.take(PlaybackOwner::Party, [](const PlaybackIntent &) { return true; });
    CHECK(program.until([&] { return !world.server.clientIsActive(); }));
    // The party's song happens to be the one the session holds.
    program.player.listenerPlays({"a"}, 0, 90);
    program.session->localPositionChanged();
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    CHECK(program.untilRemote());
    CHECK(program.releases == 0);
    CHECK(program.player.state.state == "playing");
    CHECK(program.authority.owner() == PlaybackOwner::Party);
}

// Listeners

TEST_CASE("a listener may destroy the client")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    Program program(world);
    std::vector<Connection> &listeners = program.listeners;

    SUBCASE("when something changes")
    {
        listeners.push_back(program.session->changed.connect([&] { program.session.reset(); }));
        program.start();
    }
    SUBCASE("when a queue is to be shown")
    {
        listeners.push_back(program.session->mirrorRequested.connect([&](const Json::Array &, int, bool) { program.session.reset(); }));
        program.start();
    }
    SUBCASE("when it has to let go")
    {
        REQUIRE(program.join());
        program.session->playHere();
        REQUIRE(program.untilPublished());
        listeners.push_back(program.session->releaseRequested.connect([&] { program.session.reset(); }));
        world.server.playOn("Kitchen", {"z"}, 0, 0);
    }
    SUBCASE("when a request fails")
    {
        REQUIRE(program.join());
        REQUIRE(program.untilRemote());
        listeners.push_back(program.session->failed.connect([&](const std::string &) { program.session.reset(); }));
        world.server.setAvailable("Kitchen", false);
        world.clock.settle();
        CHECK(program.offer(Action::Pause));
    }
    SUBCASE("when the authority changes hands")
    {
        listeners.push_back(program.authority.ownerChanged.connect([&] { program.session.reset(); }));
        program.start();
    }
    world.clock.advance(1min);
    CHECK(program.session == nullptr);
    CHECK(program.authority.owner() == PlaybackOwner::Local);
}

TEST_CASE("a listener may leave the session it hears about")
{
    World world;
    world.server.addDevice("Kitchen");
    world.server.playOn("Kitchen", {"a"}, 0, 40);
    Program program(world);
    program.listeners.push_back(program.session->mirrorRequested.connect([&](const Json::Array &, int, bool) { program.session->leave(); }));
    program.start();
    world.clock.advance(1min);
    CHECK_FALSE(program.session->isRemote());
    CHECK(program.mirrorEnds == std::vector<bool>{false});
    CHECK(program.authority.owner() == PlaybackOwner::Local);
}
