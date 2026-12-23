#include "baander/client/party/party_playback.h"
#include "party/party_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <chrono>
#include <cmath>
#include <memory>
#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::FakePartyServer;
using test::FakePlaybackServer;

namespace {

using Action = PlaybackIntent::Action;
using Owner = PlaybackOwner;
using Load = PartyPlayerState::Load;
using Strings = std::vector<std::string>;

constexpr const char *kDevice = "desktop-1";

/** A player that obeys at once, except that a load waits for finishLoad(). Its media plays with the loop's clock. */
class Player final : public PartyPlayer
{
public:
    explicit Player(Loop &loop) : loop_(loop) {}

    PartyMedia media;
    Strings calls;
    double speed = 1;
    double volume = 1;
    /** Where the file ends; a seek goes no further. */
    double fileEnd = 1000;
    /** Seeks stay under way until the test ends them. */
    bool slowSeeks = false;

    void silence() override { calls.emplace_back("silence"); }

    void load(const PartyMedia &next, double position) override
    {
        media = next;
        calls.push_back("load " + next.mediaId);
        now_ = {};
        now_.load = Load::Loading;
        now_.position = position;
    }

    void play() override
    {
        calls.emplace_back("play");
        settle();
        now_.paused = false;
    }

    void pause() override
    {
        calls.emplace_back("pause");
        settle();
        now_.paused = true;
    }

    void seek(double position) override
    {
        calls.push_back("seek " + Json(position).dump());
        settle();
        now_.position = std::min(position, fileEnd);
        now_.ended = false;
        now_.settling = slowSeeks;
        changed();
    }

    void setSpeed(double value) override
    {
        settle();
        speed = value;
    }

    void setVolume(double value) override { volume = value; }

    void release() override
    {
        calls.emplace_back("release");
        now_ = {};
    }

    PartyPlayerState state() const override
    {
        PartyPlayerState state = now_;
        if (!state.paused && !state.settling && !state.ended) {
            state.position += speed * std::chrono::duration<double>(loop_.now() - since_).count();
        }
        return state;
    }

    void finishLoad()
    {
        now_.load = Load::Loaded;
        changed();
    }

    void failLoad(const std::string &refusal = {}, const std::string &error = {})
    {
        now_.load = Load::Failed;
        now_.refusal = refusal;
        now_.error = error;
        changed();
    }

    void finishSeek()
    {
        settle();
        now_.settling = false;
        changed();
    }

    void wait(bool waits)
    {
        now_.buffering = waits;
        changed();
    }

    /** Stands somewhere else than it should. */
    void moveTo(double position)
    {
        settle();
        now_.position = position;
    }

    void endAt(double position)
    {
        moveTo(position);
        now_.ended = true;
        now_.paused = true;
        changed();
    }

    bool did(const std::string &call) const { return std::ranges::contains(calls, call); }
    Strings takeCalls() { return std::exchange(calls, {}); }

private:
    void settle()
    {
        now_ = state();
        since_ = loop_.now();
    }

    Loop &loop_;
    PartyPlayerState now_;
    MonotonicTime since_{};
};

/** A member with this device beside a party. */
struct Member : test::PartyFixture
{
    Player player{clock.loop};
    PlaybackAuthority authority;
    std::unique_ptr<PartyPlayback> playback;
    std::vector<PlaybackIntent> started;
    Strings messages;
    std::vector<Connection> listeners;

    explicit Member(std::string kind = "jam") : PartyFixture(std::move(kind))
    {
        playback = std::make_unique<PartyPlayback>(clock.loop, *client, player, authority, kDevice);
        listeners.push_back(playback->playRequested.connect([this](const PlaybackIntent &intent) { started.push_back(intent); }));
        listeners.push_back(playback->message.connect([this](const std::string &text, PartyMessageKind kind) {
            messages.push_back((kind == PartyMessageKind::Error ? "error: " : "info: ") + text);
        }));
        party.setItem({.id = "item-1", .mediaId = "song-1", .title = "Waterloo"});
    }

    /** Joins, plays here and has the item loaded and at the party's position. */
    bool follow()
    {
        if (!join() || !playback->playHere()) return false;
        clock.settle();
        if (playback->mode() != PartyMode::Following) return false;
        player.finishLoad();
        clock.settle();
        clock.advance(250ms);
        // The first seek of playing media aims a quarter of a second ahead. It took no time, so later ones do not.
        player.moveTo(partyPosition());
        clock.advance(250ms);
        player.calls.clear();
        return true;
    }

    double partyPosition() const
    {
        if (party.playbackState != "playing") return party.anchorPosition;
        return party.anchorPosition + std::chrono::duration<double>(party.now() - *party.anchorAt).count();
    }

    bool offer(Action action, double value = 0) { return authority.offer({.action = action, .value = value}); }
    Json report() const { return party.last("party.report"); }
};

PlaybackIntent album(const Strings &songs, int index)
{
    PlaybackIntent intent{.action = Action::Load, .media = FakePlaybackServer::song(songs.at(static_cast<std::size_t>(index))), .index = index};
    for (const std::string &song : songs) intent.tracks.push_back(Json::object({{"publicId", song}, {"title", "Title " + song}}));
    return intent;
}

PlaybackIntent film(std::string title = {})
{
    return {.action = Action::Load, .media = Json::object({{"kind", "video"}, {"publicId", "film"}}), .title = std::move(title)};
}

} // namespace

TEST_CASE("the size of a drift decides how it is closed")
{
    constexpr auto kSong = PartyMediaKind::Song;
    constexpr auto kVideo = PartyMediaKind::Video;
    CHECK(partySpeed(kSong, 0.1) == 1);
    CHECK(partySpeed(kSong, 0.2) == 0.97);
    CHECK(partySpeed(kSong, -0.2) == 1.03);
    CHECK(partySpeed(kSong, 0.65) == 0.97);
    CHECK_FALSE(partySpeed(kSong, 0.7));
    CHECK(partySpeed(kVideo, 0.7) == 0.95);
    CHECK(partySpeed(kVideo, -0.75) == 1.05);
    CHECK_FALSE(partySpeed(kVideo, -0.8));
}

TEST_CASE("following takes the players and goes to the party")
{
    Member m;
    m.party.play(50);
    m.clock.advance(4s);
    REQUIRE(m.join());
    CHECK(partyModeName(m.playback->mode()) == "standby");
    CHECK_FALSE(m.playback->playsHere());
    CHECK(m.authority.owner() == Owner::Local);
    CHECK(m.player.calls.empty());

    CHECK(m.playback->playHere());
    m.clock.settle();
    CHECK(partyModeName(m.playback->mode()) == "following");
    CHECK(m.playback->playsHere());
    CHECK(m.authority.owner() == Owner::Party);
    CHECK(m.player.takeCalls() == Strings{"silence", "load song-1"});
    CHECK(m.player.state().position == 54);
    CHECK(m.player.media.title == "Waterloo");
    CHECK(m.player.media.subtitle == "ABBA");
    CHECK(m.player.media.party == m.party.id);
    CHECK_FALSE(m.report()["loaded"].boolean(true));
    CHECK(m.report()["health"].string() == "buffering");
    CHECK(m.report()["deviceId"].string() == kDevice);

    // The load took a second and a half; the seek aims at where the party will be once it has settled.
    m.clock.advance(1500ms);
    m.player.finishLoad();
    m.clock.settle();
    CHECK(m.player.takeCalls() == Strings{"seek 55.75", "play"});
    CHECK(m.report()["loaded"].boolean());
    CHECK(m.report()["itemId"].string() == "item-1");
}

TEST_CASE("a small drift changes the speed and a large one seeks")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.player.moveTo(m.partyPosition() + 0.4);
    m.clock.advance(250ms);
    CHECK(m.player.speed == 0.97);
    // 0.3 s at 3 % take ten seconds.
    m.clock.advance(9s);
    CHECK(m.player.speed == 0.97);
    m.clock.advance(2s);
    CHECK(m.player.speed == 1);
    CHECK(m.player.calls.empty());

    m.player.moveTo(m.partyPosition() - 5);
    m.clock.advance(250ms);
    CHECK(m.player.takeCalls() == Strings{"seek " + Json(m.partyPosition()).dump(), "play"});
    CHECK(m.player.speed == 1);
}

TEST_CASE("a seek aims ahead by the time the last one took")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.player.slowSeeks = true;
    m.player.moveTo(90);
    m.clock.advance(250ms);
    REQUIRE(m.player.takeCalls().size() == 2);
    m.clock.advance(500ms);
    CHECK(m.player.calls.empty());
    m.player.finishSeek();
    m.clock.settle();
    // It stands half a second behind now, which the speed closes; the next seek knows better.
    CHECK(m.player.speed == 1.03);
    m.party.play(100);
    m.clock.settle();
    CHECK(m.player.did("seek 100.5"));

    // This one stalls, and the next is not expected to.
    m.clock.advance(20s);
    m.player.finishSeek();
    m.clock.settle();
    CHECK(m.player.did("seek 123"));
}

TEST_CASE("a seek does not aim behind the end of the item")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.player.slowSeeks = true;
    m.player.moveTo(90);
    m.clock.advance(2s);
    m.player.moveTo(m.partyPosition());
    m.player.finishSeek();
    m.clock.settle();
    m.party.play(199);
    m.clock.settle();
    CHECK(m.player.did("seek 199.9"));
}

TEST_CASE("another member's seek moves this device")
{
    Member m("watch_party");
    m.party.play(10);
    REQUIRE(m.follow());
    m.party.play(90);
    m.clock.settle();
    CHECK(m.player.takeCalls() == Strings{"seek 90", "play"});
    m.party.pause(95);
    m.clock.settle();
    CHECK(m.player.takeCalls() == Strings{"pause", "seek 95"});
    CHECK(m.player.state().paused);
    m.clock.advance(10s);
    CHECK(m.player.calls.empty());
}

TEST_CASE("the position follows the party after the computer slept")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    const double before = m.player.state().position;
    m.clock.jump(30s);
    // The media stood still meanwhile.
    m.player.moveTo(before);
    m.clock.advance(250ms);
    CHECK(m.player.did("seek " + Json(m.partyPosition()).dump()));
}

TEST_CASE("the next item is loaded and reported at once")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.party.setItem({.id = "item-2", .mediaId = "song-2", .title = "Mamma Mia", .duration = 180});
    m.party.pause(0);
    m.clock.settle();
    CHECK(m.player.takeCalls() == Strings{"load song-2"});
    CHECK(m.report()["itemId"].string() == "item-2");
    CHECK_FALSE(m.report()["loaded"].boolean(true));
    m.player.finishLoad();
    m.clock.settle();
    CHECK(m.report()["loaded"].boolean());
    CHECK_FALSE(m.player.did("play"));
}

TEST_CASE("an item that ended stays at its end")
{
    Member m;
    m.party.play(195);
    REQUIRE(m.follow());
    m.clock.advance(4300ms);
    m.player.endAt(199.8);
    m.clock.advance(3s);
    CHECK(m.player.takeCalls().empty());
    CHECK(m.report()["ended"].boolean());
    // The host goes back in it.
    m.party.play(20);
    m.clock.settle();
    CHECK(m.player.takeCalls() == Strings{"seek 20", "play"});
}

TEST_CASE("media that plays past the end of the item is paused there")
{
    Member m;
    m.party.play(195);
    REQUIRE(m.follow());
    m.clock.advance(5s);
    CHECK(m.player.did("pause"));
    CHECK_FALSE(m.player.did("play"));
}

TEST_CASE("an item whose file is shorter than the party says rests at the end of the file")
{
    Member m;
    m.party.play(190);
    REQUIRE(m.follow());
    m.player.fileEnd = 195;
    m.party.pause(200);
    m.clock.advance(5s);
    CHECK(m.player.takeCalls() == Strings{"pause", "seek 200"});
    CHECK(m.report()["drift"].number() == -5);
    // The party comes back to the same place.
    m.party.play(100);
    m.clock.advance(1s);
    m.player.calls.clear();
    m.party.pause(200);
    m.clock.advance(1s);
    CHECK(m.player.takeCalls() == Strings{"pause", "seek 200"});
}

TEST_CASE("the party stays at the end of an item that the server has not left yet")
{
    Member m;
    m.party.play(199);
    REQUIRE(m.follow());
    m.clock.advance(5s);
    CHECK(m.player.takeCalls() == Strings{"pause"});
    CHECK(std::abs(m.report()["drift"].number()) < 0.2);
}

TEST_CASE("an item that ends here a little early is not started again")
{
    Member m("watch_party");
    m.party.play(190);
    REQUIRE(m.follow());
    // The picture ended before the party reached that point, let alone the length of the item.
    m.player.endAt(m.partyPosition() + 0.5);
    m.clock.advance(2s);
    CHECK(m.player.calls.empty());
    m.party.play(20);
    m.clock.settle();
    CHECK(m.player.takeCalls() == Strings{"seek 20", "play"});
}

TEST_CASE("an empty queue pauses the player")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.party.item.reset();
    m.party.pause(0);
    m.clock.settle();
    CHECK(m.player.takeCalls() == Strings{"pause"});
    m.clock.advance(3s);
    CHECK(m.player.calls.empty());
    CHECK_FALSE(m.report().contains("itemId"));
    CHECK_FALSE(m.report()["loaded"].boolean(true));
}

TEST_CASE("reports keep the member present past the lease")
{
    Member m;
    m.party.play(10);
    m.party.item->duration = 600;
    REQUIRE(m.follow());
    const std::size_t before = m.party.heard("party.report").size();
    for (int second = 0; second < 150; ++second) {
        m.clock.advance(1s);
        m.party.endStaleLease();
    }
    CHECK(m.party.followDevice == kDevice);
    CHECK(m.party.heard("party.report").size() == before + 75);
    CHECK(m.report()["health"].string() == "in_sync");
    CHECK(std::abs(m.report()["drift"].number(1)) < 0.01);
}

TEST_CASE("a report says how far this device is from the party")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.player.moveTo(m.partyPosition() + 0.4);
    m.clock.advance(2s);
    CHECK(m.report()["health"].string() == "catching_up");
    CHECK(m.report()["drift"].number() > 0.3);
    m.player.wait(true);
    m.clock.advance(2s);
    CHECK(m.report()["health"].string() == "buffering");
}

TEST_CASE("a new connection leaves the device that follows alone")
{
    Member m;
    m.party.followDevice = "browser-1";
    REQUIRE(m.join());
    CHECK(partyModeName(m.playback->mode()) == "elsewhere");
    m.server.dropSockets();
    REQUIRE(m.clock.advanceUntil([&] { return m.party.heard("party.join").size() == 2; }));
    m.clock.advance(3s);
    CHECK(m.party.followDevice == "browser-1");
    CHECK(m.playback->mode() == PartyMode::Elsewhere);
    CHECK(m.party.heard("party.report").empty());
    CHECK(m.player.calls.empty());
}

TEST_CASE("playback goes on while the connection is lost")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.server.dropSockets();
    m.clock.settle();
    CHECK_FALSE(m.client->isConnected());
    CHECK(m.playback->mode() == PartyMode::Following);
    CHECK(m.authority.owner() == Owner::Party);
    REQUIRE(m.clock.advanceUntil([&] { return m.party.heard("party.join").size() == 3; }));
    m.clock.advance(3s);
    CHECK_FALSE(m.party.last("party.join").contains("deviceId"));
    CHECK(m.playback->mode() == PartyMode::Following);
    CHECK_FALSE(m.player.did("release"));
    CHECK_FALSE(m.player.did("load song-1"));
}

TEST_CASE("another device that takes over ends playback here")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.party.followDevice = "browser-1";
    m.party.push();
    m.clock.settle();
    CHECK(m.playback->mode() == PartyMode::Elsewhere);
    CHECK(m.authority.owner() == Owner::Local);
    CHECK(m.player.takeCalls() == Strings{"release"});
    const std::size_t reports = m.party.heard("party.report").size();
    m.clock.advance(10s);
    CHECK(m.player.calls.empty());
    CHECK(m.party.heard("party.report").size() == reports);
}

TEST_CASE("entering another party changes over to it")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.party.id = "partySaturday00000002";
    m.party.kind = "watch_party";
    m.party.setItem({.id = "item-7", .mediaId = "film-7", .title = "Arrival"});
    m.party.followDevice.clear();
    m.playback->enter(m.party.id);
    m.clock.settle();
    CHECK(m.playback->mode() == PartyMode::Following);
    CHECK(m.party.last("party.join")["deviceId"].string() == kDevice);
    CHECK(m.player.did("release"));
    CHECK(m.player.did("load film-7"));
    CHECK(m.player.media.kind == PartyMediaKind::Video);
    CHECK(m.authority.owner() == Owner::Party);
}

TEST_CASE("controls move the party for a member with control")
{
    Member m;
    m.party.controlShared = true;
    m.party.play(10);
    REQUIRE(m.follow());
    CHECK(m.authority.hasControl());
    const auto sent = [&m] {
        m.clock.settle();
        const Json command = m.party.last("party.command");
        return command["action"].string() + ' ' + command["position"].dump();
    };
    CHECK(m.offer(Action::Seek, 90));
    CHECK(sent() == "seek 90");
    CHECK(m.player.did("seek 90"));
    CHECK(m.offer(Action::TogglePause));
    CHECK(sent() == "pause null");
    CHECK(m.player.state().paused);
    CHECK(m.offer(Action::TogglePause));
    CHECK(sent() == "play null");
    CHECK(m.offer(Action::Pause));
    CHECK(sent() == "pause null");
    CHECK(m.offer(Action::Play));
    CHECK(sent() == "play null");
    CHECK(m.offer(Action::Previous));
    CHECK(sent() == "seek 0");
    CHECK(m.offer(Action::Seek, -4));
    CHECK(sent() == "seek 0");
    CHECK(m.offer(Action::Next));
    CHECK(sent() == "skip null");
    CHECK(m.offer(Action::Seek, std::nan("")));
    CHECK(sent() == "skip null");
    CHECK(m.offer(Action::Volume, 0.4));
    CHECK(m.player.volume == 0.4);
    CHECK(m.playback->mode() == PartyMode::Following);
    CHECK(m.party.memberState == "following");
    // The listener's own queue is not the party's.
    CHECK_FALSE(m.offer(Action::Queue));
}

TEST_CASE("a seek without control steps the member out and leaves the party alone")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    CHECK_FALSE(m.authority.hasControl());
    const WallTime anchor = *m.party.anchorAt;
    CHECK(m.offer(Action::Seek, 90));
    CHECK(m.playback->mode() == PartyMode::SteppedOut);
    CHECK(m.playback->playsHere());
    CHECK(m.player.takeCalls() == Strings{"pause", "seek 90"});
    m.clock.settle();
    CHECK(m.party.memberState == "stepped_out");
    CHECK(m.party.heard("party.command").empty());
    CHECK(m.party.anchorAt == anchor);
    CHECK(m.party.playbackState == "playing");

    // Out of the party, the controls are this device's own.
    CHECK(m.offer(Action::Play));
    CHECK(m.offer(Action::Seek, 20));
    m.clock.advance(3s);
    CHECK(m.player.takeCalls() == Strings{"play", "seek 20"});
    CHECK_FALSE(m.report().contains("drift"));
    CHECK(m.report()["position"].number() > 20);

    m.playback->backToParty();
    CHECK(m.playback->mode() == PartyMode::Following);
    CHECK(m.player.takeCalls() == Strings{"seek " + Json(m.partyPosition()).dump(), "play"});
    m.clock.settle();
    CHECK(m.party.memberState == "following");
    CHECK(m.playback->mode() == PartyMode::Following);
}

TEST_CASE("play without control goes on alone")
{
    Member m;
    m.party.pause(10);
    REQUIRE(m.follow());
    CHECK(m.offer(Action::TogglePause));
    CHECK(m.playback->mode() == PartyMode::SteppedOut);
    CHECK(m.player.takeCalls() == Strings{"pause", "play"});
    CHECK(m.offer(Action::TogglePause));
    CHECK(m.player.takeCalls() == Strings{"pause"});
    CHECK(m.offer(Action::Previous));
    CHECK(m.player.takeCalls() == Strings{"seek 0"});
    m.clock.settle();
    CHECK(m.party.heard("party.command").empty());
    CHECK(m.party.heard("party.step").size() == 1);
}

TEST_CASE("a skip without control ends with the reason")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    CHECK(m.offer(Action::Next));
    CHECK(m.messages == Strings{"info: Only the host can skip while shared control is off."});
    CHECK(m.playback->mode() == PartyMode::Following);
    m.clock.settle();
    CHECK(m.party.heard("party.command").empty());
}

TEST_CASE("control that the host takes back reaches the players' owner")
{
    Member m;
    m.party.controlShared = true;
    REQUIRE(m.follow());
    REQUIRE(m.authority.hasControl());
    m.party.controlShared = false;
    m.party.push();
    m.clock.settle();
    CHECK_FALSE(m.authority.hasControl());
}

TEST_CASE("a state from before a step out or back changes nothing")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.playback->stepOut();
    CHECK(m.player.takeCalls() == Strings{"pause"});
    // The server has not seen the request when it sends this.
    m.party.push();
    REQUIRE(m.clock.advanceUntil([&] { return m.party.memberState == "stepped_out"; }));
    m.clock.settle();
    CHECK(m.playback->mode() == PartyMode::SteppedOut);
    m.playback->backToParty();
    m.party.push();
    m.clock.settle();
    CHECK(m.playback->mode() == PartyMode::Following);

    // Once the server has confirmed a step, the next one may come from elsewhere.
    m.party.memberState = "stepped_out";
    m.party.push();
    m.clock.settle();
    CHECK(m.playback->mode() == PartyMode::SteppedOut);
}

TEST_CASE("leaving returns the players")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    int owners = 0;
    const Connection listener = m.authority.ownerChanged.connect([&] { ++owners; });
    m.playback->leave();
    CHECK(partyModeName(m.playback->mode()) == "idle");
    CHECK(m.authority.owner() == Owner::Local);
    CHECK(owners == 1);
    CHECK(m.player.takeCalls() == Strings{"release"});
    CHECK_FALSE(m.offer(Action::Play));
    CHECK(m.playback->artworkPath().empty());
    m.clock.settle();
    CHECK_FALSE(m.party.takesPart);
    CHECK(m.messages.empty());
}

TEST_CASE("a party that cannot be left says why and stays")
{
    Member m;
    REQUIRE(m.follow());
    m.socket.stop();
    m.client->handleSessionEnded();
    m.party.down = true;
    m.playback->leave();
    m.clock.settle();
    CHECK(m.messages == Strings{"error: Down."});
    CHECK(m.playback->mode() == PartyMode::Following);
}

TEST_CASE("the start of something else is held beside a party")
{
    Member m;
    m.party.followDevice = "browser-1";
    REQUIRE(m.join());
    int changes = 0;
    const Connection listener = m.playback->pendingStartChanged.connect([&] { ++changes; });
    CHECK_FALSE(m.playback->pendingStart());
    CHECK(m.authority.offer(album({"a", "b", "c"}, 1)));
    CHECK(changes == 1);
    CHECK(m.playback->pendingStart() == PartyPendingStart{.title = "Title b", .kind = "song", .addable = true});
    // Everything else goes to whoever owns playback.
    CHECK_FALSE(m.offer(Action::Pause));
    // Removing the current track of the own queue loads the next one, which is no start.
    PlaybackIntent edit = album({"a", "c"}, 1);
    edit.keepState = true;
    CHECK_FALSE(m.authority.offer(edit));

    SUBCASE("cancelling drops it")
    {
        m.playback->resolvePendingStart(PartyStartChoice::Cancel);
        CHECK_FALSE(m.playback->pendingStart());
        CHECK(changes == 2);
        m.clock.settle();
        CHECK(m.started.empty());
        CHECK(m.messages.empty());
        CHECK(m.playback->mode() == PartyMode::Elsewhere);
        m.playback->resolvePendingStart(PartyStartChoice::Leave);
        CHECK(m.playback->mode() == PartyMode::Elsewhere);
    }
    SUBCASE("adding gives the party the song and those after it")
    {
        m.playback->resolvePendingStart(PartyStartChoice::Add);
        m.clock.settle();
        CHECK(m.messages == Strings{"info: Added 2 songs to the party"});
        CHECK(m.party.added == std::vector{Json::object({{"type", "song"}, {"id", "b"}}), Json::object({{"type", "song"}, {"id", "c"}})});
        CHECK(m.started.empty());
        CHECK(m.playback->mode() == PartyMode::Elsewhere);
    }
    SUBCASE("adding that fails says why")
    {
        m.party.down = true;
        m.playback->resolvePendingStart(PartyStartChoice::Add);
        m.clock.settle();
        CHECK(m.messages == Strings{"error: Down."});
    }
    SUBCASE("leaving starts it")
    {
        m.playback->resolvePendingStart(PartyStartChoice::Leave);
        CHECK(m.playback->mode() == PartyMode::Idle);
        m.clock.settle();
        REQUIRE(m.started.size() == 1);
        CHECK(m.started.front().index == 1);
        CHECK(m.started.front().tracks.size() == 3);
        CHECK_FALSE(m.party.takesPart);
    }
    SUBCASE("the end of the party drops it")
    {
        m.party.takesPart = false;
        m.party.notice("party_ended");
        m.clock.settle();
        CHECK(m.playback->mode() == PartyMode::Idle);
        CHECK_FALSE(m.playback->pendingStart());
        CHECK(changes == 2);
        CHECK(m.started.empty());
        CHECK_FALSE(m.authority.offer(album({"a"}, 0)));
    }
}

TEST_CASE("what was held starts without a connection too")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.party.goOffline();
    m.clock.settle();
    CHECK(m.authority.offer(film("Arrival")));
    m.playback->resolvePendingStart(PartyStartChoice::Leave);
    m.clock.settle();
    CHECK(m.started.size() == 1);
    CHECK(m.messages.empty());
    CHECK(m.authority.owner() == Owner::Local);
    CHECK(m.party.takesPart);
    m.party.goOnline();
    m.clock.advance(1min);
    CHECK_FALSE(m.party.takesPart);
    CHECK(m.playback->mode() == PartyMode::Idle);
}

TEST_CASE("a jam holds a video but cannot take it")
{
    Member m;
    REQUIRE(m.follow());
    CHECK(m.authority.offer(film("Arrival")));
    CHECK(m.playback->pendingStart() == PartyPendingStart{.title = "Arrival", .kind = "video", .addable = false});
    CHECK(m.playback->mode() == PartyMode::Following);
    m.playback->resolvePendingStart(PartyStartChoice::Add);
    m.clock.settle();
    CHECK(m.party.added.empty());
}

TEST_CASE("a watch party takes a video")
{
    Member m("watch_party");
    CHECK(m.playback->artworkPath().empty());
    REQUIRE(m.follow());
    CHECK(m.playback->artworkPath() == "/api/party/sessions/partyFriday0000000001/items/item-1/artwork");
    CHECK(m.authority.offer(film()));
    m.playback->resolvePendingStart(PartyStartChoice::Add);
    m.clock.settle();
    CHECK(m.messages == Strings{"info: Added to the party"});
    CHECK(m.party.added == std::vector{Json::object({{"type", "video"}, {"id", "film"}})});
}

TEST_CASE("the own music behind a watch party is held too")
{
    Member m("watch_party");
    m.party.play(10);
    REQUIRE(m.follow());
    PlaybackIntent intent = album({"a"}, 0);
    for (const Action action : {Action::Play, Action::TogglePause, Action::Next, Action::Previous}) {
        intent.action = action;
        CHECK(m.authority.offer(intent));
        REQUIRE(m.playback->pendingStart());
        CHECK_FALSE(m.playback->pendingStart()->addable);
        m.playback->resolvePendingStart(PartyStartChoice::Cancel);
    }
    intent.action = Action::Volume;
    CHECK_FALSE(m.authority.offer(intent));
    m.clock.settle();
    CHECK(m.party.heard("party.command").empty());
    CHECK(m.playback->mode() == PartyMode::Following);
}

TEST_CASE("a failed load is repeated and told once")
{
    Member m;
    REQUIRE(m.join());
    CHECK(m.playback->playHere());
    m.clock.settle();
    CHECK(m.player.did("load song-1"));
    m.player.calls.clear();
    m.player.failLoad("party_no_stream_free");
    m.clock.settle();
    CHECK(m.messages == Strings{"error: No stream is free for this party. Try again when another member stops playing."});
    CHECK(m.report()["health"].string() == "no_stream");
    m.clock.advance(4750ms);
    CHECK(m.player.calls.empty());
    m.clock.advance(250ms);
    CHECK(m.player.takeCalls() == Strings{"load song-1"});
    // The same failure again is not told again; a retry does not wait.
    m.player.failLoad("party_no_stream_free");
    m.clock.settle();
    CHECK(m.messages.size() == 1);
    m.playback->retry();
    CHECK(m.player.takeCalls() == Strings{"load song-1"});
    m.player.failLoad();
    m.clock.settle();
    CHECK(m.messages.size() == 2);
    CHECK(m.messages.back() == "error: This party item could not be loaded here.");
    CHECK(m.report()["health"].string() == "buffering");
    m.playback->retry();
    m.player.finishLoad();
    m.clock.settle();
    CHECK(m.report()["health"].string() == "in_sync");
}

TEST_CASE("a load that fails tells the player's reason")
{
    Member m;
    REQUIRE(m.join());
    CHECK(m.playback->playHere());
    m.clock.settle();
    m.player.failLoad({}, "This stream did not start.");
    m.clock.settle();
    CHECK(m.messages == Strings{"error: This stream did not start."});
}

TEST_CASE("a step out without a connection reaches the server with the next one")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    m.party.goOffline();
    REQUIRE(m.clock.advanceUntil([&] { return !m.client->isConnected(); }));
    m.playback->stepOut();
    CHECK(m.playback->mode() == PartyMode::SteppedOut);
    SUBCASE("which then knows that the member plays alone")
    {
        m.party.goOnline();
        CHECK(m.clock.advanceUntil([&] { return m.party.memberState == "stepped_out"; }));
        m.clock.settle();
        CHECK(m.party.heard("party.step").size() == 1);
        CHECK(m.playback->mode() == PartyMode::SteppedOut);
        // The server's word counts again.
        m.party.memberState = "following";
        m.party.push();
        m.clock.settle();
        CHECK(m.playback->mode() == PartyMode::Following);
    }
    SUBCASE("unless the member came back before")
    {
        m.playback->backToParty();
        m.party.goOnline();
        REQUIRE(m.clock.advanceUntil([&] { return m.party.heard("party.return").size() == 1; }));
        CHECK(m.party.heard("party.step").empty());
        CHECK(m.playback->mode() == PartyMode::Following);
    }
    SUBCASE("unless another device plays for the member by then")
    {
        m.party.followDevice = "phone-1";
        m.party.goOnline();
        ++m.party.revision;
        REQUIRE(m.clock.advanceUntil([&] { return m.playback->mode() == PartyMode::Elsewhere; }));
        m.clock.advance(3s);
        CHECK(m.party.heard("party.step").empty());
        CHECK(m.party.memberState == "following");
    }
}

TEST_CASE("signing out gives the players back")
{
    Member m("watch_party");
    m.party.play(30);
    REQUIRE(m.follow());
    m.client->detach();
    CHECK(m.playback->mode() == PartyMode::Idle);
    CHECK(m.authority.owner() == Owner::Local);
    CHECK(m.player.takeCalls() == Strings{"release"});
}

TEST_CASE("a listener may end the playback")
{
    Member m;
    m.party.play(10);
    REQUIRE(m.follow());
    std::optional<Connection> listener;
    const auto end = [&] { m.playback.reset(); };

    SUBCASE("when the member steps out")
    {
        listener = m.playback->changed.connect(end);
        CHECK(m.offer(Action::Seek, 40));
    }
    SUBCASE("when the party moves")
    {
        listener = m.playback->changed.connect(end);
        m.party.play(90);
        m.clock.settle();
    }
    SUBCASE("when a load fails")
    {
        listener = m.playback->message.connect([&](const std::string &, PartyMessageKind) { end(); });
        m.player.failLoad();
        m.clock.settle();
    }
    SUBCASE("when a start is held")
    {
        listener = m.playback->pendingStartChanged.connect(end);
        CHECK(m.authority.offer(album({"a"}, 0)));
    }
    CHECK(m.playback == nullptr);
    CHECK(m.player.did("release"));
    CHECK(m.authority.owner() == Owner::Local);
    CHECK_FALSE(m.offer(Action::Play));
}
