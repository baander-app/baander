#include "baander/client/playback/now_playing.h"

#include "playback/device_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <string>
#include <vector>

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

TEST_CASE("a song says that it waits, that it is being connected again, and why it stopped")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1"}));
    REQUIRE(f.until([&] { return f.item().playing && !f.item().waiting; }));
    f.musicPlayer.handlers().waitingChanged(f.musicPlayer.currentId(), true);
    CHECK(f.until([&] { return f.item().waiting; }));
    CHECK(f.item().playing);
    CHECK_FALSE(f.item().reconnecting);
    f.musicPlayer.handlers().waitingChanged(f.musicPlayer.currentId(), false);
    CHECK(f.until([&] { return !f.item().waiting; }));

    f.data["/live"] = {.status = 503, .body = {}};
    f.musicPlayer.end(PlayerEnd::Failed);
    CHECK(f.until([&] { return f.item().reconnecting; }));
    CHECK(f.item().playing);
    CHECK(f.item().waiting);
    CHECK(f.item().message.empty());
    REQUIRE(f.clock.advanceUntil([&] { return !f.item().playing; }, 3min));
    CHECK(f.item().message == "Playback was interrupted and could not reconnect. Press play to try again.");
    CHECK_FALSE(f.item().reconnecting);
    CHECK_FALSE(f.item().waiting);

    // None of it is about another device.
    f.server.playOn("Kitchen", {"song-1"}, 0, 10);
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));
    CHECK(f.item().message.empty());
}

TEST_CASE("a station says why it stopped once all of its streams have failed")
{
    Fixture f;
    f.use(true);
    std::vector<std::string> messages;
    f.scope.connect(f.now.changed, [&] { messages.push_back(f.item().message); });
    f.musicPlayer.opening = test::FakePlayer::Opening::NeverAnswers;
    Json station = f.station();
    station.set("streams", Json::array({Json::object({{"url", "https://radio.baander.app/1"}}), Json::object({{"url", "https://radio.baander.app/2"}})}));
    REQUIRE(f.radio.play(station));
    REQUIRE(f.until([&] { return f.item().waiting; }));
    f.musicPlayer.end(PlayerEnd::Failed);
    f.clock.settle();
    REQUIRE(f.musicPlayer.opens.size() == 2);
    CHECK(f.item().waiting);
    CHECK(std::ranges::count(messages, std::string()) == std::ssize(messages));
    f.musicPlayer.end(PlayerEnd::Failed);
    CHECK(f.until([&] { return !f.item().waiting; }));
    CHECK(f.item().message == "The radio stream could not be played.");
    CHECK_FALSE(f.item().playing);
}

TEST_CASE("a film plays at the full level of a telephone")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    f.music.setLocalPlayback(true, "mobile");
    f.coordinator.playVideo(f.film());
    REQUIRE(f.videoIs(VideoState::Playing));
    REQUIRE(f.shows("Arrival"));
    f.now.setVolume(0.2);
    CHECK(f.videoPlayer.volume == 1);
    CHECK(f.item().volume == 1);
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

TEST_CASE("a cleared queue comes back and goes on where it was")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    REQUIRE(f.playSongs({"s1", "s2", "s3"}, 1));
    f.music.toggleShuffle();
    const QueueState before = f.queue.state();
    f.musicPlayer.playTo(42);
    f.clock.settle();
    const int plays = f.asked("/api/activity/play");
    CHECK_FALSE(f.now.canUndoClear());
    CHECK_FALSE(f.now.undoClearQueue());

    f.now.clearQueue();
    CHECK(f.queued().empty());
    CHECK(f.music.state() == MusicState::Idle);
    CHECK(f.now.canUndoClear());
    REQUIRE(f.until([&] { return f.item().kind == Kind::None; }));

    CHECK(f.now.undoClearQueue());
    CHECK_FALSE(f.now.canUndoClear());
    REQUIRE(f.musicIs(MusicState::Playing));
    CHECK(f.queue.state() == before);
    CHECK(f.musicPlayer.current().start == 42);
    f.clock.settle();
    // It is the same play as before.
    CHECK(f.asked("/api/activity/play") == plays);
}

TEST_CASE("a cleared queue comes back paused or unplayed when it was")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.musicPlayer.playTo(42);
    f.now.pause();
    f.now.clearQueue();
    CHECK(f.now.undoClearQueue());
    CHECK(f.music.state() == MusicState::Paused);
    CHECK(f.now.position() == 42);

    f.music.stop();
    f.now.clearQueue();
    CHECK(f.now.undoClearQueue());
    CHECK(f.queued() == std::vector<std::string>{"s1", "s2"});
    CHECK(f.music.state() == MusicState::Idle);
}

TEST_CASE("a cleared queue does not come back over another one or in another account")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.now.clearQueue();
    REQUIRE(f.playSongs({"s3"}));
    CHECK_FALSE(f.now.canUndoClear());
    CHECK_FALSE(f.now.undoClearQueue());
    CHECK(f.queued() == std::vector<std::string>{"s3"});

    f.now.clearQueue();
    REQUIRE(f.now.canUndoClear());
    f.clock.settle();
    f.changes = 0;
    PlaybackAccount other = f.account();
    other.name = "https://music.baander.app bo";
    other.user = "bo";
    f.coordinator.setAccount(other);
    CHECK_FALSE(f.now.canUndoClear());
    f.clock.settle();
    CHECK(f.changes == 1);
    CHECK_FALSE(f.now.undoClearQueue());
    CHECK(f.queued().empty());

    f.coordinator.setAccount(f.account());
    f.clock.settle();
    CHECK_FALSE(f.now.canUndoClear());
    CHECK(f.changes == 1);
}

TEST_CASE("a cleared queue comes back with the shuffle of now")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    bool shuffled = false;
    SUBCASE("turned on since") {}
    SUBCASE("turned off since")
    {
        shuffled = true;
        f.music.toggleShuffle();
    }
    REQUIRE(f.playSongs({"s1", "s2", "s3"}, 1));
    f.now.clearQueue();
    f.music.toggleShuffle();
    CHECK(f.now.undoClearQueue());
    CHECK(f.queued() == std::vector<std::string>{"s1", "s2", "s3"});
    CHECK(f.queue.state().currentIndex == 1);
    CHECK(f.queue.state().shuffleOrder.size() == (shuffled ? 0 : 3));
}

TEST_CASE("a cleared queue comes back beside what plays now")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.now.clearQueue();
    SUBCASE("a station")
    {
        REQUIRE(f.radio.play(f.station()));
        REQUIRE(f.shows("Radio Eins"));
        CHECK(f.now.undoClearQueue());
        f.clock.settle();
        CHECK(f.item().title == "Radio Eins");
        CHECK(f.item().playing);
    }
    SUBCASE("a film")
    {
        f.coordinator.playVideo(f.film());
        REQUIRE(f.videoIs(VideoState::Playing));
        CHECK(f.now.undoClearQueue());
        f.clock.settle();
        CHECK(f.video.state() == VideoState::Playing);
        CHECK(f.music.state() == MusicState::Idle);
    }
    CHECK(f.queued() == std::vector<std::string>{"s1", "s2"});
}

TEST_CASE("a cleared queue comes back behind a party")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.now.clearQueue();
    REQUIRE(f.until([&] { return f.now.canUndoClear(); }));
    REQUIRE(f.followParty());
    REQUIRE(f.shows("Title song-9"));
    f.clock.settle();
    const std::string source = f.musicPlayer.current().url;
    CHECK(f.now.undoClearQueue());
    f.clock.settle();
    CHECK(f.queued() == std::vector<std::string>{"s1", "s2"});
    CHECK(f.item().title == "Title song-9");
    CHECK(f.musicPlayer.current().url == source);
}

TEST_CASE("a cleared queue that played beside a party goes on without a question")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.party.takesPart = true;
    f.parties.follow(f.party.id);
    REQUIRE(f.until([&] { return f.partyPlayback.mode() == PartyMode::Standby; }));
    f.now.clearQueue();
    CHECK(f.now.undoClearQueue());
    CHECK_FALSE(f.partyPlayback.pendingStart());
    CHECK(f.musicIs(MusicState::Playing));
    CHECK(f.queued() == std::vector<std::string>{"s1", "s2"});
}

TEST_CASE("the queue of another device is cleared and put back there")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 1, 30);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));

    f.now.clearQueue();
    // The other device has not done it yet.
    CHECK_FALSE(f.now.canUndoClear());
    REQUIRE(f.until([&] { return f.now.canUndoClear(); }));
    CHECK(f.queued().empty());
    CHECK(f.server.queue.items().empty());
    CHECK(f.server.device("Kitchen").observed == "stopped");

    CHECK(f.now.undoClearQueue());
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));
    CHECK(f.queued() == std::vector<std::string>{"song-1", "song-2"});
    CHECK(f.item().id == "song-2");
    CHECK(f.now.position() >= 30);
    CHECK(f.server.device("Kitchen").observed == "playing");
    CHECK(f.music.state() == MusicState::Idle);
}

TEST_CASE("the queue of another device comes back as it was before the first of two clears")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 1, 30);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));
    int clears = 0;
    // The other device has stopped, and its queue is still there.
    f.scope.connect(f.session.changed, [&] {
        if (clears > 0 || f.session.isPlaying() || f.queued().size() != 2) return;
        ++clears;
        f.now.clearQueue();
    });
    f.now.clearQueue();
    REQUIRE(f.until([&] { return f.now.canUndoClear(); }));
    REQUIRE(clears == 1);
    f.clock.settle();
    CHECK(f.now.undoClearQueue());
    CHECK(f.until([&] { return f.item().remote && f.item().playing; }));
    CHECK(f.item().id == "song-2");
}

TEST_CASE("the queue of another device comes back paused when it was, also after a film there")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 1, 30);
    f.server.desired = "paused";
    f.server.device("Kitchen").observed = "paused";
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.item().remote && f.queued().size() == 2; }));
    f.now.clearQueue();
    REQUIRE(f.until([&] { return f.now.canUndoClear(); }));
    SUBCASE("without one") {}
    SUBCASE("with one that was stopped")
    {
        f.server.media = Json::object({{"kind", "video"}, {"publicId", "video-1"},
                                       {"viewing", Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}})}});
        ++f.server.revision;
        f.server.setAvailable("Kitchen", true);
        REQUIRE(f.until([&] { return f.session.remoteKind() == "video"; }));
    }
    CHECK(f.now.undoClearQueue());
    REQUIRE(f.until([&] { return f.queued().size() == 2; }));
    f.clock.settle();
    CHECK(f.item().id == "song-2");
    CHECK(f.server.desired == "paused");
    CHECK(f.now.position() == 30);
}

TEST_CASE("a book on another device is shown with its length and at its pace")
{
    Fixture f;
    f.coordinator.setAccount(f.account());
    f.server.addDevice("Kitchen").capabilities = Json::array({"song", "video", "spoken"});
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 1, 3600);
    f.server.media = Json::object({{"kind", "spoken"}, {"publicId", "book-1"}});
    f.server.rate = 3;
    ++f.server.revision;
    REQUIRE(f.join());
    REQUIRE(f.shows("The Lighthouse Keeper"));
    CHECK(f.item() == PlayingItem{.kind = Kind::Spoken, .id = "book-1", .title = "The Lighthouse Keeper", .subtitle = "Ellen Winther",
                                  .chapterLength = 7200, .artworkUrl = "/api/images/cover-1/file", .remote = true, .playing = true,
                                  .duration = 7200, .volume = 1, .rate = 3, .canSkip = false, .canSeek = true});
    CHECK(toJson(f.item())["kind"].string() == "spoken");
    const double before = f.now.position();
    const int jumps = f.jumps;
    f.clock.advance(10s);
    CHECK(f.now.position() == doctest::Approx(before + 30));
    CHECK(f.jumps == jumps);
}

TEST_CASE("the other devices learn that the queue here was cleared and that it came back")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}, 1));
    REQUIRE(f.until([&] { return f.server.clientIsActive() && f.server.queue.size() == 2; }));
    bool plays = false;
    double position = 0;
    SUBCASE("while it plays") { plays = true; }
    SUBCASE("while it is paused")
    {
        position = 30;
        f.musicPlayer.playTo(position);
        f.now.pause();
        REQUIRE(f.until([&] { return f.server.desired == "paused"; }));
    }
    SUBCASE("after it was stopped")
    {
        f.music.stop();
        REQUIRE(f.until([&] { return f.server.active.empty(); }));
    }
    SUBCASE("beside a film")
    {
        f.coordinator.playVideo(f.film());
        REQUIRE(f.until([&] { return f.server.media["kind"].string() == "video" && f.server.clientIsActive(); }));
        plays = true;
    }
    SUBCASE("beside a station")
    {
        REQUIRE(f.radio.play(f.station()));
        REQUIRE(f.until([&] { return f.server.active.empty(); }));
    }
    f.clock.advance(2s);
    f.now.clearQueue();
    CHECK(f.until([&] { return f.server.queue.empty(); }));
    f.clock.advance(2s);
    CHECK(f.now.undoClearQueue());
    CHECK(f.until([&] { return f.server.queue == Json::array({"s1", "s2"}); }));
    CHECK(f.server.index == 1);
    f.clock.advance(2s);
    CHECK(f.server.clientIsActive() == plays);
    CHECK((position == 0 || f.server.position == position));
    CHECK(f.queued() == std::vector<std::string>{"s1", "s2"});
}

TEST_CASE("a queue cleared here is not cleared for a device that has chosen another since")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.until([&] { return f.server.clientIsActive() && f.server.queue.size() == 2; }));
    const auto kitchenPlayed = [&] {
        f.server.addDevice("Kitchen");
        f.server.playOn("Kitchen", {"song-1", "song-2"}, 0, 30);
        f.server.active.clear();
        ++f.server.revision;
    };
    SUBCASE("without a connection")
    {
        f.server.dropSockets();
        f.clock.settle();
        REQUIRE_FALSE(f.session.isConnected());
        f.now.clearQueue();
        kitchenPlayed();
        REQUIRE(f.until([&] { return f.session.isConnected(); }));
    }
    SUBCASE("while the request was on its way")
    {
        bool first = true;
        f.server.intercept = [&](const auto &request) -> std::optional<test::FakePlaybackServer::Reply> {
            if (request.path != "/api/session/control" || !std::exchange(first, false)) return std::nullopt;
            kitchenPlayed();
            return test::FakePlaybackServer::refusal(409, "Playback revision conflict.");
        };
        f.now.clearQueue();
        REQUIRE(f.until([&] { return !first; }));
    }
    f.clock.advance(10s);
    CHECK(f.server.queue == Json::array({"song-1", "song-2"}));
}

TEST_CASE("a queue cleared without a connection is cleared for the other devices with the next one")
{
    Fixture f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.until([&] { return f.server.clientIsActive() && f.server.queue.size() == 2; }));
    f.server.dropSockets();
    f.clock.settle();
    f.now.clearQueue();
    CHECK(f.until([&] { return f.session.isConnected() && f.server.queue.empty(); }));
}

TEST_CASE("the queue of another device stays as it is when playback there ends")
{
    Fixture f;
    bool cleared = false;
    REQUIRE(f.join());
    SUBCASE("with none here") {}
    SUBCASE("with one here")
    {
        cleared = true;
        REQUIRE(f.playSongs({"s1", "s2"}));
        REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
        f.music.stop();
        REQUIRE(f.until([&] { return f.server.active.empty(); }));
    }
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 0, 30);
    REQUIRE(f.until([&] { return f.item().remote && f.queued().size() == 2; }));
    f.server.active.clear();
    if (cleared) f.server.queue = Json::array();
    ++f.server.revision;
    f.server.push();
    REQUIRE(f.until([&] { return !f.session.isRemote(); }));
    f.clock.advance(10s);
    CHECK(f.queued() == (cleared ? std::vector<std::string>{"s1", "s2"} : std::vector<std::string>{}));
    CHECK(f.server.queue == (cleared ? Json::array() : Json::array({"song-1", "song-2"})));
}

TEST_CASE("a refused clear offers nothing to undo")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 0, 10);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));
    f.server.intercept = [](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (request.path != "/api/session/control") return std::nullopt;
        return test::FakePlaybackServer::refusal(422, "Not now.");
    };
    f.now.clearQueue();
    REQUIRE(f.until([&] { return !f.session.message().empty(); }));
    f.server.intercept = {};
    CHECK(f.queued().size() == 2);

    // Somebody else empties it later.
    f.server.queue = Json::array();
    f.server.desired = "stopped";
    f.server.device("Kitchen").observed = "stopped";
    ++f.server.revision;
    f.server.setAvailable("Kitchen", true);
    REQUIRE(f.until([&] { return f.queued().empty(); }));
    CHECK_FALSE(f.now.canUndoClear());
}

TEST_CASE("a refused undo can be asked again")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 0, 10);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.item().remote && f.item().playing; }));
    f.now.clearQueue();
    REQUIRE(f.until([&] { return f.now.canUndoClear(); }));
    f.server.intercept = [](const test::FakePlaybackServer::Request &request) -> std::optional<test::FakePlaybackServer::Reply> {
        if (request.path != "/api/session/control") return std::nullopt;
        return test::FakePlaybackServer::refusal(422, "Not now.");
    };
    CHECK(f.now.undoClearQueue());
    CHECK_FALSE(f.now.canUndoClear());
    REQUIRE(f.until([&] { return f.now.canUndoClear(); }));
    f.server.intercept = {};
    CHECK(f.now.undoClearQueue());
    REQUIRE(f.until([&] { return f.queued().size() == 2; }));
    CHECK_FALSE(f.now.canUndoClear());
}

TEST_CASE("clearing the music queue leaves the film of another device alone")
{
    Fixture f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"song-1", "song-2"}, 0, 10);
    f.server.media = Json::object({{"kind", "video"}, {"publicId", "video-1"},
                                   {"viewing", Json::object({{"titleKind", "movie"}, {"titleId", "movie-1"}})}});
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.item().remote && f.item().kind == Kind::Video && f.queued().size() == 2; }));
    f.now.clearQueue();
    REQUIRE(f.until([&] { return f.now.canUndoClear(); }));
    CHECK(f.server.device("Kitchen").observed == "playing");
    CHECK(f.now.undoClearQueue());
    REQUIRE(f.until([&] { return f.queued().size() == 2; }));
    f.clock.settle();
    CHECK(f.item().kind == Kind::Video);
    CHECK(f.server.device("Kitchen").observed == "playing");
}
