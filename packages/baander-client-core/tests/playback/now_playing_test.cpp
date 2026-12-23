#include "baander/client/playback/now_playing.h"

#include "playback/device_fixture.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Kind = PlayingItem::Kind;

struct Fixture : test::WholeDevice
{
    explicit Fixture(std::string partyKind = "jam") : WholeDevice(std::move(partyKind))
    {
        data["/api/movies/movie-1"] = {.status = 200, .body = Json::object({{"data", Json::object({{"title", "Arrival"}, {"posterUrl", "/api/images/poster/file"}})}})};
        scope.connect(now.jumped, [this] { ++jumps; });
        scope.connect(now.changed, [this] { ++changes; });
    }

    const PlayingItem &item() const { return now.item(); }
    bool shows(const std::string &title)
    {
        return until([&] { return item().title == title; });
    }

    int jumps = 0;
    int changes = 0;
    NowPlaying now{clock.loop, players, {.commands = commands, .session = session, .parties = parties, .partyPlayer = partyPlayer, .party = partyPlayback}, coordinator};
    Scope scope;
};

} // namespace

TEST_CASE("nothing plays and nothing can be done")
{
    Fixture f;
    CHECK(f.item() == PlayingItem{});
    CHECK(nameOf(f.item().kind).empty());
    f.now.next();
    f.now.seek(10);
    f.now.play();
    f.clock.advance(1s);
    CHECK(f.music.state() == MusicState::Idle);
    CHECK(f.changes == 0);
}

TEST_CASE("a song is shown and controlled")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.shows("The s1"));
    CHECK(f.item() == PlayingItem{.kind = Kind::Song, .id = "s1", .title = "The s1", .subtitle = "ABBA", .album = "Arrival",
                                  .artworkUrl = "/api/albums/album-1/cover?preset=small", .playing = true, .duration = f.item().duration, .volume = 1, .canSkip = true, .canSeek = true});
    CHECK(f.item().duration > 0);
    f.now.next();
    CHECK(f.shows("The s2"));
    f.now.pause();
    CHECK(f.until([&] { return !f.item().playing; }));
    CHECK(f.music.state() == MusicState::Paused);
    f.now.togglePause();
    CHECK(f.until([&] { return f.item().playing; }));
    f.now.seek(1'000'000);
    CHECK(f.now.position() == f.item().duration);
    f.now.seek(-5);
    CHECK(f.now.position() == 0);
    f.now.setVolume(0.4);
    CHECK(f.until([&] { return f.item().volume == 0.4; }));

    // The queue keeps its place when it is stopped.
    f.music.stop();
    CHECK(f.until([&] { return !f.item().playing; }));
    CHECK(f.item().title == "The s2");
    f.now.play();
    CHECK(f.until([&] { return f.item().playing; }));
}

TEST_CASE("a song that names its cover keeps it, and one without has none")
{
    Fixture f;
    Json song = f.tracks({"s1"}).front();
    f.queue.start("album", "Album", {song.set("artworkUrl", "/api/images/own/file")}, 0);
    REQUIRE(f.shows("The s1"));
    CHECK(f.item().artworkUrl == "/api/images/own/file");
    song = f.tracks({"s2"}).front();
    f.queue.start("album", "Album", {song.set("coverImage", nullptr)}, 0);
    REQUIRE(f.shows("The s2"));
    CHECK(f.item().artworkUrl.empty());
}

TEST_CASE("only a jump of the position is told")
{
    Fixture f;
    f.use(true);
    REQUIRE(f.playSongs({"s1"}));
    REQUIRE(f.shows("The s1"));
    f.jumps = 0;
    f.music.seek(f.now.position() + 0.5);
    CHECK(f.jumps == 0);
    f.music.seek(60);
    CHECK(f.jumps == 1);
    f.clock.advance(5s);
    CHECK(f.jumps == 1);
}

TEST_CASE("a station shows where it is from, and is live")
{
    Fixture f;
    f.use(true);
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.radio.play(f.station().set("country", "Germany")));
    REQUIRE(f.shows("Radio Eins"));
    REQUIRE(f.until([&] { return f.item().playing; }));
    CHECK(f.item().kind == Kind::Station);
    CHECK(f.item().subtitle == "Germany");
    CHECK(f.item().artworkUrl == "https://radio.baander.app/logo.png");
    CHECK(f.item().live);
    CHECK(f.item().duration == 0);
    CHECK_FALSE(f.item().canSkip);
    CHECK_FALSE(f.item().canSeek);
    f.now.next();
    f.now.seek(10);
    CHECK(f.item().title == "Radio Eins");
    f.now.pause();
    CHECK(f.until([&] { return !f.item().playing; }));

    // A stream that no station of the list belongs to.
    f.music.playRadio({.url = "https://radio.baander.app/other", .title = "Nova", .stationId = "station-2", .artworkUrl = {}});
    REQUIRE(f.shows("Nova"));
    CHECK(f.item().subtitle == "Radio");
}

TEST_CASE("a station whose streams have all failed is played again")
{
    Fixture f;
    f.use(true);
    f.musicPlayer.opening = test::FakePlayer::Opening::Fails;
    REQUIRE(f.radio.play(f.station()));
    REQUIRE(f.until([&] { return f.radio.state() == RadioPlayer::State::Failed; }));
    f.musicPlayer.opening = test::FakePlayer::Opening::Works;
    f.now.togglePause();
    CHECK(f.until([&] { return f.radio.state() == RadioPlayer::State::Playing; }));
}

TEST_CASE("a film is shown with its poster and comes before the music")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.coordinator.playVideo(f.film());
    REQUIRE(f.videoIs(VideoState::Playing));
    REQUIRE(f.until([&] { return !f.item().artworkUrl.empty(); }));
    // A film whose length nobody knows yet has no place to go to.
    CHECK_FALSE(f.item().canSeek);
    f.videoPlayer.reportDuration(7000);
    REQUIRE(f.until([&] { return f.item().canSeek; }));
    CHECK(f.item().duration == 7000);
    CHECK(f.item().kind == Kind::Video);
    CHECK(f.item().title == "Arrival");
    CHECK(f.item().subtitle == "Video");
    CHECK(f.item().artworkUrl == "/api/images/poster/file");
    CHECK_FALSE(f.item().canSkip);
    CHECK(f.asked("/api/movies/movie-1") == 1);
    f.now.seek(60);
    CHECK(f.video.position() == 60);
    f.now.pause();
    CHECK(f.until([&] { return !f.item().playing; }));
    CHECK(f.video.isPaused());

    // Closed, the queue is there again.
    f.coordinator.leaveVideo();
    REQUIRE(f.shows("The s1"));
    CHECK_FALSE(f.item().playing);
    CHECK(f.item().canSkip);
}

TEST_CASE("a song on another device is shown and controlled there")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 0, 10);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));
    CHECK(f.item().kind == Kind::Song);
    CHECK(f.item().id == "song-1");
    CHECK(f.now.position() >= 10);
    f.now.next();
    CHECK(f.until([&] { return f.server.index == 1 && !f.session.isBusy(); }));
    f.now.pause();
    CHECK(f.until([&] { return !f.item().playing; }));
    CHECK(f.server.device("Kitchen").observed == "paused");
    CHECK(f.music.state() == MusicState::Idle);

    // A station plays here, whatever the other device does.
    REQUIRE(f.radio.play(f.station()));
    CHECK(f.shows("Radio Eins"));
    CHECK_FALSE(f.item().remote);
}

TEST_CASE("a song on another device is shown after the queue here has ended")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}, 1));
    f.musicPlayer.playTo(199);
    f.musicPlayer.end();
    REQUIRE(f.musicIs(MusicState::Idle));
    f.server.playOn("Kitchen", {"song-1", "song-2", "song-3"}, 0, 10);
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));
    CHECK(f.item().id == "song-1");
}

TEST_CASE("a party that plays here is shown with the picture it has for its members")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.followParty());
    REQUIRE(f.shows("Title song-9"));
    CHECK(f.item().kind == Kind::Song);
    CHECK(f.item().artworkUrl == f.partyPlayback.artworkPath());
    CHECK_FALSE(f.item().artworkUrl.empty());
    CHECK(f.item().canSkip == f.parties.hasControl());
}

TEST_CASE("a film of a party has the party's picture")
{
    Fixture f("watch");
    REQUIRE(f.join());
    REQUIRE(f.followParty());
    REQUIRE(f.shows("Arrival"));
    CHECK(f.item().kind == Kind::Video);
    CHECK(f.item().artworkUrl == f.partyPlayback.artworkPath());
    // The film itself may be hidden from the member.
    CHECK(f.asked("/api/movies/movie-1") == 0);
}

TEST_CASE("without control over a party there is no seek and no skip")
{
    Fixture f;
    f.use(true);
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.shows("The s1"));
    f.authority.take(PlaybackOwner::Party, [](const PlaybackIntent &) { return true; });
    f.authority.setPartyControl(false);
    CHECK(f.until([&] { return !f.item().canSeek && !f.item().canSkip; }));
    f.authority.setPartyControl(true);
    CHECK(f.until([&] { return f.item().canSeek && f.item().canSkip; }));
}
