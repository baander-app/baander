#include "playback/video_fixture.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;
using test::VideoFixture;

using Actions = std::vector<std::string>;

TEST_CASE("a film is delivered, opened where it was left and played with the streams of the delivery")
{
    VideoFixture f;
    f.delivery = *Json::parse(R"({"selection": {"container": "matroska", "transport": "file", "videoStreamIndex": 0, "audioStreamIndex": 2}})");
    VideoRequest request = f.film(2525);
    request.frameRate = 24;
    f.video->play(request);
    CHECK(f.state() == "negotiating");
    CHECK(f.video->position() == 2525);
    CHECK(f.player.opens.empty());
    f.run();

    CHECK(f.state() == "playing");
    CHECK(f.video->delivery()->kind == DeliveryKind::Original);
    REQUIRE(f.deliveries.size() == 1);
    CHECK(f.deliveries[0]["id"].string() == "video-1");
    CHECK(f.deliveries[0]["requestId"].string() == f.video->request().requestId);
    CHECK(f.deliveries[0]["selectsTracksInFile"].boolean());
    const PlayerItem &opened = f.player.current();
    CHECK(opened.url.starts_with("https://media.baander.app/video?"));
    CHECK(opened.start == 2525);
    CHECK(opened.frameRate == 24);
    CHECK(opened.isVideo);
    CHECK_FALSE(f.item().paused);
    CHECK(f.item().tracks == std::map<TrackKind, std::optional<int>>{{TrackKind::Video, 0}, {TrackKind::Audio, 2}});
}

TEST_CASE("a video that cannot be played asks the server for nothing")
{
    VideoFixture f;
    SUBCASE("without a player that works")
    {
        f.player.broken = "There is no screen.";
        f.play(f.film());
        CHECK(f.video->errorMessage() == "There is no screen.");
    }
    SUBCASE("without a member")
    {
        f.video->setApiClient(nullptr);
        f.play(f.film());
        CHECK(f.video->errorMessage() == "No authenticated API client is available.");
    }
    CHECK(f.state() == "error");
    CHECK(f.http.count() == 0);
    CHECK(f.count(&VideoChange::failed) == 1);
}

TEST_CASE("a refusal ends playback with the server's reason")
{
    VideoFixture f;
    f.refusedDelivery = {409, test::refusal("No stream is free.", Json::object({{"reason", "party_no_stream_free"}}))};
    f.play(f.film());
    CHECK(f.state() == "error");
    CHECK(f.video->errorReason() == "party_no_stream_free");
    CHECK(f.video->errorMessage() == "No stream is free.");
    CHECK(f.waiting().empty());

    f.refusedDelivery.reset();
    const std::string requestId = f.video->request().requestId;
    f.video->retry();
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.deliveries.back()["requestId"].string() == requestId);
    CHECK(f.video->errorMessage().empty());
}

TEST_CASE("a title of a disc plays in source quality")
{
    VideoFixture f;
    VideoRequest request = f.film();
    request.discTitle = true;
    request.audioStreamIndex = 2;
    f.play(request);
    CHECK(f.deliveries[0]["qualityTier"].string() == "source");
    CHECK(f.deliveries[0]["audioStreamIndex"].integer() == 2);
    CHECK_FALSE(f.video->selectQuality("1080p"));
}

TEST_CASE("another quality continues at the position and the pause of the viewer")
{
    VideoFixture f;
    f.playTo(42.5);
    f.video->pause();
    CHECK(f.video->selectQuality("1080p"));
    CHECK(f.video->request().qualityTier == "1080p");
    CHECK(f.waiting() == "change");
    CHECK(f.video->waiting()->changed == VideoWait::Changed::Quality);
    CHECK_FALSE(f.video->selectQuality("720p"));
    // The stream that is being replaced can still settle; only the new one ends the wait.
    f.player.handlers().settled(f.player.currentId());
    CHECK(f.waiting() == "change");
    f.run();
    CHECK(f.waiting().empty());
    CHECK(f.deliveries[1]["qualityTier"].string() == "1080p");
    CHECK(f.player.opens[1].start == 42.5);
    CHECK(f.item().paused);
    CHECK(f.state() == "paused");

    CHECK(f.video->selectQuality("auto"));
    f.run();
    CHECK_FALSE(f.video->request().qualityTier);
    CHECK_FALSE(f.deliveries[2].contains("qualityTier"));
    CHECK(f.player.opens[2].start == 42.5);
    CHECK(f.video->selectQuality(""));
    CHECK(f.deliveries.size() == 3);
}

TEST_CASE("a quality that the server does not have leaves the choice to it")
{
    VideoFixture f;
    f.playTo(35.25);
    f.missingQuality = "1080p";
    CHECK(f.video->selectQuality("1080p"));
    f.run();
    CHECK(f.state() == "playing");
    CHECK(std::ranges::count(f.changes, std::string("1080p"), &VideoChange::refusedQuality) == 1);
    CHECK_FALSE(f.video->request().qualityTier);
    CHECK(f.deliveries.size() == 3);
    CHECK(f.player.opens[1].start == 35.25);
}

TEST_CASE("an address that expires is replaced at the same position")
{
    VideoFixture f;
    f.signedFor = 100s;
    f.playTo(42);
    f.signedFor = 1000s;
    SUBCASE("while the film is paused")
    {
        f.video->pause();
        f.advance(102s);
        CHECK(f.state() == "paused");
        CHECK(f.item().paused);
    }
    SUBCASE("when the device says that it has slept")
    {
        f.video->checkExpiry();
        f.run();
        CHECK(f.deliveries.size() == 1);
        f.clock.host.setWallTime(f.clock.loop.wallNow() + 200s);
        f.video->checkExpiry();
        CHECK(f.state() == "negotiating");
        f.run();
        CHECK(f.state() == "playing");
    }
    SUBCASE("when the viewer goes on after the device slept")
    {
        f.video->pause();
        f.clock.host.setWallTime(f.clock.loop.wallNow() + 200s);
        f.video->resume();
        CHECK(f.state() == "negotiating");
        f.run();
        CHECK(f.state() == "playing");
        CHECK_FALSE(f.item().paused);
    }
    REQUIRE(f.player.opens.size() == 2);
    CHECK(f.player.opens[1].start == 42);
    CHECK(f.deliveries[0]["requestId"] == f.deliveries[1]["requestId"]);
}

TEST_CASE("an encoded stream is signed, and its duration is the server's")
{
    VideoFixture f;
    f.kind = "encoded";
    f.leadIn = 10;
    f.delivery = *Json::parse(R"({"selection": {"container": "mp4", "transport": "dash"}})");
    f.play(f.film(500));
    REQUIRE(f.signs.size() == 1);
    CHECK(f.signs[0]["path"].string() == "/api/transcode/video-1/manifest.mpd");
    CHECK(f.signs[0]["position"].number() == 500);
    CHECK(f.signs[0]["requestId"] == f.deliveries[0]["requestId"]);
    CHECK(f.player.current().start == 10);
    CHECK(f.video->position() == 500);
    CHECK(f.state() == "playing");

    // The player knows only the segments that there are.
    f.player.reportDuration(63);
    CHECK(f.video->duration() == 3600);
    f.player.playTo(30);
    CHECK(f.video->position() == 520);
    f.player.handlers().buffered(f.player.currentId(), 45);
    CHECK(f.video->bufferedUntil() == 535);
    f.player.handlers().buffered(f.player.currentId(), 0);
    CHECK(f.video->bufferedUntil() == 0);

    f.video->stop();
    CHECK(f.video->isReleasing());
    f.run();
    CHECK(f.releases == Actions{"session-1"});
    CHECK_FALSE(f.video->isReleasing());
    CHECK(f.changes.back().released);
    CHECK(f.state() == "idle");
    CHECK(f.player.items.empty());
}

TEST_CASE("a skip in an encoded stream goes through the server and lets the picture stand meanwhile")
{
    VideoFixture f;
    f.kind = "encoded";
    f.leadIn = 20;
    f.play(f.film());
    const ItemId old = f.player.currentId();
    f.player.playTo(25);
    SUBCASE("while it plays")
    {
        f.video->seek(900);
        f.video->seek(1500);
        CHECK(f.state() == "loading");
        CHECK(f.item().paused);
    }
    SUBCASE("while it is paused")
    {
        f.video->pause();
        f.video->seek(1500);
    }
    CHECK(f.waiting() == "skip");
    CHECK(f.video->playhead() == 1500);
    // The old stream says nothing about the film any more.
    f.player.handlers().position(old, 26);
    f.player.handlers().ended(old, PlayerEnd::Finished);
    CHECK(f.video->position() == 1500);
    const bool paused = f.video->isPaused();
    f.run();

    CHECK(f.controls.back()["action"].string() == "seek");
    CHECK(f.controls.back()["position"].number() == 1500);
    CHECK(f.signs.size() == 1);
    REQUIRE(f.player.opens.size() == 2);
    CHECK(f.player.current().start == 20);
    CHECK(f.item().paused == paused);
    CHECK(f.state() == (paused ? "paused" : "playing"));
    CHECK(f.video->position() == 1500);
    CHECK(f.waiting().empty());
}

TEST_CASE("a seek or a pause while the first stream is prepared holds for that stream")
{
    VideoFixture f;
    SUBCASE("before the server has answered the delivery")
    {
        f.holdsDeliveries = true;
        f.play(f.film(90));
        f.video->seek(500);
        f.holdsDeliveries = false;
        f.run();
        CHECK(f.player.current().start == 500);
        CHECK(f.state() == "playing");
    }
    SUBCASE("while an encode is prepared")
    {
        f.kind = "encoded";
        f.stage = "producing";
        f.play(f.film(90));
        CHECK(f.state() == "loading");
        CHECK(f.video->waiting()->stage == "producing");
        f.video->seek(500);
        f.video->pause();
        CHECK(f.video->position() == 500);
        CHECK(f.waiting() == "start");
        CHECK(f.video->waiting()->target == 500);
        f.stage.clear();
        f.advance(1s);
        CHECK(f.controls[0]["action"].string() == "seek");
        CHECK(f.controls[0]["position"].number() == 500);
        CHECK(f.player.opens.size() == 1);
        CHECK(f.item().paused);
        CHECK(f.state() == "paused");
        CHECK(f.video->position() == 500);
    }
    SUBCASE("while another quality is prepared")
    {
        f.kind = "encoded";
        f.play(f.film());
        f.player.playTo(30);
        CHECK(f.video->selectQuality("720p"));
        f.stage = "producing";
        f.run();
        CHECK(f.signs.back()["position"].number() == 30);
        f.video->seek(700);
        f.stage.clear();
        f.advance(1s);
        CHECK(f.controls.back()["position"].number() == 700);
        CHECK(f.video->position() == 700);
        CHECK(f.state() == "playing");
    }
}

TEST_CASE("a seek while the player opens the film is made once the film is open")
{
    VideoFixture f;
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.play(f.film(3600));
    f.video->seek(0);
    CHECK(f.player.seeks.empty());
    CHECK(f.video->position() == 0);
    CHECK(f.waiting() == "start");
    CHECK(f.video->playhead() == 0);
    f.player.openNow();
    CHECK(f.player.seeks == std::vector<double>{0});
    CHECK(f.video->position() == 0);
    f.run();
    CHECK(f.waiting().empty());
    CHECK(f.state() == "playing");
    CHECK(f.item().position == 0);

    // One that opens where it was asked for is left alone.
    f.play(f.film(3600));
    f.player.openNow();
    CHECK(f.player.seeks.size() == 1);
    CHECK(f.video->position() == 3600);
}

TEST_CASE("another quality during a preparation begins where the viewer is")
{
    VideoFixture f;
    f.kind = "encoded";
    f.stage = "producing";
    f.play(f.film(90));
    CHECK(f.video->selectQuality("720p"));
    f.stage.clear();
    f.run();
    CHECK(f.signs.back()["position"].number() == 90);
    CHECK(f.signs.back()["qualityTier"].string() == "720p");
    CHECK(f.releases == Actions{"session-1"});
    CHECK(f.player.opens.size() == 1);
}

TEST_CASE("a start waits from the request until the first picture")
{
    VideoFixture f;
    f.kind = "encoded";
    f.stage = "awaiting_video_slot";
    CHECK(f.waiting().empty());
    f.video->awaitStart(f.film(90));
    CHECK(f.waiting() == "start");
    CHECK(f.video->playhead() == 90);
    const WallTime since = f.video->waiting()->since;
    f.clock.advance(50ms);
    f.play(f.film(90));
    CHECK(f.video->waiting()->stage == "awaiting_video_slot");
    f.video->seek(120);
    CHECK(f.waiting() == "start");
    CHECK(f.video->waiting()->target == 120);
    CHECK(f.video->waiting()->stage == "awaiting_video_slot");
    CHECK(f.video->waiting()->since == since);
    f.stage.clear();
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.advance(1s);
    CHECK(f.waiting() == "start");
    f.player.handlers().started(f.player.currentId());
    f.player.handlers().settled(f.player.currentId());
    CHECK(f.waiting().empty());

    f.video->awaitStart(f.film(0));
    f.video->stop();
    CHECK(f.waiting().empty());
}

TEST_CASE("a title that takes the place of one that plays leaves the word where that one was")
{
    VideoFixture f;
    f.playTo(30);
    f.player.items.at(0).position = 31;
    f.video->awaitStart(f.film(31));
    CHECK(f.actions().back() == "pause 31");
    const std::size_t told = f.reported.size();
    f.video->awaitStart(f.film(31));
    CHECK(f.reported.size() == told);

    // It has said so when it was paused.
    f.playTo(40);
    f.video->pause();
    const std::size_t paused = f.reported.size();
    f.video->awaitStart(f.film(40));
    CHECK(f.reported.size() == paused);
}

TEST_CASE("a skip and a stall wait for the picture to move")
{
    VideoFixture f;
    f.playTo(30);
    f.video->seek(40);
    CHECK(f.waiting() == "skip");
    f.player.handlers().waitingChanged(f.player.currentId(), true);
    f.player.handlers().waitingChanged(f.player.currentId(), false);
    CHECK(f.waiting() == "skip");
    CHECK(f.video->isSettling());
    f.run();
    CHECK(f.waiting().empty());

    f.player.handlers().waitingChanged(f.player.currentId(), true);
    CHECK(f.video->isBuffering());
    f.player.handlers().waitingChanged(f.player.currentId(), false);
    CHECK(f.waiting().empty());
    f.player.handlers().waitingChanged(f.player.currentId(), true);
    f.video->pause();
    CHECK(f.waiting().empty());
}

namespace {

/** A film with two sounds that a server without encodes copies into its stream. */
struct CopiedFixture : VideoFixture
{
    explicit CopiedFixture(std::optional<milliseconds> patience = {}) : VideoFixture(test::FakePlayer::allAbilities(), patience)
    {
        kind = "copy";
        encodes = false;
    }

    static VideoRequest withSound(int stream, double position = 0)
    {
        VideoRequest request = film(position);
        request.audioStreamIndex = stream;
        return request;
    }
};

} // namespace

TEST_CASE("a copied stream is the one that the server began with the delivery")
{
    CopiedFixture f;
    f.play(f.withSound(2, 600));
    CHECK(f.state() == "playing");
    CHECK(f.signs.empty());
    REQUIRE(f.refreshes.size() == 1);
    CHECK(f.refreshes[0]["jobIds"] == Json(Json::Array{"job-copy-1"}));
    CHECK(f.controls.at(0)["position"].number() == 600);
    CHECK(f.video->position() == 600);

    // It keeps alive, moves and ends as an encoded one does.
    f.video->seek(900);
    f.run();
    CHECK(f.controls.back()["position"].number() == 900);
    CHECK(f.player.opens.size() == 2);
    f.advance(EncodedSession::kHeartbeatInterval);
    CHECK(f.refreshes.size() == 3);
    f.video->stop();
    f.run();
    CHECK(f.releases == Actions{"session-copy-1"});
}

TEST_CASE("a copied stream goes on in the server's session after an outage")
{
    CopiedFixture f(std::chrono::minutes(10));
    f.playTo(75, f.withSound(2));
    f.player.handlers().waitingChanged(f.player.currentId(), true);
    f.video->networkChanged();
    f.run();
    CHECK(f.deliveries.size() == 2);
    CHECK(f.releases.empty());
    CHECK(f.controls.back()["position"].number() == 75);
    CHECK(f.state() == "playing");
    CHECK(f.video->position() == 75);
}

TEST_CASE("a choice that needs another copy ends the present one first")
{
    // The server ends all sessions of a request with any of them, so the new one has to begin after that.
    CopiedFixture f;
    f.playTo(75, f.withSound(1));
    CHECK(f.video->selectAudio(2));
    f.run();
    CHECK(f.releases == Actions{"session-copy-1"});
    CHECK(f.deliveries.size() == 2);
    CHECK(f.refreshes.back()["jobIds"] == Json(Json::Array{"job-copy-2"}));
    CHECK(f.controls.back()["position"].number() == 75);
    CHECK(f.state() == "playing");
    f.advance(EncodedSession::kHeartbeatInterval);
    CHECK(f.state() == "playing");
    CHECK(f.deliveries.size() == 2);
}

TEST_CASE("a copy that nobody waits for any more ends")
{
    CopiedFixture f;
    f.holdsDeliveries = true;
    f.play(f.withSound(1));
    f.holdsDeliveries = false;
    SUBCASE("because the film was closed")
    {
        f.video->stop();
        f.run();
        CHECK(f.releases == Actions{"session-copy-1"});
        CHECK(f.player.opens.empty());
    }
    SUBCASE("because another sound was chosen")
    {
        CHECK(f.video->selectAudio(2));
        f.run();
        CHECK(f.releases == Actions{"session-copy-1"});
        CHECK(f.refreshes.back()["jobIds"] == Json(Json::Array{"job-copy-2"}));
        CHECK(f.player.opens.size() == 1);
        CHECK(f.state() == "playing");
    }
}

TEST_CASE("an encoded stream that nobody asked for in time is asked for anew at the same position")
{
    VideoFixture f;
    f.kind = "encoded";
    f.play(f.film());
    f.player.playTo(700);
    SUBCASE("while it plays")
    {
        f.clock.advance(EncodedSession::kHeartbeatInterval);
        f.http.last().answer(410, Json::object({{"error", "The playback sessions have ended."}, {"reason", "expired"}}));
        f.run();
        CHECK(f.state() == "playing");
        CHECK(f.signs.back()["position"].number() == 700);
    }
    SUBCASE("while the viewer skips")
    {
        f.video->seek(1200);
        CHECK(f.http.last().isOpen());
        f.clock.settle();
        f.http.last().answer(404, test::refusal("There is no such session."));
        f.run();
        CHECK(f.state() == "playing");
        CHECK(f.signs.back()["position"].number() == 1200);
    }
    CHECK(f.deliveries.size() == 2);
    CHECK(f.signs.size() == 2);
    CHECK(f.player.opens.size() == 2);
}

TEST_CASE("a stream for another quality that expires while it is prepared is asked for anew")
{
    VideoFixture f;
    f.kind = "encoded";
    f.play(f.film());
    f.player.playTo(700);
    f.stage = "producing";
    CHECK(f.video->selectQuality("720p"));
    f.run();
    REQUIRE(f.signs.size() == 2);
    f.stage.clear();
    f.clock.advance(EncodedSession::kPollInterval);
    f.http.last().answer(410, Json::object({{"error", "The playback sessions have ended."}, {"reason", "expired"}}));
    f.run();
    CHECK(f.deliveries.size() == 3);
    CHECK(f.signs.back()["position"].number() == 700);
    CHECK(f.state() == "playing");
    CHECK(f.waiting().empty());
}

TEST_CASE("a new session that expires at once as well ends playback")
{
    VideoFixture f;
    f.kind = "encoded";
    f.play(f.film());
    f.player.playTo(700);
    f.endedSessions = "expired";
    f.advance(70s);
    CHECK(f.signs.size() == 3);
    CHECK(f.state() == "playing");
    f.advance(30s);
    CHECK(f.state() == "error");
    CHECK(f.video->errorMessage() == "The playback sessions have ended.");
}

TEST_CASE("an encoded stream that failed at the server ends playback")
{
    VideoFixture f;
    f.kind = "encoded";
    f.play(f.film());
    f.endedSessions = "failed";
    f.advance(30s);
    CHECK(f.state() == "error");
    CHECK(f.video->errorReason() == "failed");
    CHECK(f.signs.size() == 1);
    CHECK(f.player.items.empty());
}

TEST_CASE("a film ends once and can be watched again")
{
    VideoFixture f;
    f.play(f.film());
    f.player.reportDuration(120);
    // The sound of this film goes on for some seconds after its picture.
    f.player.playTo(115);
    f.player.end();
    CHECK(f.state() == "ended");
    CHECK(f.video->isPaused());
    CHECK(f.item().paused);
    CHECK(f.video->position() == 120);
    CHECK(f.count(&VideoChange::finished) == 1);
    CHECK(f.actions() == Actions{"end 120"});

    f.video->togglePause();
    CHECK(f.state() == "playing");
    CHECK(f.video->position() == 0);
    CHECK_FALSE(f.item().paused);
    CHECK(f.player.seeks == std::vector<double>{0});
    f.run();

    f.player.playTo(119.9);
    f.player.end();
    f.video->seek(30);
    CHECK(f.state() == "paused");
    f.video->resume();
    CHECK(f.state() == "playing");
    CHECK(f.player.opens.size() == 1);

    // Nothing renews the address after the end.
    f.player.playTo(119.9);
    f.player.end();
    f.advance(4000s);
    CHECK(f.player.opens.size() == 1);
    f.video->togglePause();
    CHECK(f.state() == "negotiating");
    f.run();
    CHECK(f.player.current().start == 0);
    CHECK(f.state() == "playing");
}

TEST_CASE("an encoded film whose session has ended since is delivered again when it is watched again")
{
    VideoFixture f;
    f.kind = "encoded";
    f.play(f.film());
    f.player.playTo(3595);
    f.player.end();
    CHECK(f.state() == "ended");
    f.endedSessions = "expired";
    f.advance(60s);
    CHECK(f.state() == "ended");
    f.endedSessions.clear();
    f.video->seek(100);
    f.run();
    CHECK(f.state() == "paused");
    CHECK(f.signs.back()["position"].number() == 100);
    CHECK(f.item().paused);
}

TEST_CASE("a film whose stream failed at its very end is delivered again when it is watched again")
{
    VideoFixture f;
    f.playTo(3599.8);
    f.player.end(PlayerEnd::Failed);
    REQUIRE(f.state() == "ended");
    f.video->togglePause();
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.player.current().start == 0);
    CHECK(f.state() == "playing");
}

TEST_CASE("an encoded film goes on through the member's next client")
{
    VideoFixture f;
    f.kind = "encoded";
    f.play(f.film());
    f.player.playTo(700);
    SUBCASE("while it plays")
    {
        f.video->setApiClient(&f.signInAgain());
        CHECK_FALSE(f.item().paused);
        f.run();
        CHECK(f.state() == "playing");
        CHECK(f.signs.back()["position"].number() == 700);
    }
    SUBCASE("while the viewer pauses")
    {
        f.video->pause();
        f.video->setApiClient(nullptr);
        f.video->setApiClient(&f.signInAgain());
        f.run();
        CHECK(f.state() == "paused");
        CHECK(f.signs.back()["position"].number() == 700);
        CHECK(f.signs.back()["status"].string() == "paused");
    }
    SUBCASE("while the viewer skips")
    {
        f.video->seek(900);
        f.video->setApiClient(&f.signInAgain());
        f.run();
        CHECK(f.state() == "playing");
        CHECK(f.signs.back()["position"].number() == 900);
    }
    CHECK(f.signs.size() == 2);
    CHECK(f.player.opens.size() == 2);
    f.video->seek(1200);
    f.run();
    REQUIRE_FALSE(f.controls.empty());
    CHECK(f.controls.back()["position"].number() == 1200);
    CHECK(f.waiting().empty());
}

TEST_CASE("a skip in an encoded film whose member has no client left fails")
{
    VideoFixture f;
    f.kind = "encoded";
    f.play(f.film());
    f.player.playTo(700);
    f.video->setApiClient(nullptr);
    f.run();
    CHECK(f.state() == "playing");
    f.video->seek(900);
    f.run();
    CHECK(f.state() == "error");
    CHECK(f.video->errorMessage() == "No authenticated API client is available.");
}

TEST_CASE("a film that is still prepared is asked for again through the member's next client")
{
    VideoFixture f;
    SUBCASE("before its delivery is known")
    {
        f.holdsDeliveries = true;
        f.play(f.film(90));
    }
    SUBCASE("while its encode is prepared")
    {
        f.kind = "encoded";
        f.stage = "producing";
        f.play(f.film(90));
    }
    SUBCASE("while another quality is prepared")
    {
        f.playTo(90);
        f.kind = "encoded";
        f.stage = "producing";
        CHECK(f.video->selectQuality("720p"));
        f.run();
    }
    f.video->setApiClient(nullptr);
    f.video->setApiClient(&f.signInAgain());
    f.holdsDeliveries = false;
    f.stage.clear();
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.video->position() == 90);
    CHECK(f.waiting().empty());
}

TEST_CASE("a film that plays from its own address needs nothing of the member's next client")
{
    VideoFixture f;
    f.playTo(700);
    f.video->setApiClient(&f.signInAgain());
    f.run();
    CHECK(f.deliveries.size() == 1);
    CHECK(f.state() == "playing");
}

TEST_CASE("a stream that breaks off is asked for again until it brings nothing more")
{
    VideoFixture f;
    f.playTo(120);
    PlayerEnd end = PlayerEnd::Finished;
    SUBCASE("without an error") {}
    SUBCASE("with an error") { end = PlayerEnd::Failed; }
    f.player.end(end);
    CHECK(f.state() == "negotiating");
    CHECK(f.waiting() == "stall");
    f.run();
    CHECK(f.player.opens.size() == 2);
    CHECK(f.player.current().start == 120);
    CHECK(f.state() == "playing");

    f.player.playTo(120.2);
    f.player.end(end);
    f.run();
    CHECK(f.player.opens.size() == 3);
    f.player.end(end);
    CHECK(f.state() == "error");
    CHECK(f.video->errorMessage() == "The server stopped sending this video before its end.");
    CHECK(f.actions().empty());
}

TEST_CASE("the server encodes a film that the player cannot open")
{
    VideoFixture f;
    f.player.unreadable = "https://media.baander.app/";
    SUBCASE("when it can")
    {
        f.play(f.film(120));
        CHECK(f.state() == "playing");
        CHECK(f.signs.back()["position"].number() == 120);
        CHECK(f.video->selectQuality("720p"));
        f.run();
        CHECK(f.deliveries.back()["sourcePlaybackFailed"].boolean());
        // The next film may be another one.
        f.play(f.film());
        CHECK_FALSE(f.deliveries.at(4).contains("sourcePlaybackFailed"));
    }
    SUBCASE("and says so when it cannot")
    {
        f.encodes = false;
        f.play(f.film());
        CHECK(f.state() == "error");
        CHECK(f.video->errorMessage() == "This item cannot play on this device with the server's current playback settings.");
    }
    // A failure can be the connection's.
    CHECK_FALSE(f.deliveries[1].contains("sourcePlaybackFailed"));
    CHECK(f.deliveries[2]["sourcePlaybackFailed"].boolean());
}

namespace {

/** An app whose films wait for ten minutes for a server that has gone. */
struct WaitingFixture : VideoFixture
{
    WaitingFixture() : VideoFixture(test::FakePlayer::allAbilities(), std::chrono::minutes(10)) {}
};

} // namespace

TEST_CASE("without the server a film waits in an app that wants that, and goes on at its position")
{
    WaitingFixture f;
    SUBCASE("whose stream breaks off")
    {
        f.playTo(120);
        f.down = true;
        f.player.end(PlayerEnd::Failed);
    }
    SUBCASE("whose encoded stream breaks off")
    {
        f.kind = "encoded";
        f.playTo(120);
        f.down = true;
        f.player.end(PlayerEnd::Failed);
    }
    SUBCASE("whose encoded stream cannot be moved")
    {
        f.kind = "encoded";
        f.playTo(30);
        f.down = true;
        f.video->seek(120);
    }
    SUBCASE("whose address expires")
    {
        f.signedFor = seconds(200);
        f.playTo(120);
        f.down = true;
        f.advance(seconds(202));
    }
    f.run();
    CHECK(f.video->isReconnecting());
    CHECK_FALSE(f.waiting().empty());
    f.advance(std::chrono::minutes(5));
    CHECK(f.state() == "negotiating");
    CHECK(f.count(&VideoChange::failed) == 0);

    f.down = false;
    f.advance(seconds(15));
    CHECK(f.state() == "playing");
    CHECK(f.waiting().empty());
    CHECK_FALSE(f.video->isReconnecting());
    CHECK(f.player.opens.size() == 2);
    CHECK(f.video->position() == 120);
}

TEST_CASE("a film gives up after ten minutes, and starts by itself no more")
{
    WaitingFixture f;
    f.playTo(120);
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    f.advance(std::chrono::minutes(11));
    CHECK(f.state() == "error");
    CHECK(f.video->errorMessage() == "Playback was interrupted and could not reconnect. Try again.");
    f.down = false;
    f.video->networkChanged();
    f.advance(std::chrono::minutes(1));
    CHECK(f.state() == "error");
}

TEST_CASE("a film that is refused or belongs to a party does not wait for the server")
{
    WaitingFixture f;
    VideoRequest request = f.film();
    SUBCASE("refused") { f.refusedDelivery = {503, test::refusal("Too many streams.", Json::object({{"reason", "stream_limit"}}))}; }
    SUBCASE("a party's")
    {
        request.party = "party-1";
        f.down = true;
    }
    f.play(request);
    CHECK(f.state() == "error");
}

TEST_CASE("a pause ends the wait for the server, and play begins it again")
{
    WaitingFixture f;
    f.playTo(120);
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    f.run();
    f.video->pause();
    CHECK(f.state() == "paused");
    CHECK(f.waiting().empty());
    CHECK_FALSE(f.video->isReconnecting());
    f.down = false;
    f.video->networkChanged();
    f.advance(std::chrono::minutes(1));
    CHECK(f.player.opens.size() == 1);

    SUBCASE("at its position")
    {
        f.video->resume();
        f.run();
        CHECK(f.state() == "playing");
        CHECK(f.player.current().start == 120);
    }
    SUBCASE("while the server is still away")
    {
        f.down = true;
        f.video->resume();
        f.run();
        CHECK(f.video->isReconnecting());
        CHECK(f.waiting() == "stall");
        f.down = false;
        f.advance(seconds(15));
        CHECK(f.state() == "playing");
    }
    SUBCASE("and a seek shows the picture there")
    {
        f.video->seek(300);
        f.run();
        CHECK(f.state() == "paused");
        CHECK(f.item().paused);
        CHECK(f.player.current().start == 300);
        CHECK(f.waiting().empty());
    }
}

TEST_CASE("a film that waits for the server takes a seek and another quality")
{
    WaitingFixture f;
    f.playTo(120);
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    f.run();
    f.video->seek(300);
    CHECK(f.video->selectQuality("720p"));
    CHECK(f.video->position() == 300);
    f.down = false;
    f.advance(seconds(15));
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 300);
    CHECK(f.deliveries.back()["qualityTier"].string() == "720p");
    CHECK(f.deliveries.size() == 2);
}

TEST_CASE("a film that is to start paused waits for the listener, and not for the server")
{
    WaitingFixture f;
    f.down = true;
    VideoRequest request = f.film(40);
    request.startPaused = true;
    f.play(request);
    CHECK(f.state() == "paused");
    CHECK_FALSE(f.video->isReconnecting());
    f.down = false;
    f.video->resume();
    CHECK(f.waiting() == "start");
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.player.current().start == 40);
}

TEST_CASE("another connection brings a film back at once")
{
    WaitingFixture f;
    f.playTo(120);
    SUBCASE("that waits for the server")
    {
        f.down = true;
        f.player.end(PlayerEnd::Failed);
        f.advance(std::chrono::minutes(1));
        f.down = false;
    }
    SUBCASE("that waits for data") { f.player.handlers().waitingChanged(f.player.currentId(), true); }
    SUBCASE("that has not reached the place of a skip")
    {
        f.player.playTo(20);
        f.video->seek(120);
        REQUIRE(f.waiting() == "skip");
    }
    f.video->networkChanged();
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.player.opens.size() == 2);
    CHECK(f.player.current().start == 120);

    // One that plays goes on.
    f.video->networkChanged();
    f.run();
    CHECK(f.player.opens.size() == 2);
}

TEST_CASE("another connection opens a film anew that the player has not opened yet")
{
    WaitingFixture f;
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.play(f.film(90));
    REQUIRE(f.waiting() == "start");
    REQUIRE(f.player.opens.size() == 1);
    f.player.opening = test::FakePlayer::Opening::Works;
    f.video->networkChanged();
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.player.opens.size() == 2);
    CHECK(f.player.current().start == 90);
}

TEST_CASE("another connection leaves the server its work on a stream")
{
    WaitingFixture f;
    f.kind = "encoded";
    f.stage = "producing";
    f.play(f.film(90));
    REQUIRE(f.waiting() == "start");
    f.video->networkChanged();
    f.run();
    CHECK(f.deliveries.size() == 1);
    CHECK(f.releases.empty());
    f.stage.clear();
    f.advance(EncodedSession::kPollInterval);
    CHECK(f.state() == "playing");
    f.video->seek(600);
    f.video->networkChanged();
    f.run();
    CHECK(f.deliveries.size() == 1);
    CHECK(f.releases.empty());
    CHECK(f.player.opens.size() == 2);
}

TEST_CASE("the position is reported on a pause, a seek and the end")
{
    VideoFixture f;
    f.play(f.film());
    f.player.playTo(15);
    f.video->seek(40);
    f.run();
    f.video->pause();
    f.video->resume();
    f.player.reportDuration(120);
    f.player.playTo(119.9);
    f.player.end();
    CHECK(f.actions() == Actions{"seek 40", "pause 40", "end 120"});
    CHECK(f.reported[0].videoId == "video-1");
}

TEST_CASE("a pause while nothing was seen yet is reported nowhere")
{
    VideoFixture f;
    f.kind = "encoded";
    f.stage = "producing";
    f.play(f.film(90));
    f.video->pause();
    CHECK(f.reported.empty());
    CHECK(f.video->position() == 90);
    f.video->resume();
    CHECK(f.state() == "loading");
    CHECK_FALSE(f.video->isPaused());
}

TEST_CASE("a pause by the system or a key of the device is the viewer's pause")
{
    VideoFixture f;
    f.playTo(30);
    f.player.handlers().pauseChanged(f.player.currentId(), true);
    CHECK(f.state() == "paused");
    f.player.handlers().pauseChanged(f.player.currentId(), false);
    CHECK(f.state() == "playing");
}

TEST_CASE("a downloaded file plays without the server and tells its keeper where it is")
{
    VideoFixture f;
    f.video->setApiClient(nullptr);
    // Whoever has playback has no part in a file of this device.
    int offered = 0;
    f.authority.take(PlaybackOwner::Party, [&offered](const PlaybackIntent &) { return ++offered > 0; });
    f.play(f.file());
    CHECK(f.state() == "playing");
    CHECK(f.video->playsLocalFile());
    CHECK(f.player.current().url == "/films/Arrival.mp4");
    CHECK_FALSE(f.video->delivery());
    CHECK_FALSE(f.video->selectQuality("720p"));
    f.player.reportDuration(120);
    f.player.playTo(40);
    f.video->pause();
    f.video->seek(50);
    CHECK(f.fileActions() == Actions{"at 40", "at 50"});

    // The position of a skip in a film that plays on follows with the next regular report.
    f.video->resume();
    f.video->seek(60);
    f.player.playTo(60);
    f.clock.advance(31s);
    f.player.playTo(91);
    CHECK(f.fileActions() == Actions{"at 40", "at 50", "at 91"});
    f.player.playTo(119.9);
    f.player.end();
    CHECK(f.fileActions().back() == "end 120");

    // The start of a second viewing does not replace the report of the first one's end.
    f.video->togglePause();
    CHECK(f.state() == "playing");
    CHECK(f.fileActions().size() == 4);
    f.player.playTo(70);
    f.video->stop();
    CHECK(f.fileActions().back() == "at 70");
    CHECK(f.reported.empty());
    CHECK(offered == 0);
    CHECK(f.http.count() == 0);
}

TEST_CASE("a file that cannot be played fails and keeps the progress from before")
{
    VideoFixture f;
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.play(f.file());
    f.video->pause();
    f.player.end(PlayerEnd::Failed);
    CHECK(f.state() == "error");
    CHECK(f.video->errorMessage() == "The offline file could not be played.");
    f.video->stop();
    CHECK(f.fileActions().empty());
}

TEST_CASE("a disc menu's film plays without delivery and reports")
{
    VideoFixture f;
    f.playTo(5);
    f.video->playPresentation({}, false, 6);
    CHECK(f.changes.back() == VideoChange{.failedPresentation = 6});
    CHECK(f.state() == "playing");
    f.video->playPresentation("/menu/intro.mp4", false, 7);
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.video->isPresentation());
    CHECK(f.video->presentationNumber() == 7);
    CHECK(f.player.current().url == "/menu/intro.mp4");
    CHECK_FALSE(f.player.current().loops);
    f.player.playTo(3);
    f.video->seek(2);
    f.player.handlers().waitingChanged(f.player.currentId(), true);
    CHECK(f.waiting().empty());
    f.player.reportDuration(4);
    f.player.end();
    CHECK(f.state() == "ended");
    CHECK(f.changes.back().endedPresentation == 7);
    CHECK(f.count(&VideoChange::finished) == 0);

    f.video->playPresentation("/menu/loop.mp4", true, 8);
    f.run();
    CHECK(f.video->presentationLoops());
    CHECK(f.player.current().loops);
    f.player.end(PlayerEnd::Failed);
    CHECK(f.changes.back().failedPresentation == 8);
    CHECK(f.state() == "idle");
    CHECK_FALSE(f.video->isPresentation());

    // It is this device's alone.
    int offered = 0;
    f.authority.take(PlaybackOwner::Party, [&offered](const PlaybackIntent &) { return ++offered > 0; });
    f.video->playPresentation("/menu/again.mp4", false, 9);
    f.run();
    f.video->pause();
    CHECK(offered == 0);
    CHECK(f.state() == "paused");
    f.video->stop();
    CHECK(f.state() == "idle");
    CHECK_FALSE(f.video->isPresentation());
    CHECK(f.actions().empty());
    CHECK(f.deliveries.size() == 1);
}

TEST_CASE("a party's film is part of the party and of nobody's history")
{
    VideoFixture f;
    VideoRequest request = f.film(60);
    request.party = "party-1";
    request.startPaused = true;
    f.play(request);
    CHECK(f.deliveries[0]["party"].string() == "party-1");
    CHECK(f.state() == "paused");
    f.video->resume();
    f.video->setSpeed(1.05);
    CHECK(f.player.speed == 1.05);
    f.player.playTo(61);
    CHECK(f.video->playhead() == 61);
    f.video->seek(90);
    CHECK(f.video->isSettling());
    CHECK(f.video->playhead() == 90);
    f.run();
    f.video->pause();
    f.player.end();
    CHECK(f.reported.empty());

    f.play(f.film());
    CHECK(f.player.speed == 1);
}

TEST_CASE("play, pause and seek are offered to whoever has playback")
{
    VideoFixture f;
    f.play(f.film());
    std::vector<PlaybackIntent> asked;
    f.authority.take(PlaybackOwner::Party, [&asked](const PlaybackIntent &intent) {
        asked.push_back(intent);
        return true;
    });
    f.video->pause();
    f.video->togglePause();
    f.video->resume();
    f.video->seekRelative(30);
    REQUIRE(asked.size() == 4);
    CHECK(asked[0].action == PlaybackIntent::Action::Pause);
    CHECK(asked[1].action == PlaybackIntent::Action::TogglePause);
    CHECK(asked[2].action == PlaybackIntent::Action::Play);
    CHECK(asked[2].media["publicId"].string() == "video-1");
    CHECK(asked[3].action == PlaybackIntent::Action::Seek);
    CHECK(asked[3].value == 30);
    CHECK(f.state() == "playing");
    CHECK(f.video->position() == 0);
}

TEST_CASE("the volume stays for the next video")
{
    VideoFixture f;
    f.video->setVolume(0.35);
    CHECK(f.player.volume == 0.35);
    f.play(f.film());
    f.video->stop();
    f.play(f.film());
    CHECK(f.video->volume() == 0.35);
    f.video->setVolume(2);
    CHECK(f.player.volume == 1);
    f.video->setVolume(-1);
    CHECK(f.player.volume == 0);
    CHECK(f.count(&VideoChange::volume) == 3);
}

TEST_CASE("what the player finds out about the picture and the sound is of the present item")
{
    VideoFixture f;
    f.play(f.film());
    const ItemId id = f.player.currentId();
    f.player.handlers().frameRate(id, 23.976);
    f.player.handlers().hdrChanged(id, true);
    f.player.handlers().passthroughChanged(id, true);
    f.player.handlers().silentChanged(id, true);
    f.player.handlers().hdrChanged(id - 1, false);
    CHECK(f.video->frameRate() == 23.976);
    CHECK(f.video->isHdr());
    CHECK(f.video->isPassthrough());
    CHECK(f.video->isSilent());
    CHECK(f.count(&VideoChange::output) == 5);
    f.play(f.film());
    CHECK_FALSE(f.video->isHdr());
    CHECK_FALSE(f.video->isSilent());
    CHECK(f.video->frameRate() == 0);
}

// Tracks, subtitles and their timing.

TEST_CASE("tracks are chosen as soon as the player knows them")
{
    VideoFixture f;
    VideoRequest request = f.file();
    request.subtitle.stream = 3;
    f.player.knowsTracks = false;
    f.play(request);
    CHECK(f.item().tracks.empty());
    f.player.knowsTracks = true;
    ItemContents contents;
    contents.chapters.resize(2);
    f.player.handlers().contentsChanged(f.player.currentId(), contents);
    CHECK(f.player.items[0].tracks[TrackKind::Subtitle] == 3);
    CHECK(f.video->contents() == contents);
    // The viewer's own choice afterwards is not undone.
    CHECK(f.video->selectSubtitle({.key = {}, .revision = {}, .stream = {}, .title = {}, .language = {}, .fontKeys = {}}));
    f.player.handlers().contentsChanged(f.player.currentId(), contents);
    CHECK_FALSE(f.player.items[0].tracks[TrackKind::Subtitle]);
}

TEST_CASE("the timing of the tracks applies at once, within ten seconds")
{
    VideoFixture f;
    VideoRequest request = f.film();
    request.audioOffsetMs = 300;
    f.play(request);
    CHECK(f.item().audioDelay == 0.3);
    f.video->setSubtitleOffset(100);
    CHECK(f.item().subtitleDelay == 0.1);
    f.video->setSubtitleOffset(-10'100);
    CHECK(f.item().subtitleDelay == -10);
    f.video->setAudioOffset(12'000);
    CHECK(f.item().audioDelay == 10);
    f.run();
    // The player shifts the sound itself, so the timing never costs an encode.
    CHECK(f.deliveries.size() == 1);
    CHECK_FALSE(f.deliveries[0].contains("audioOffsetMs"));
}

namespace {

/** A film whose first subtitle is a file of its own. */
struct SubtitledFixture : VideoFixture
{
    explicit SubtitledFixture(PlayerAbilities abilities = test::FakePlayer::allAbilities()) : VideoFixture(abilities)
    {
        subtitles = {{first, {"ass", "[Script Info]"}}, {second, {"vtt", "WEBVTT"}}, {"f5", {"font", "FONT"}}};
        delivery = Json::object({{"selectedSubtitleKey", first}, {"subtitleDelivery", "independent"}});
    }

    static VideoRequest subtitled()
    {
        VideoRequest request = film();
        request.subtitle = {.key = first, .revision = {}, .stream = {}, .title = "English", .language = "en", .fontKeys = {"f5"}};
        return request;
    }

    static VideoSubtitle chosen(const std::string &key)
    {
        return {.key = key, .revision = {}, .stream = {}, .title = "Dansk", .language = "da", .fontKeys = {}};
    }

    static inline const std::string first = subtitleKey('1');
    static inline const std::string second = subtitleKey('2');
};

} // namespace

TEST_CASE("a subtitle file reaches the player with its name and its fonts")
{
    SubtitledFixture f;
    VideoRequest request = f.subtitled();
    request.subtitleOffsetMs = 750;
    f.play(request);
    REQUIRE(f.item().subtitleFile);
    CHECK(*f.item().subtitleFile == SubtitleFile{.bytes = "[Script Info]", .format = "ass", .title = "English", .language = "en",
                                                 .fonts = {{.key = "f5", .bytes = "FONT", .mimeType = "font/ttf"}}});
    CHECK(f.item().subtitleDelay == 0.75);
    CHECK_FALSE(f.player.items[0].tracks[TrackKind::Subtitle]);

    CHECK(f.video->selectSubtitle(f.chosen(f.second)));
    CHECK_FALSE(f.item().subtitleFile);
    f.run();
    CHECK(f.item().subtitleFile->bytes == "WEBVTT");
    CHECK(f.item().subtitleFile->language == "da");
    CHECK(f.video->delivery()->selectedSubtitleKey == f.second);

    // One in the video's file, and none.
    VideoSubtitle embedded = f.chosen("s4");
    embedded.stream = 4;
    embedded.codec = "ass";
    CHECK(f.video->selectSubtitle(embedded));
    CHECK_FALSE(f.item().subtitleFile);
    CHECK(f.player.items[0].tracks[TrackKind::Subtitle] == 4);
    CHECK(f.video->selectSubtitle({}));
    CHECK_FALSE(f.player.items[0].tracks[TrackKind::Subtitle]);
    CHECK(f.video->delivery()->subtitleDelivery == "off");
    f.run();
    CHECK(f.deliveries.size() == 1);
}

TEST_CASE("a subtitle file of another revision than the listed one is taken as it is now")
{
    SubtitledFixture f;
    VideoRequest request = f.subtitled();
    request.subtitle.revision = "rev-0";
    f.play(request);
    CHECK(f.item().subtitleFile);
    CHECK(f.asked("/api/videos/video-1/subtitle-assets/" + f.first + "/sign") == 2);
    CHECK(f.subtitleFailures().empty());
}

TEST_CASE("a new stream shows the subtitle file again")
{
    SubtitledFixture f;
    f.play(f.subtitled());
    f.player.reportDuration(3600);
    f.player.playTo(60);
    CHECK(f.video->selectQuality("720p"));
    f.run();
    CHECK(f.player.opens.size() == 2);
    CHECK(f.item().subtitleFile);
}

TEST_CASE("a subtitle that cannot be loaded leaves the film playing and says so")
{
    SubtitledFixture f;
    std::string message;
    SUBCASE("because the server does not have it")
    {
        f.subtitles.clear();
        message = "The selected subtitle is unavailable. Select another track.";
    }
    SUBCASE("because the player cannot read it")
    {
        f.player.readsSubtitles = false;
        message = "The selected subtitle could not be loaded.";
    }
    f.play(f.subtitled());
    CHECK(f.state() == "playing");
    REQUIRE(f.subtitleFailures().size() == 1);
    CHECK(f.subtitleFailures()[0] == message);
    CHECK(f.video->delivery()->subtitleDelivery == "off");
    CHECK(f.video->delivery()->selectedSubtitleKey.empty());
    CHECK(f.video->request().subtitle.key.empty());
    CHECK(f.video->errorMessage().empty());
}

TEST_CASE("the timing of a subtitle in the picture asks for a new picture at the position")
{
    VideoFixture f;
    f.kind = "encoded";
    f.delivery = Json::object({{"subtitleDelivery", "burn-in"}});
    VideoRequest request = f.film();
    request.subtitle.key = "s1";
    f.play(request);
    f.player.playTo(75);
    f.holdsDeliveries = true;
    f.video->setSubtitleOffset(100);
    CHECK(f.video->waiting()->changed == VideoWait::Changed::Subtitles);
    f.run();
    f.video->setSubtitleOffset(200);
    f.video->setSubtitleOffset(300);
    f.holdsDeliveries = false;
    f.run();
    // The steps taken during the first renewal travel together in the next one.
    REQUIRE(f.deliveries.size() == 3);
    CHECK(f.deliveries[1]["subtitleOffsetMs"].integer() == 100);
    CHECK(f.deliveries[2]["subtitleOffsetMs"].integer() == 300);
    CHECK(f.signs.back()["subtitleOffsetMs"].integer() == 300);
    CHECK(f.signs.back()["position"].number() == 75);
    CHECK(f.state() == "playing");
    CHECK(f.waiting().empty());
}

TEST_CASE("another subtitle than the one in the picture needs a new picture")
{
    VideoFixture f;
    f.kind = "encoded";
    f.delivery = Json::object({{"subtitleDelivery", "burn-in"}});
    VideoRequest request = f.film();
    request.subtitle.key = "s1";
    f.play(request);
    f.player.playTo(75);
    CHECK(f.video->selectSubtitle({}));
    CHECK(f.waiting() == "change");
    f.delivery = Json::object({{"subtitleDelivery", "off"}});
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.deliveries[1]["selectedSubtitleKey"].string().empty());
    CHECK(f.signs.back()["position"].number() == 75);
}

TEST_CASE("a subtitle of pictures chosen in an encoded stream needs a new picture")
{
    VideoFixture f;
    f.kind = "encoded";
    f.delivery = Json::object({{"subtitleDelivery", "off"}});
    f.play(f.film());
    f.player.playTo(75);
    VideoSubtitle pictures{.key = "s4", .revision = {}, .stream = 4, .title = {}, .language = {}, .fontKeys = {}};
    pictures.isText = false;
    CHECK(f.video->selectSubtitle(pictures));
    CHECK(f.waiting() == "change");
    f.delivery = Json::object({{"selectedSubtitleKey", "s4"}, {"subtitleDelivery", "burn-in"}});
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.deliveries[1]["selectedSubtitleKey"].string() == "s4");
    CHECK(f.signs.back()["selectedSubtitleKey"].string() == "s4");
    CHECK(f.signs.back()["position"].number() == 75);
    CHECK(f.state() == "playing");
    CHECK(f.waiting().empty());
}

TEST_CASE("an encoded stream leaves out the texts of the video's file, so they are loaded beside it")
{
    VideoFixture f;
    f.kind = "encoded";
    f.subtitles = {{"s3", {"ass", "[Script Info]"}}, {"s4", {"vtt", "WEBVTT"}}};
    f.delivery = Json::object({{"selectedSubtitleKey", "s3"}, {"subtitleDelivery", "independent"}});
    VideoRequest request = f.film();
    request.subtitle.key = "s3";
    request.subtitle.stream = 3;
    f.play(request);
    REQUIRE(f.item().subtitleFile);
    CHECK(f.item().subtitleFile->bytes == "[Script Info]");
    // The server draws every subtitle into the picture that it is asked to encode with.
    CHECK_FALSE(f.signs.back().contains("selectedSubtitleKey"));
    CHECK(f.video->selectSubtitle({.key = "s4", .revision = {}, .stream = 4, .title = {}, .language = {}, .fontKeys = {}}));
    f.run();
    REQUIRE(f.item().subtitleFile);
    CHECK(f.item().subtitleFile->bytes == "WEBVTT");
    CHECK(f.deliveries.size() == 1);
}

TEST_CASE("a subtitle file runs with the film, wherever the server's stream begins in it")
{
    VideoFixture f;
    f.kind = "encoded";
    f.leadIn = 10;
    f.subtitles = {{"s4", {"vtt", "WEBVTT"}}};
    f.delivery = Json::object({{"selectedSubtitleKey", "s4"}, {"subtitleDelivery", "independent"}});
    VideoRequest request = f.film(500);
    request.subtitle.key = "s4";
    request.subtitle.stream = 4;
    f.play(request);
    REQUIRE(f.item().subtitleFile);
    // The player's clock begins at 490 seconds of the film.
    CHECK(f.item().subtitleDelay == -490);
    f.video->setSubtitleOffset(500);
    CHECK(f.item().subtitleDelay == -489.5);
    f.video->seek(700);
    f.run();
    CHECK(f.item().subtitleDelay == -689.5);
}

TEST_CASE("a subtitle file stays on when the player lists its tracks again")
{
    SubtitledFixture f;
    VideoRequest request = f.subtitled();
    request.audioStreamIndex = 2;
    f.delivery.set("selection", *Json::parse(R"({"container": "mp4", "transport": "hls", "videoStreamIndex": 0, "audioStreamIndex": 2})"));
    SUBCASE("in an encoded stream") { f.kind = "encoded"; }
    SUBCASE("in a stream that the server kept") { f.kind = "cached"; }
    SUBCASE("in a file whose tracks were not known at first") { f.player.knowsTracks = false; }
    f.play(request);
    REQUIRE(f.item().subtitleFile);
    CHECK(f.item().showsSubtitleFile);

    f.player.knowsTracks = true;
    f.player.handlers().contentsChanged(f.player.currentId(), {});
    CHECK(f.item().showsSubtitleFile);
    if (f.kind == "original") CHECK(f.player.items[0].tracks[TrackKind::Audio] == 2);
    CHECK(f.subtitleFailures().empty());
}

TEST_CASE("a stream that the server kept leaves out the texts of the video's file as well")
{
    VideoFixture f;
    f.kind = "cached";
    f.subtitles = {{"s3", {"ass", "[Script Info]"}}};
    f.play(f.film());
    CHECK(f.video->selectSubtitle({.key = "s3", .revision = {}, .stream = 3, .title = {}, .language = {}, .fontKeys = {}}));
    f.run();
    REQUIRE(f.item().subtitleFile);
    CHECK(f.item().showsSubtitleFile);
}

TEST_CASE("another sound than the one in the server's stream needs another stream")
{
    VideoFixture f;
    SUBCASE("which it encodes") { f.kind = "encoded"; }
    SUBCASE("which it kept") { f.kind = "cached"; }
    VideoRequest request = f.film();
    request.audioStreamIndex = 1;
    f.playTo(75, request);
    CHECK(f.video->selectAudio(2));
    REQUIRE(f.waiting() == "change");
    CHECK(f.video->waiting()->changed == VideoWait::Changed::Audio);
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.deliveries[1]["audioStreamIndex"].integer() == 2);
    CHECK(f.player.opens.size() == 2);
    CHECK(f.video->position() == 75);
    CHECK(f.state() == "playing");
    if (f.kind == "encoded") {
        CHECK(f.signs.back()["audioStreamIndex"].integer() == 2);
        CHECK(f.signs.back()["position"].number() == 75);
    }

    CHECK(f.video->selectAudio(2));
    f.run();
    CHECK(f.deliveries.size() == 2);
}

TEST_CASE("the sound that the server chose for its stream is not asked for again")
{
    VideoFixture f;
    f.kind = "encoded";
    f.delivery = *Json::parse(R"({"selection": {"container": "mp4", "transport": "hls", "videoStreamIndex": 0, "audioStreamIndex": 1}})");
    f.play(f.film());
    CHECK(f.video->selectAudio(1));
    f.run();
    CHECK(f.deliveries.size() == 1);
    CHECK(f.video->selectAudio(2));
    f.delivery = *Json::parse(R"({"selection": {"container": "mp4", "transport": "hls", "videoStreamIndex": 0, "audioStreamIndex": 2}})");
    f.run();
    CHECK(f.deliveries.size() == 2);
}

TEST_CASE("a sound chosen before the film is open plays from its start")
{
    VideoFixture f;
    VideoRequest request = f.film();
    request.audioStreamIndex = 1;
    SUBCASE("before the server has answered")
    {
        f.holdsDeliveries = true;
        f.play(request);
        CHECK(f.video->selectAudio(2));
        f.holdsDeliveries = false;
        f.run();
        CHECK(f.deliveries.back()["audioStreamIndex"].integer() == 2);
    }
    SUBCASE("while the player opens the file")
    {
        f.player.opening = test::FakePlayer::Opening::NeverAnswers;
        f.play(request);
        CHECK(f.video->selectAudio(2));
        f.player.openNow();
        CHECK(f.deliveries.size() == 1);
    }
    CHECK(f.player.opens.size() == 1);
    CHECK(f.player.items[0].tracks[TrackKind::Audio] == 2);
    // The file has no such stream.
    CHECK_FALSE(f.video->selectAudio(9));
    CHECK(f.video->request().audioStreamIndex == 2);
}

TEST_CASE("a player without subtitles gets them in the picture")
{
    PlayerAbilities abilities = test::FakePlayer::allAbilities();
    abilities.subtitles = false;
    SubtitledFixture f(abilities);
    f.delivery = Json::object();
    f.play(f.film());
    CHECK(f.deliveries[0]["subtitleRendererSupported"] == Json(false));
    f.player.playTo(75);
    f.kind = "encoded";
    f.delivery = Json::object({{"selectedSubtitleKey", f.first}, {"subtitleDelivery", "burn-in"}});
    CHECK(f.video->selectSubtitle(f.chosen(f.first)));
    CHECK(f.waiting() == "change");
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.deliveries[1]["selectedSubtitleKey"].string() == f.first);
    CHECK(f.signs.back()["selectedSubtitleKey"].string() == f.first);
    CHECK(f.signs.back()["position"].number() == 75);
    CHECK(f.state() == "playing");
    CHECK(f.asked("/api/videos/video-1/subtitle-assets/" + f.first + "/sign") == 0);

    f.player.playTo(5);
    f.video->setSubtitleOffset(500);
    f.run();
    REQUIRE(f.deliveries.size() == 3);
    CHECK(f.signs.back()["subtitleOffsetMs"].integer() == 500);
    CHECK(f.signs.back()["position"].number() == 80);
}

namespace {

/** A subtitle in the film's file. */
VideoSubtitle inFile(int stream, const std::string &codec)
{
    return {.key = "s" + std::to_string(stream), .revision = {}, .stream = stream, .title = {}, .language = "da", .fontKeys = {},
            .codec = codec, .isText = codec != "hdmv_pgs_subtitle"};
}

/** The player reports the tracks of what it has open. */
void readsTracks(VideoFixture &f)
{
    ItemContents contents;
    contents.audioTracks.resize(2);
    contents.subtitleTracks.resize(2);
    f.player.handlers().contentsChanged(f.player.currentId(), contents);
}

/** A film on a player that draws plain text and pictures, and no styles. */
struct PlainFixture : VideoFixture
{
    PlainFixture() : VideoFixture(plain()) {}

    static PlayerAbilities plain()
    {
        PlayerAbilities abilities = test::FakePlayer::allAbilities();
        abilities.styledSubtitles = false;
        return abilities;
    }

    void serve(const std::string &as, const std::string &key, const std::string &subtitleDelivery)
    {
        kind = as;
        delivery = Json::object({{"selectedSubtitleKey", key}, {"subtitleDelivery", subtitleDelivery}});
    }
};

} // namespace

TEST_CASE("a player of plain text gets a text of the original file beside it, and pictures from the file")
{
    PlainFixture f;
    f.subtitles = {{"s3", {"vtt", "WEBVTT"}}};
    f.serve("original", "s3", "independent");
    VideoRequest request = f.film();
    request.subtitle = inFile(3, "subrip");
    f.play(request);
    CHECK(f.deliveries[0]["subtitleRendererSupported"].boolean(true));
    CHECK(f.deliveries[0]["selectsTracksInFile"].boolean());
    REQUIRE(f.item().subtitleFile);
    CHECK(f.item().subtitleFile->format == "vtt");
    CHECK_FALSE(f.item().tracks.at(TrackKind::Subtitle));

    CHECK(f.video->selectSubtitle(inFile(4, "hdmv_pgs_subtitle")));
    CHECK_FALSE(f.item().subtitleFile);
    CHECK(f.item().tracks.at(TrackKind::Subtitle) == 4);
    CHECK(f.video->selectSubtitle(inFile(3, "subrip")));
    CHECK_FALSE(f.item().tracks.at(TrackKind::Subtitle));
    f.run();
    CHECK(f.item().subtitleFile);
    CHECK(f.deliveries.size() == 1);
}

TEST_CASE("a player of plain text gets a styled subtitle in the picture")
{
    PlainFixture f;
    VideoSubtitle styled = inFile(3, "ass");
    SUBCASE("from the film's file") {}
    SUBCASE("in the older format") { styled = inFile(3, "ssa"); }
    SUBCASE("from a file beside it")
    {
        styled = inFile(3, "ass");
        styled.key = f.subtitleKey('1');
        styled.stream.reset();
    }
    f.serve("encoded", styled.key, "burn-in");
    VideoRequest request = f.film();
    request.subtitle = styled;
    f.play(request);
    CHECK(f.deliveries[0]["subtitleRendererSupported"] == Json(false));
    CHECK(f.signs.back()["selectedSubtitleKey"].string() == styled.key);
    CHECK_FALSE(f.item().subtitleFile);

    // One without styles brings the file back, and the styled one the server's picture.
    f.player.playTo(75);
    f.subtitles = {{"s4", {"vtt", "WEBVTT"}}};
    f.serve("original", "s4", "independent");
    CHECK(f.video->selectSubtitle(inFile(4, "subrip")));
    REQUIRE(f.waiting() == "change");
    CHECK(f.video->waiting()->changed == VideoWait::Changed::Subtitles);
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.deliveries[1]["subtitleRendererSupported"].boolean(true));
    CHECK(f.item().subtitleFile);
    CHECK(f.player.current().start == 75);

    f.serve("encoded", styled.key, "burn-in");
    CHECK(f.video->selectSubtitle(styled));
    CHECK(f.waiting() == "change");
    f.run();
    REQUIRE(f.deliveries.size() == 3);
    CHECK(f.deliveries[2]["subtitleRendererSupported"] == Json(false));
    CHECK_FALSE(f.item().subtitleFile);
    CHECK(f.asked("/api/videos/video-1/subtitle-assets/" + styled.key + "/sign") == 0);
}

TEST_CASE("a downloaded film has its subtitles in its file only")
{
    PlainFixture f;
    f.play(f.file());
    CHECK(f.video->selectSubtitle(inFile(3, "subrip")));
    CHECK(f.item().tracks.at(TrackKind::Subtitle) == 3);
    CHECK(f.video->selectSubtitle(inFile(4, "ass")));
    CHECK(f.item().tracks.at(TrackKind::Subtitle) == 4);
    f.run();
    CHECK(f.http.count() == 0);
}

TEST_CASE("the choice of a stream says what the server knows of it")
{
    VideoFixture f;
    const SubtitleTrack beside{.key = f.subtitleKey('1'), .sourceKind = "sidecar", .listingRevision = {}, .fontKeys = {}, .index = {},
                               .language = "da", .title = {}, .codec = "srt"};
    SubtitleTrack text = beside;
    text.key = "s3";
    text.index = 3;
    SubtitleTrack pictures = text;
    pictures.key = "s4";
    pictures.index = 4;
    pictures.language = "en";
    pictures.codec = "hdmv_pgs_subtitle";
    f.video->setFileTracks({{.key = "a1", .index = 1, .language = "eng", .title = {}, .codec = "truehd", .channels = 8},
                            {.key = "a2", .index = 2, .language = "dan", .title = {}, .codec = "ac3", .channels = 6}},
                           {beside, text, pictures});
    VideoRequest request = f.film();
    request.audioStreamIndex = 2;
    request.subtitle = inFile(4, "hdmv_pgs_subtitle");
    f.play(request);
    CHECK(f.player.choices == std::vector<TrackChoice>{
        {.kind = TrackKind::Audio, .stream = 2, .place = 1, .count = 2, .codec = "ac3", .language = "dan", .channels = 6},
        {.kind = TrackKind::Subtitle, .stream = 4, .place = 1, .count = 2, .codec = "hdmv_pgs_subtitle", .language = "en"}});
    CHECK(f.video->selectAudio(1));
    CHECK(f.player.choices.back() == TrackChoice{.kind = TrackKind::Audio, .stream = 1, .place = 0, .count = 2, .codec = "truehd", .language = "eng", .channels = 8});
    CHECK(f.video->selectSubtitle({}));
    CHECK(f.player.choices.back() == TrackChoice{.kind = TrackKind::Subtitle});
}

TEST_CASE("a stream that the player cannot tell from others comes from the server")
{
    VideoFixture f;
    f.player.unclear = {2, 4};
    f.playTo(75);
    readsTracks(f);
    f.kind = "encoded";
    VideoWait::Changed changed = VideoWait::Changed::Audio;
    SUBCASE("when it is a sound")
    {
        CHECK(f.video->selectAudio(2));
    }
    SUBCASE("when it is a subtitle of pictures")
    {
        changed = VideoWait::Changed::Subtitles;
        f.delivery = Json::object({{"selectedSubtitleKey", "s4"}, {"subtitleDelivery", "burn-in"}});
        CHECK(f.video->selectSubtitle(inFile(4, "hdmv_pgs_subtitle")));
    }
    REQUIRE(f.waiting() == "change");
    CHECK(f.video->waiting()->changed == changed);
    f.run();
    REQUIRE(f.deliveries.size() == 2);
    CHECK(f.deliveries[0]["selectsTracksInFile"].boolean());
    CHECK_FALSE(f.deliveries[1]["selectsTracksInFile"].boolean(true));
    if (changed == VideoWait::Changed::Audio) CHECK(f.deliveries[1]["audioStreamIndex"].integer() == 2);
    else CHECK(f.deliveries[1]["selectedSubtitleKey"].string() == "s4");
    CHECK(f.signs.back()["position"].number() == 75);
    CHECK(f.state() == "playing");

    // One that it finds comes from the file again.
    f.kind = "original";
    f.delivery = Json::object();
    if (changed == VideoWait::Changed::Audio) CHECK(f.video->selectAudio(1));
    else CHECK(f.video->selectSubtitle({}));
    f.run();
    REQUIRE(f.deliveries.size() == 3);
    CHECK(f.deliveries[2]["selectsTracksInFile"].boolean());
    if (changed == VideoWait::Changed::Audio) CHECK(f.item().tracks.at(TrackKind::Audio) == 1);
}

TEST_CASE("a stream that the player does not find at the start comes from the server once the tracks are read")
{
    VideoFixture f;
    f.player.unclear = {2};
    VideoRequest request = f.film(75);
    request.audioStreamIndex = 2;
    f.play(request);
    // It has read nothing yet.
    f.player.handlers().contentsChanged(f.player.currentId(), {});
    f.run();
    CHECK(f.deliveries.size() == 1);
    // The server answers with the file when the sound is its default one.
    SUBCASE("in a stream") { f.kind = "encoded"; }
    SUBCASE("in the same file") {}
    for (int times = 0; times < 2; ++times) {
        readsTracks(f);
        f.run();
        REQUIRE(f.deliveries.size() == 2);
        CHECK_FALSE(f.deliveries[1]["selectsTracksInFile"].boolean(true));
        CHECK(f.deliveries[1]["audioStreamIndex"].integer() == 2);
        CHECK(f.player.opens.size() == 2);
        CHECK(f.state() == "playing");
        CHECK(f.waiting().empty());
        CHECK(f.video->position() == 75);
    }
    if (f.kind == "encoded") return;
    CHECK(f.video->selectAudio(1));
    CHECK(f.item().tracks.at(TrackKind::Audio) == 1);
    f.run();
    CHECK(f.deliveries.size() == 2);
}

TEST_CASE("nobody makes another stream of a downloaded film")
{
    VideoFixture f;
    f.player.unclear = {2, 4};
    VideoRequest request = f.file();
    request.audioStreamIndex = 2;
    f.play(request);
    readsTracks(f);
    CHECK_FALSE(f.video->selectAudio(2));
    CHECK_FALSE(f.video->selectSubtitle(inFile(4, "hdmv_pgs_subtitle")));
    f.run();
    CHECK(f.state() == "playing");
    CHECK(f.http.count() == 0);
}

TEST_CASE("a player that cannot choose a stream or move the sound gets both from the server")
{
    PlayerAbilities abilities = test::FakePlayer::allAbilities();
    abilities.trackSelection = abilities.audioDelay = false;
    VideoFixture f(abilities);
    f.play(f.film());
    CHECK_FALSE(f.deliveries[0]["selectsTracksInFile"].boolean());
    f.player.playTo(75);
    f.kind = "encoded";
    CHECK(f.video->selectAudio(2));
    CHECK(f.video->waiting()->changed == VideoWait::Changed::Audio);
    // A choice during the renewal replaces the one that was asked for.
    CHECK(f.video->selectAudio(3));
    f.run();
    REQUIRE(f.deliveries.size() == 3);
    CHECK(f.deliveries[1]["audioStreamIndex"].integer() == 2);
    CHECK(f.deliveries[2]["audioStreamIndex"].integer() == 3);
    CHECK(f.signs.size() == 1);
    CHECK(f.signs[0]["audioStreamIndex"].integer() == 3);
    f.video->setAudioOffset(-200);
    f.run();
    CHECK(f.signs.back()["audioOffsetMs"].integer() == -200);
}
