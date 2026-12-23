#include "playback/music_fixture.h"

#include <doctest/doctest.h>

#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::song;
using test::songs;
using Fixture = test::MusicFixture;
using Ids = std::vector<std::string>;

namespace {

/** One track of 200 seconds that has played for a minute. */
struct PlayingFixture : Fixture
{
    PlayingFixture()
    {
        start({song("a", 200)});
        player.playTo(60);
    }

    void loseServer()
    {
        down = true;
        player.end(PlayerEnd::Failed);
    }
};

} // namespace

TEST_CASE("an interrupted track goes on where it was, from its own file")
{
    PlayingFixture f;
    f.loseServer();
    CHECK(f.playback->state() == MusicState::Loading);
    CHECK(f.playback->isRecovering());
    CHECK(f.playback->position() == 60);
    f.advance(20s);
    CHECK(f.player.opens.size() == 1);

    f.down = false;
    while (f.playback->state() == MusicState::Loading) f.advance(100ms);
    CHECK(f.playback->state() == MusicState::Playing);
    REQUIRE(f.player.opens.size() == 2);
    CHECK(f.player.opens.back().start == 60);
    // The outage explains the failure.
    CHECK_FALSE(f.deliveries.back().contains("sourcePlaybackFailed"));
    f.player.playTo(60.2);
    CHECK(f.playback->isRecovering());
    f.player.playTo(61);
    CHECK_FALSE(f.playback->isRecovering());
    f.run();
    CHECK(f.playedIds() == Ids{"a"});
}

TEST_CASE("after two minutes without the server playback gives up, and play tries again")
{
    PlayingFixture f;
    f.loseServer();
    f.advance(3min);
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "Playback was interrupted and could not reconnect. Press play to try again.");
    CHECK_FALSE(f.playback->isRecovering());
    CHECK(f.count(&MusicChange::failed) == 1);

    f.down = false;
    f.playback->togglePause();
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.back().start == 60);
}

TEST_CASE("a track that was given up does not go on in a queue that another device left here")
{
    PlayingFixture f;
    f.loseServer();
    f.advance(3min);
    REQUIRE(f.playback->state() == MusicState::Error);
    f.playback->mirrorQueue(songs({"x", "y"}), 1, true);
    f.playback->endMirror(true);
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.playback->position() == 0);
    f.down = false;
    f.playback->play();
    f.run();
    CHECK(f.playing() == "y");
    CHECK(f.player.opens.back().start == 0);
}

TEST_CASE("pausing and seeking act on an interrupted track")
{
    PlayingFixture f;
    f.loseServer();
    f.playback->pause();
    CHECK(f.playback->state() == MusicState::Paused);
    f.playback->seek(90);
    f.down = false;
    f.advance(3min);
    CHECK(f.playback->state() == MusicState::Paused);
    CHECK(f.player.opens.size() == 1);
    f.playback->resume();
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.back().start == 90);
}

TEST_CASE("a source that stays silent counts as an interruption")
{
    PlayingFixture f;
    f.player.handlers().waitingChanged(f.player.currentId(), true);
    CHECK(f.playback->isBuffering());
    f.advance(9s);
    CHECK(f.player.opens.size() == 1);
    // Paused, it may wait for as long as it likes.
    f.playback->pause();
    CHECK_FALSE(f.playback->isBuffering());
    f.advance(1min);
    CHECK(f.player.opens.size() == 1);
    f.playback->resume();
    f.advance(11s);
    REQUIRE(f.player.opens.size() == 2);
    CHECK(f.player.opens.back().start == 60);
}

TEST_CASE("a server that does not say how a track plays is asked again")
{
    Fixture f;
    f.silentTracks = {"a"};
    f.start({song("a", 200)});
    f.advance(9s);
    CHECK_FALSE(f.playback->isRecovering());
    f.advance(2s);
    CHECK(f.playback->isRecovering());
    f.silentTracks.clear();
    f.advance(15s);
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("a busy server is asked again, and a refusal is final")
{
    Fixture f;
    f.refusalReason = "too_many";
    f.refusalStatus = 429;
    f.start({song("a", 200)});
    CHECK(f.playback->isRecovering());
    f.refusalStatus = 409;
    f.advance(30s);
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "Refused.");
    CHECK(f.playback->errorReason() == "too_many");
}

TEST_CASE("a track that ends early goes on where it stopped, and at the same place again that is its end")
{
    PlayingFixture f;
    f.player.playTo(80);
    f.player.end();
    CHECK(f.playback->isRecovering());
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.back().start == 80);
    f.player.playTo(81);
    f.player.end();
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.count(&MusicChange::finished) == 1);
}

TEST_CASE("a track that ends early somewhere else is tried again")
{
    PlayingFixture f;
    f.player.end();
    f.run();
    f.player.playTo(120);
    f.player.end();
    CHECK(f.playback->isRecovering());
    f.run();
    CHECK(f.player.opens.back().start == 120);
}

TEST_CASE("a file that the player refuses is asked for as an encode, once")
{
    Fixture f;
    f.player.opening = test::FakePlayer::Opening::Fails;
    f.start({song("a", 200)});
    f.run();
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "The track could not be played.");
    REQUIRE(f.deliveries.size() == 2);
    CHECK_FALSE(f.deliveries[0].contains("sourcePlaybackFailed"));
    CHECK(f.deliveries[1]["sourcePlaybackFailed"].boolean());
    CHECK(f.plays.empty());
}

TEST_CASE("a track that cannot play here says why")
{
    Fixture f;
    f.incompatibility = "audio_transcoding_disabled";
    f.start({song("a", 200)});
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "This audio needs re-encoding, which is disabled in the server's settings.");
    CHECK(f.playback->errorReason() == "audio_transcoding_disabled");
}

TEST_CASE("a player that cannot open says why, or the core does")
{
    Fixture f;
    f.player.broken = "libmpv is missing.";
    f.start({song("a", 200)});
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "libmpv is missing.");
    f.player.broken = "";
    f.playback->play();
    f.run();
    CHECK(f.playback->errorMessage() == "The track could not be played.");
}

TEST_CASE("without a sound output no other version is asked for")
{
    PlayingFixture f;
    f.player.end(PlayerEnd::NoOutput);
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "No sound output could be opened. Check the audio output, then press play.");
    f.run();
    CHECK(f.deliveries.size() == 1);
    f.playback->togglePause();
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("an expired address is renewed for the same file")
{
    PlayingFixture f;
    f.clock.jump(2h);
    f.player.end(PlayerEnd::Failed);
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    REQUIRE(f.deliveries.size() == 2);
    CHECK_FALSE(f.deliveries[1].contains("sourcePlaybackFailed"));
    CHECK(f.player.opens.back().start == 60);
}

TEST_CASE("an encode that ends before all of it has arrived is requested again")
{
    Fixture f;
    f.encodedTracks = {"a"};
    f.start({song("a", 200)});
    CHECK(f.playback->state() == MusicState::Playing);
    const BufferId first = f.player.current().buffer;
    CHECK(first != 0);
    CHECK(f.player.current().url.empty());
    f.player.handlers().bufferWanted(first);
    f.run();
    f.player.playTo(40);
    f.player.end();
    f.run();
    REQUIRE(f.player.opens.size() == 2);
    CHECK(f.player.opens.back().start == 40);
    CHECK(f.player.opens.back().buffer != first);
    CHECK(f.player.buffers[first].dropped);
    CHECK_FALSE(f.http.at(f.encodes.at(0)).isOpen());
}

TEST_CASE("an encode has a position only once the whole of it has arrived")
{
    Fixture f;
    f.encodedTracks = {"a"};
    f.start({song("a", 200)});
    const BufferId buffer = f.player.current().buffer;
    f.player.handlers().bufferWanted(buffer);
    f.run();
    f.playback->seek(50);
    f.run();
    CHECK(f.player.seeks.empty());
    CHECK(f.player.opens.back().start == 50);
    CHECK(f.player.opens.back().buffer == buffer);
    f.http.at(f.encodes.at(0)).answer(200);
    f.clock.settle();
    CHECK(f.player.buffers[buffer].whole == true);
    f.playback->seek(70);
    CHECK(f.player.seeks == std::vector{70.0});
    f.player.end();
    CHECK(f.playback->state() == MusicState::Idle);
}

TEST_CASE("the bytes of an encode show that the server still works on it")
{
    Fixture f;
    f.encodedTracks = {"a"};
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.start({song("a", 200)});
    const BufferId buffer = f.player.current().buffer;
    f.player.handlers().bufferWanted(buffer);
    for (int i = 0; i < 5; ++i) {
        f.advance(8s);
        f.player.handlers().bufferGrew(buffer);
    }
    CHECK_FALSE(f.playback->isRecovering());
    f.advance(11s);
    CHECK(f.playback->isRecovering());
}
