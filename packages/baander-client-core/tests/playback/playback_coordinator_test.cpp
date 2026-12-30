#include "baander/client/playback/playback_coordinator.h"
#include "playback/device_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <chrono>
#include <optional>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::FakePlaybackServer;
using test::WholeDevice;

namespace {

using Strings = std::vector<std::string>;

VideoRequest disc(const std::string &id = "video-1")
{
    VideoRequest request = WholeDevice::film(id);
    request.startPosition = 300;
    return request;
}

} // namespace

// One thing plays at a time

TEST_CASE("a film that starts stops the music and keeps its queue")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    f.coordinator.playVideo(f.film());
    CHECK(f.music.state() == MusicState::Idle);
    CHECK(f.queued() == Strings{"s1", "s2"});
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.coordinator.videoTitle() == "Arrival");
    CHECK(f.videoIs(VideoState::Playing));

    f.coordinator.playVideo({});
    CHECK(f.video.state() == VideoState::Playing);
}

TEST_CASE("music that starts ends a film")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.coordinator.playVideo(f.film());
    SUBCASE("that plays")
    {
        REQUIRE(f.videoIs(VideoState::Playing));
        f.videoPlayer.playTo(40);
        REQUIRE(f.playSongs({"s1"}));
        CHECK(f.reported.back().body["positionSeconds"].number() == 40);
    }
    SUBCASE("that still waits for the server") { REQUIRE(f.playSongs({"s1"})); }
    SUBCASE("also a radio station") { REQUIRE(f.radio.play(f.station())); }
    f.clock.advance(5s);
    CHECK(f.music.state() == MusicState::Playing);
    CHECK(f.video.state() == VideoState::Idle);
    CHECK_FALSE(f.coordinator.isVideoOpen());
}

TEST_CASE("a film ends a radio station")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.radio.play(f.station()));
    REQUIRE(f.musicIs(MusicState::Playing));
    f.coordinator.playVideo(f.film());
    CHECK(f.radio.station().isNull());
    CHECK(f.videoIs(VideoState::Playing));
}

// Books

TEST_CASE("a film ends a book and has its place reported, and a book ends a film")
{
    WholeDevice f;
    REQUIRE(f.join());
    OfflineReportQueue reports(f.api, [] { return false; });
    PlaybackAccount account = f.account();
    account.reports = &reports;
    f.coordinator.setAccount(account);
    f.coordinator.play({.action = PlaybackIntent::Action::Load, .media = spokenMedia("book-1"), .value = 60, .rate = 1.5});
    REQUIRE(f.until([&] { return f.spoken.state() == MusicState::Playing; }));
    CHECK(f.musicPlayer.speed == 1.5);
    f.musicPlayer.playTo(70);
    f.coordinator.playVideo(f.film());
    CHECK_FALSE(f.spoken.item());
    REQUIRE(reports.reports().size() == 1);
    CHECK(reports.reports().front().body["offsetMs"].integer() == 70000);
    REQUIRE(f.videoIs(VideoState::Playing));

    f.spoken.start("book-1", 0, 1, false);
    CHECK(f.until([&] { return f.spoken.state() == MusicState::Playing && f.video.state() == VideoState::Idle; }));
    CHECK_FALSE(f.coordinator.isVideoOpen());

    // The end of the app keeps the place of what plays then.
    f.musicPlayer.playTo(5);
    f.coordinator.shutDown([] {});
    CHECK(reports.reports().back().body["offsetMs"].integer() == 5000);
}

// The video player

TEST_CASE("closing the video player reports where the film was left")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.coordinator.leaveVideo();
    f.coordinator.playVideo(f.film());
    REQUIRE(f.videoIs(VideoState::Playing));
    f.videoPlayer.playTo(600);
    int told = 0;
    const Connection listener = f.coordinator.changed.connect([&] { ++told; });
    f.coordinator.leaveVideo();
    CHECK(told == 1);
    CHECK_FALSE(f.coordinator.isVideoOpen());
    CHECK(f.video.state() == VideoState::Idle);
    REQUIRE_FALSE(f.reported.empty());
    CHECK(f.reported.back().body["action"].string() == "pause");
    CHECK(f.reported.back().body["positionSeconds"].number() == 600);
}

TEST_CASE("the video player says why a film does not play and tries again")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.videoPlayer.opening = test::FakePlayer::Opening::Fails;
    f.coordinator.playVideo(f.film());
    REQUIRE(f.until([&] { return !f.coordinator.videoError().empty(); }));
    CHECK(f.coordinator.videoError() == f.video.errorMessage());
    CHECK(f.coordinator.isVideoOpen());
    f.videoPlayer.opening = test::FakePlayer::Opening::Works;
    f.coordinator.retryVideo();
    CHECK(f.coordinator.videoError().empty());
    CHECK(f.videoIs(VideoState::Playing));
}

TEST_CASE("without a client the video player says so")
{
    WholeDevice f;
    f.coordinator.playVideo(f.film());
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.coordinator.videoError() == "No authenticated API client is available.");
}

TEST_CASE("the video player has the title of the episode that follows by itself")
{
    WholeDevice f;
    REQUIRE(f.join());
    VideoRequest episode = f.film();
    episode.titleKind = "episode";
    episode.titleId = "episode-1";
    episode.title = "Pilot";
    Json next = Json::object({{"titleKind", "episode"}, {"titleId", "episode-2"}, {"videoId", "video-2"}, {"title", "The Second"}});
    f.data["/api/tv/episodes/episode-1/videos/video-1/up-next"] = {.status = 200, .body = Json::object({{"data", Json::object({
        {"sourceEpisodeId", "episode-1"}, {"sourceVideoId", "video-1"}, {"creditsStartSeconds", 100}, {"successor", std::move(next)}})}})};
    f.videoSession.setPlaysNextEpisode(true);
    f.coordinator.playVideo(episode);
    REQUIRE(f.videoIs(VideoState::Playing));
    f.videoPlayer.reportDuration(120);
    f.videoPlayer.playTo(101);
    REQUIRE(f.until([&] { return f.videoSession.request().videoId == "video-2"; }));
    CHECK(f.coordinator.videoTitle() == "The Second");
}

// Discs

TEST_CASE("the menu of a disc plays the titles of its film")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1"}));
    f.coordinator.openDiscMenu(disc(), {{"video-7", "extra-7"}});
    CHECK(f.music.state() == MusicState::Idle);
    CHECK(f.discs.back() == "video-1");
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.videoSession.state() == VideoSession::State::Idle);

    VideoRequest title;
    title.videoId = "video-1";
    title.requestId = "request-1";
    title.startPosition = 12;
    title.subtitle.key = "s2";
    f.coordinator.playDiscTitle(title);
    const VideoRequest &played = f.videoSession.request();
    CHECK(played.discTitle);
    CHECK(played.titleKind == "movie");
    CHECK(played.titleId == "movie-1");
    CHECK(played.startPosition == 12);
    CHECK(played.requestId == "request-1");
    CHECK(played.subtitle.key == "s2");

    // Another title of the disc is an extra of its own.
    title.videoId = "video-7";
    f.coordinator.playDiscTitle(title);
    CHECK(f.videoSession.request().titleKind == "extra");
    CHECK(f.videoSession.request().titleId == "extra-7");
    CHECK(f.discs.back() == "video-1");

    f.coordinator.playDiscFilm();
    CHECK(f.discs.back() == "close");
    CHECK_FALSE(f.videoSession.request().discTitle);
    CHECK(f.videoSession.request().startPosition == 300);
    CHECK(f.coordinator.videoTitle() == "Arrival");
}

TEST_CASE("a film's other disc opens at its menu and still plays the film")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.coordinator.openDiscMenu(disc(), {{"video-7", "extra-7"}}, "video-7");
    CHECK(f.discs.back() == "video-7");

    VideoRequest title;
    title.videoId = "video-7";
    f.coordinator.playDiscTitle(title);
    CHECK(f.videoSession.request().titleId == "extra-7");

    f.coordinator.playDiscFilm();
    CHECK(f.videoSession.request().videoId == "video-1");
    CHECK(f.videoSession.request().titleKind == "movie");
}

TEST_CASE("a film and music close the menu of a disc")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.coordinator.openDiscMenu(disc());
    REQUIRE(f.discs.back() == "video-1");
    SUBCASE("a film") { f.coordinator.playVideo(f.film("video-2")); }
    SUBCASE("music") { REQUIRE(f.playSongs({"s1"})); }
    SUBCASE("the listener") { f.coordinator.leaveVideo(); }
    CHECK(f.discs.back() == "close");
    // The menu has nothing to play the film of any more.
    const std::string playing = f.videoSession.request().videoId;
    f.coordinator.playDiscFilm();
    CHECK(f.videoSession.request().videoId == playing);
}

// Another device

TEST_CASE("a film starts on the device that has playback")
{
    WholeDevice f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"s1"}, 0, 10);
    REQUIRE(f.join());
    REQUIRE(f.until([&] { return f.session.isRemote(); }));
    CHECK(f.queued() == Strings{"s1"});
    f.coordinator.playVideo(disc());
    CHECK_FALSE(f.coordinator.isVideoOpen());
    REQUIRE(f.until([&] { return f.server.media["kind"].string() == "video"; }));
    CHECK(f.server.position == 300);
    CHECK(f.video.state() == VideoState::Idle);

    // A downloaded file is only here, so the other device pauses.
    REQUIRE(f.until([&] { return f.server.device("Kitchen").observed == "playing" && !f.session.isBusy(); }));
    VideoRequest file = f.film("video-2");
    file.localFile = "/films/Arrival.mp4";
    f.coordinator.playVideo(file);
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.videoIs(VideoState::Playing));
    CHECK(f.until([&] { return f.server.device("Kitchen").observed == "paused"; }));
    CHECK(f.server.media["publicId"].string() == "video-1");
}

TEST_CASE("a film that another device starts here opens the video player with its title")
{
    WholeDevice f;
    f.server.addDevice("Kitchen");
    f.server.playOn("Kitchen", {"s1"}, 0, 10);
    REQUIRE(f.join());
    f.server.media = videoMedia("video-1", "movie", "movie-1");
    f.server.queue = Json::array();
    f.server.beginTransfer(f.server.client()->incarnationId);
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.coordinator.videoTitle() == "Arrival");
    // It goes on in the kitchen.
    f.server.beginTransfer(f.server.device("Kitchen").incarnationId);
    REQUIRE(f.until([&] { return f.session.isRemote(); }));
    CHECK_FALSE(f.coordinator.isVideoOpen());
    CHECK(f.video.state() == VideoState::Idle);
}

TEST_CASE("the session learns what the listener plays here")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    CHECK(f.until([&] { return f.server.clientIsActive() && f.server.media["publicId"].string() == "s1"; }));
    CHECK(f.server.queue == Json::array({"s1", "s2"}));
    f.coordinator.playVideo(f.film());
    CHECK(f.until([&] { return f.server.media["publicId"].string() == "video-1" && f.server.desired == "playing"; }));
}

// The account

TEST_CASE("the name and the connection of an account may follow its client")
{
    WholeDevice f;
    f.socket.start();
    PlaybackAccount account{.api = &f.api, .socket = nullptr, .name = {}, .user = {}, .local = true};
    f.coordinator.setAccount(account);
    f.coordinator.playVideo(f.film());
    REQUIRE(f.videoIs(VideoState::Playing));
    account = f.account();
    f.coordinator.setAccount(account);
    CHECK(f.video.state() == VideoState::Playing);
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.until([&] { return f.session.isConnected() && f.parties.isConnected(); }));
    const std::size_t registered = f.server.said("session.endpoint").size();
    f.coordinator.setAccount(account);
    f.clock.advance(1s);
    CHECK(f.server.said("session.endpoint").size() == registered);
}

TEST_CASE("another account finds nothing playing and its own queue")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1"}));
    f.coordinator.playVideo(f.film());
    REQUIRE(f.videoIs(VideoState::Playing));

    PlaybackAccount bob = f.account();
    bob.name = "https://music.baander.app bob";
    f.coordinator.setAccount(bob);
    CHECK(f.video.state() == VideoState::Idle);
    CHECK_FALSE(f.coordinator.isVideoOpen());
    CHECK(f.coordinator.videoTitle().empty());
    CHECK(f.queued().empty());

    f.coordinator.setAccount({});
    f.coordinator.setAccount(f.account());
    CHECK(f.queued() == Strings{"s1"});
}

TEST_CASE("the play history names the device, whoever uses it")
{
    WholeDevice f;
    f.music.setLocalPlayback(true, "tablet");
    PlaybackAccount account = f.account();
    SUBCASE("with playback of its own") { account.local = true; }
    SUBCASE("as a box") { account.local = false; }
    f.coordinator.setAccount(account);
    REQUIRE(f.playSongs({"s1"}));
    REQUIRE(f.until([&] { return f.asked("/api/activity/play") == 1; }));
    const auto play = std::ranges::find(f.server.requests, std::string("/api/activity/play"), &FakePlaybackServer::Request::path);
    CHECK(play->body["platform"].string() == "tablet");
}

TEST_CASE("a member of a box finds nothing of the member before")
{
    WholeDevice f;
    PlaybackAccount member{.api = &f.api, .socket = &f.socket, .name = "anna", .user = {}, .local = false};
    f.coordinator.setAccount(member);
    std::optional<PlaybackOutcome> outcome;
    f.commands.execute({.id = "command", .type = "start", .payload = Json::object({
        {"media", FakePlaybackServer::song("s1")}, {"queue", Json::array({"s1"})}, {"desiredState", "playing"}})},
        [&](const PlaybackOutcome &reached) { outcome = reached; });
    REQUIRE(f.until([&] { return outcome.has_value(); }));
    // Its client changes, as after a new sign-in, and it plays on.
    member.api = nullptr;
    f.coordinator.setAccount(member);
    CHECK(f.queued() == Strings{"s1"});
    SUBCASE("who follows") { member.name = "bob"; }
    SUBCASE("when nobody follows") { member.name.clear(); }
    f.coordinator.setAccount(member);
    CHECK(f.queued().empty());
    CHECK(f.music.state() == MusicState::Idle);
    CHECK_FALSE(f.session.isConnected());
}

TEST_CASE("an account whose client is gone tells the server nothing")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1", "s2"}));
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    const std::size_t asked = f.server.requests.size();
    f.coordinator.forgetClient();
    f.clock.advance(5s);
    CHECK_FALSE(f.session.isConnected());
    CHECK(f.server.requests.size() == asked);
    CHECK(f.queued() == Strings{"s1", "s2"});
    // It comes back with another client.
    f.coordinator.setAccount(f.account());
    CHECK(f.until([&] { return f.session.isConnected(); }));
    CHECK(f.queued() == Strings{"s1", "s2"});
}

TEST_CASE("the reports of an account go with its client, which sends them")
{
    WholeDevice f;
    OfflineReportQueue reports(f.api, [] { return true; });
    f.coordinator.setAccount({.api = &f.api, .name = "anna", .local = false, .reports = &reports});
    REQUIRE(f.coordinator.account().reports == &reports);
    f.coordinator.forgetClient();
    CHECK(f.coordinator.account().reports == nullptr);
}

TEST_CASE("a new connection that nobody announced is noticed")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.coordinator.handleSessionEnded();
    CHECK_FALSE(f.session.isConnected());
    CHECK_FALSE(f.parties.isConnected());
}

TEST_CASE("the end tells the session where playback was")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.playSongs({"s1"}));
    REQUIRE(f.until([&] { return f.server.clientIsActive(); }));
    f.musicPlayer.playTo(77);
    bool done = false;
    f.coordinator.shutDown([&] { done = true; });
    CHECK(f.music.state() == MusicState::Idle);
    CHECK_FALSE(done);
    CHECK(f.until([&] { return done; }));
    const std::vector<Json> closed = f.server.bodies("/api/session/close");
    REQUIRE(closed.size() == 1);
    CHECK(closed.front()["checkpoint"]["position"].number() == 77);
}

// Parties

TEST_CASE("a film chosen during a party plays once the party is left")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.party.play(20);
    REQUIRE(f.followParty());
    VideoRequest film = disc();
    SUBCASE("from the server") {}
    SUBCASE("downloaded") { film.localFile = "/films/Arrival.mp4"; }
    f.coordinator.playVideo(film);
    REQUIRE(f.partyPlayback.pendingStart());
    CHECK(f.partyPlayback.pendingStart()->title == "Arrival");
    CHECK_FALSE(f.coordinator.isVideoOpen());

    f.partyPlayback.resolvePendingStart(PartyStartChoice::Leave);
    CHECK(f.videoIs(VideoState::Playing));
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.videoPlayer.opens.back().start == 300);
    CHECK(f.partyPlayback.mode() == PartyMode::Idle);
}

TEST_CASE("the menu of a disc waits for the end of a party too")
{
    WholeDevice f;
    REQUIRE(f.join());
    REQUIRE(f.followParty());
    f.coordinator.openDiscMenu(disc(), {{"video-7", "extra-7"}});
    REQUIRE(f.partyPlayback.pendingStart());
    CHECK_FALSE(std::ranges::contains(f.discs, std::string("video-1")));
    f.partyPlayback.resolvePendingStart(PartyStartChoice::Leave);
    CHECK(f.until([&] { return !f.discs.empty() && f.discs.back() == "video-1"; }));
    VideoRequest title;
    title.videoId = "video-7";
    f.coordinator.playDiscTitle(title);
    CHECK(f.videoSession.request().titleId == "extra-7");
}

TEST_CASE("a radio station chosen during a party asks first")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.party.play(20);
    REQUIRE(f.followParty());
    REQUIRE(f.radio.play(f.station()));
    REQUIRE(f.partyPlayback.pendingStart());
    CHECK(f.partyPlayback.pendingStart()->title == "Radio Eins");
    CHECK_FALSE(f.music.radio());
    SUBCASE("and stays away when the listener would rather stay")
    {
        f.partyPlayback.resolvePendingStart(PartyStartChoice::Cancel);
        f.clock.advance(1s);
        CHECK(f.partyPlayback.mode() == PartyMode::Following);
        CHECK(f.radio.station().isNull());
    }
    SUBCASE("and plays when the party is left")
    {
        f.partyPlayback.resolvePendingStart(PartyStartChoice::Leave);
        CHECK(f.until([&] { return f.music.radio() && f.music.state() == MusicState::Playing; }));
        CHECK(f.radio.station()["publicId"].string() == "station-1");
        CHECK(f.partyPlayback.mode() == PartyMode::Idle);
    }
}

TEST_CASE("an album held by a party leaves the queue alone")
{
    WholeDevice f;
    REQUIRE(f.join());
    f.party.play(20);
    REQUIRE(f.followParty());
    f.queue.start("album", "Gold", f.tracks({"s1", "s2"}), 1);
    REQUIRE(f.partyPlayback.pendingStart());
    CHECK(f.partyPlayback.pendingStart()->title == "The s2");
    CHECK(f.queued().empty());
    f.partyPlayback.resolvePendingStart(PartyStartChoice::Cancel);
    CHECK(f.queued().empty());
    CHECK(f.partyPlayback.mode() == PartyMode::Following);

    f.queue.start("album", "Gold", f.tracks({"s1", "s2"}), 1);
    f.partyPlayback.resolvePendingStart(PartyStartChoice::Leave);
    CHECK(f.until([&] { return f.opened(f.musicPlayer) == "s2"; }));
    CHECK(f.queued() == Strings{"s1", "s2"});
    CHECK(f.queue.state().currentIndex == 1);
    CHECK(f.authority.owner() == PlaybackOwner::Local);
}

TEST_CASE("closing a party's video steps out, and coming back opens it")
{
    WholeDevice f("watch_party");
    REQUIRE(f.join());
    f.party.play(30);
    REQUIRE(f.followParty());
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.coordinator.showsParty());
    CHECK(f.coordinator.videoTitle() == "Arrival");

    f.coordinator.leaveVideo();
    CHECK_FALSE(f.coordinator.isVideoOpen());
    CHECK(f.video.isPaused());
    CHECK(f.until([&] { return f.party.memberState == "stepped_out"; }));
    f.party.play(90);
    f.clock.advance(1s);
    CHECK_FALSE(f.coordinator.isVideoOpen());

    f.partyPlayback.backToParty();
    CHECK(f.coordinator.isVideoOpen());
    CHECK(f.until([&] { return !f.video.isPaused(); }));

    f.partyPlayback.leave();
    CHECK(f.until([&] { return f.partyPlayback.mode() == PartyMode::Idle; }));
    CHECK_FALSE(f.coordinator.isVideoOpen());
    CHECK(f.video.state() == VideoState::Idle);
}

TEST_CASE("signing out ends a party's playback here")
{
    WholeDevice f("watch_party");
    REQUIRE(f.join());
    f.party.play(30);
    REQUIRE(f.followParty());
    f.coordinator.setAccount({});
    CHECK(f.partyPlayback.mode() == PartyMode::Idle);
    CHECK(f.authority.owner() == PlaybackOwner::Local);
    CHECK(f.video.state() == VideoState::Idle);
    CHECK_FALSE(f.coordinator.isVideoOpen());
}
