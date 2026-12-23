#include "baander/client/playback/device_party_player.h"
#include "playback/device_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <chrono>
#include <cmath>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::FakePlaybackServer;
using test::WholeDevice;

namespace {

using Load = PartyPlayerState::Load;
using Strings = std::vector<std::string>;

bool isNear(double position, double expected)
{
    return std::abs(position - expected) < 1;
}

} // namespace

TEST_CASE("a jam plays beside the own queue, which comes back paused")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    f.musicPlayer.playTo(42);
    f.party.play(100);
    REQUIRE(f.followParty());
    CHECK(f.authority.owner() == PlaybackOwner::Party);
    REQUIRE(f.musicIs(MusicState::Playing));
    CHECK(f.opened(f.musicPlayer) == "song-9");
    CHECK(isNear(f.partyPlayer.state().position, 101));
    CHECK(f.queued() == Strings{"s1", "s2"});
    // The account's session hears of none of it.
    CHECK(f.server.queue == Json::array({"s1", "s2"}));
    CHECK(f.server.media["publicId"].string() == "s1");

    f.partyPlayback.leave();
    REQUIRE(f.until([&] { return f.partyPlayback.mode() == PartyMode::Idle; }));
    REQUIRE(f.musicIs(MusicState::Paused));
    CHECK(f.music.currentIndex() == 0);
    CHECK(f.music.position() == 42);
    CHECK(f.partyPlayer.state().load == Load::None);
}

TEST_CASE("a party names a song that the member's library lacks")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.party.setItem({.id = "item-2", .mediaId = "gone-1", .title = "Waterloo", .duration = 180});
    REQUIRE(f.followParty());
    CHECK(f.music.currentTrack()["title"].string() == "Waterloo");
    CHECK(f.music.currentTrack()["artistName"].string() == "ABBA");
    CHECK(f.music.duration() == 180);
}

TEST_CASE("the song before stops while the next one is looked up")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.party.play(20);
    REQUIRE(f.followParty());
    REQUIRE(f.musicIs(MusicState::Playing));
    std::vector<MusicState> states;
    const auto party = f.server.intercept;
    f.server.intercept = [&](const FakePlaybackServer::Request &request) {
        if (request.path == "/api/songs/") states.push_back(f.music.state());
        return party(request);
    };
    f.party.setItem({.id = "item-2", .mediaId = "song-10", .title = "Fernando"});
    f.party.play(0);
    REQUIRE(f.until([&] { return f.opened(f.musicPlayer) == "song-10"; }));
    CHECK(states == std::vector{MusicState::Paused});
    CHECK(f.musicIs(MusicState::Playing));
}

TEST_CASE("a song that is looked up when the party moves on is not played")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.followParty());
    const auto party = f.server.intercept;
    f.server.intercept = [&](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        if (request.path != "/api/songs/") return party(request);
        return FakePlaybackServer::Reply{.status = 503, .body = {}, .delay = 2s};
    };
    f.party.setItem({.id = "item-2", .mediaId = "song-10", .title = "Fernando"});
    f.party.push();
    f.clock.advance(1s);
    CHECK(f.partyPlayer.state().load == Load::Loading);
    f.party.setItem({.id = "item-3", .mediaId = "song-11", .title = "Chiquitita"});
    f.party.push();
    CHECK(f.until([&] { return f.opened(f.musicPlayer) == "song-11"; }));
    CHECK_FALSE(std::ranges::any_of(f.musicPlayer.opens, [](const PlayerItem &item) { return item.url.ends_with("/song-10"); }));
}

TEST_CASE("the party may seek while its song is looked up, which leaves the own song alone")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1"}));
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    f.musicPlayer.playTo(42);
    const auto party = f.server.intercept;
    f.server.intercept = [&](const FakePlaybackServer::Request &request) -> std::optional<FakePlaybackServer::Reply> {
        if (request.path != "/api/songs/") return party(request);
        return FakePlaybackServer::Reply{.status = 503, .body = {}, .delay = 2s};
    };
    f.partyPlayer.load({.party = f.party.id, .mediaId = "song-10", .title = "Fernando"}, 5);
    f.clock.advance(1s);
    REQUIRE(f.partyPlayer.state().load == Load::Loading);
    f.partyPlayer.seek(30);
    CHECK(f.music.position() == 42);
    REQUIRE(f.until([&] { return f.opened(f.musicPlayer) == "song-10"; }));
    CHECK(isNear(f.musicPlayer.opens.back().start, 30));
}

TEST_CASE("a song that ended plays again when the party goes back")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.party.play(179);
    REQUIRE(f.followParty());
    REQUIRE(f.musicIs(MusicState::Playing));
    f.clock.advance(1s);
    f.musicPlayer.playTo(200);
    f.musicPlayer.end();
    REQUIRE(f.until([&] { return f.party.last("party.report")["ended"].boolean(); }));
    CHECK(f.partyPlayer.state().paused);

    f.party.play(10);
    CHECK(f.until([&] { return !f.party.last("party.report")["ended"].boolean(); }));
    CHECK(f.musicIs(MusicState::Playing));
    CHECK(isNear(f.musicPlayer.opens.back().start, 10));
}

TEST_CASE("a watch party's video follows the party in front of the own music")
{
    WholeDevice f("watch_party");
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1"}));
    f.party.play(30);
    REQUIRE(f.followParty());
    REQUIRE(f.videoIs(VideoState::Playing));
    CHECK(f.music.state() == MusicState::Paused);
    CHECK(f.deliveries.back()["party"].string() == f.party.id);
    f.party.play(150);
    CHECK(f.until([&] { return isNear(f.video.playhead(), 150.5); }));
    f.party.pause(152);
    CHECK(f.until([&] { return f.video.isPaused() && f.video.playhead() == 152; }));

    f.partyPlayer.setSpeed(1.05);
    CHECK(f.videoPlayer.speed == 1.05);
    f.partyPlayer.setVolume(0.5);
    CHECK(f.video.volume() == 0.5);
    CHECK(f.music.volume() == 1);
}

TEST_CASE("a party ends the video and the radio station of the listener")
{
    WholeDevice f;
    REQUIRE(f.join());
    SUBCASE("a video")
    {
        f.coordinator.playVideo(f.film());
        REQUIRE(f.videoIs(VideoState::Playing));
    }
    SUBCASE("a radio station")
    {
        REQUIRE(f.radio.play(f.station()));
        REQUIRE(f.musicIs(MusicState::Playing));
    }
    REQUIRE(f.followParty());
    CHECK(f.video.state() == VideoState::Idle);
    CHECK_FALSE(f.coordinator.isVideoOpen());
    CHECK(f.radio.station().isNull());
    CHECK(f.opened(f.musicPlayer) == "song-9");
}

TEST_CASE("a refused stream reaches the party with its reason")
{
    WholeDevice f("watch_party");
    REQUIRE(f.join());
    f.data["/api/stream/delivery"] = {.status = 503, .body = Json::object({{"error", Json::object({
        {"message", "All streams are in use."}, {"details", Json::object({{"reason", "party_no_stream_free"}})}})}})};
    Strings messages;
    const Connection told = f.partyPlayback.message.connect([&](const std::string &text, PartyMessageKind) { messages.push_back(text); });
    f.party.takesPart = true;
    f.parties.follow(f.party.id);
    REQUIRE(f.until([&] { return !f.parties.state().isNull(); }));
    REQUIRE(f.partyPlayback.playHere());
    REQUIRE(f.until([&] { return !messages.empty(); }));
    CHECK(f.partyPlayer.state().load == Load::Failed);
    CHECK(f.partyPlayer.state().refusal == "party_no_stream_free");
    CHECK(f.partyPlayer.state().error == f.video.errorMessage());
    CHECK(messages == Strings{"No stream is free for this party. Try again when another member stops playing."});
}

TEST_CASE("the other device pauses for the party and is controlled again after it")
{
    WholeDevice f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"s1"}, 0, 10);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.session.isRemote(); }));
    f.party.play(20);
    REQUIRE(f.followParty());
    CHECK(f.until([&] { return f.server.device("Kitchen").observed == "paused"; }));
    CHECK(f.authority.owner() == PlaybackOwner::Party);

    f.partyPlayback.leave();
    REQUIRE(f.until([&] { return f.authority.owner() == PlaybackOwner::Remote; }));
    CHECK(f.music.state() == MusicState::Idle);
    f.music.togglePause();
    CHECK(f.until([&] { return f.server.device("Kitchen").observed == "playing"; }));
}
