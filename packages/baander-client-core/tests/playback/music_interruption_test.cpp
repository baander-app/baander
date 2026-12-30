#include "playback/music_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <ranges>
#include <set>
#include <string>
#include <utility>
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

constexpr const char *kNotConverted = "This audio needs re-encoding, which is disabled in the server's settings.";

/** An app that skips the songs which need an encode, beside a server that makes none. */
struct SkippingFixture : Fixture
{
    explicit SkippingFixture(std::set<std::string> refused)
    {
        skipsRefused = true;
        incompatibility = "audio_transcoding_disabled";
        refusedTracks = std::move(refused);
        restart();
    }
};

std::string named(const std::string &songs, const std::string &why = kNotConverted)
{
    return songs + " cannot be played. " + why;
}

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

TEST_CASE("an app that waits for ten minutes goes on after nine and stays silent after eleven")
{
    Fixture f;
    f.patience = 10min;
    f.restart();
    f.start({song("a", 200)});
    f.player.playTo(60);
    f.down = true;
    f.player.end(PlayerEnd::Failed);
    SUBCASE("nine")
    {
        f.advance(9min);
        CHECK(f.playback->isRecovering());
        f.down = false;
        f.advance(15s);
        CHECK(f.playback->state() == MusicState::Playing);
        CHECK(f.player.opens.back().start == 60);
    }
    SUBCASE("eleven")
    {
        f.advance(11min);
        CHECK(f.playback->state() == MusicState::Error);
        f.down = false;
        f.advance(1min);
        CHECK(f.playback->state() == MusicState::Error);
        CHECK(f.player.opens.size() == 1);
    }
}

TEST_CASE("another connection brings an interrupted track back at once")
{
    PlayingFixture f;
    SUBCASE("that waits for the server")
    {
        f.loseServer();
        f.advance(1min);
        f.down = false;
        f.playback->networkChanged();
        f.run();
        CHECK(f.playback->state() == MusicState::Playing);
    }
    SUBCASE("that waits for data")
    {
        f.player.handlers().waitingChanged(f.player.currentId(), true);
        f.playback->networkChanged();
        f.run();
    }
    SUBCASE("that breaks off a moment later")
    {
        f.playback->networkChanged();
        f.run();
        CHECK(f.player.opens.size() == 1);
        f.player.end(PlayerEnd::Failed);
        f.run();
    }
    CHECK(f.playback->state() == MusicState::Playing);
    REQUIRE(f.player.opens.size() == 2);
    CHECK(f.player.opens.back().start == 60);
    // The connection explains the failure, and not the file.
    CHECK_FALSE(f.deliveries.back().contains("sourcePlaybackFailed"));
}

TEST_CASE("a track that was paused while it waited stays paused when the network returns")
{
    PlayingFixture f;
    f.loseServer();
    f.advance(10s);
    f.playback->pause();
    f.down = false;
    f.playback->networkChanged();
    f.advance(1min);
    CHECK(f.playback->state() == MusicState::Paused);
    CHECK(f.player.opens.size() == 1);
}

TEST_CASE("a box that plays what it is sent waits only in an app that wants that")
{
    Fixture f;
    f.local = false;
    f.platform = "tv";
    SUBCASE("which it does")
    {
        f.alwaysReconnects = true;
        f.restart();
        f.start({song("a", 200), song("b", 200)});
        f.player.playTo(60);
        f.down = true;
        f.player.end(PlayerEnd::Failed);
        f.advance(1min);
        CHECK(f.playback->isRecovering());
        f.down = false;
        f.advance(15s);
        CHECK(f.playback->state() == MusicState::Playing);
        CHECK(f.player.opens.back().start == 60);
    }
    SUBCASE("which it does not")
    {
        f.restart();
        f.start({song("a", 200)});
        f.player.playTo(60);
        f.down = true;
        f.player.end(PlayerEnd::Failed);
        f.run();
        CHECK(f.playback->state() == MusicState::Error);
    }
}

TEST_CASE("a box tells whoever sent a song at once that the server is too busy for it")
{
    Fixture f;
    f.local = false;
    f.alwaysReconnects = true;
    f.restart();
    f.refusalReason = "stream_limit";
    f.refusalStatus = 429;
    f.start({song("a", 200)});
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorReason() == "stream_limit");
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

namespace {

/** The present item opens slowly from this place. */
void arriveSlowly(Fixture &f, double start)
{
    REQUIRE(f.player.opens.size() == 1);
    const auto arrives = [&f](int seconds) {
        for (int passed = 0; passed < seconds; ++passed) {
            f.advance(1s);
            f.player.handlers().loading(f.player.currentId());
        }
    };
    arrives(40);
    CHECK(f.player.opens.size() == 1);
    SUBCASE("until it opens")
    {
        f.player.openNow();
        CHECK(f.playback->state() == MusicState::Playing);
        // It waits again further on.
        f.player.handlers().waitingChanged(f.player.currentId(), true);
        arrives(25);
        CHECK(f.player.opens.size() == 1);
    }
    SUBCASE("until nothing comes any more")
    {
        f.advance(9s);
        CHECK_FALSE(f.playback->isRecovering());
        f.advance(2s);
        CHECK(f.playback->isRecovering());
        REQUIRE(f.player.opens.size() == 2);
        CHECK(f.player.opens.back().start == start);
        // The same holds for the next connection.
        arrives(40);
        CHECK(f.player.opens.size() == 2);
        f.advance(30s);
        CHECK(f.player.opens.size() > 2);
    }
}

} // namespace

TEST_CASE("a file that arrives slowly is waited for")
{
    Fixture f;
    f.patience = 10min;
    f.restart();
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    SUBCASE("for a song")
    {
        f.start({song("a", 200)});
        arriveSlowly(f, 0);
    }
    SUBCASE("for a book")
    {
        f.playback->playFiles({Json::object({{"kind", "spoken"}, {"publicId", "part-1"}, {"length", 144'000}})}, 0, 5000, false);
        f.run();
        arriveSlowly(f, 5000);
    }
}

namespace {

/** Bytes come every second and never a sound. Returns the minutes until playback gives up. */
double trickle(Fixture &f)
{
    seconds passed{0};
    for (; f.playback->state() != MusicState::Error && passed < 1h; ++passed) {
        f.advance(1s);
        if (!f.player.items.empty()) f.player.handlers().loading(f.player.currentId());
    }
    CHECK(f.playback->errorMessage() == "Playback was interrupted and could not reconnect. Press play to try again.");
    return static_cast<double>(passed.count()) / 60;
}

} // namespace

TEST_CASE("a file whose bytes trickle in without a sound is given up after ten minutes")
{
    Fixture f;
    f.patience = 10min;
    f.restart();
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    SUBCASE("that never opens")
    {
        f.start({song("a", 200)});
        CHECK(trickle(f) == doctest::Approx(10.5).epsilon(0.06));
        CHECK(f.player.opens.size() < 5);
    }
    SUBCASE("of a book")
    {
        f.playback->playFiles({Json::object({{"kind", "spoken"}, {"publicId", "part-1"}, {"length", 144'000}})}, 0, 5000, false);
        f.run();
        CHECK(trickle(f) == doctest::Approx(10.5).epsilon(0.06));
    }
    SUBCASE("that broke off once")
    {
        f.start({song("a", 200)});
        f.advance(1min);
        CHECK(trickle(f) < 10);
    }
    SUBCASE("and one that is chosen then has its own ten")
    {
        f.start({song("a", 200), song("b", 200)});
        for (int passed = 0; passed < 540; ++passed) {
            f.advance(1s);
            f.player.handlers().loading(f.player.currentId());
        }
        REQUIRE(f.player.opens.size() == 1);
        f.playback->playAt(1);
        f.run();
        CHECK(trickle(f) == doctest::Approx(10.5).epsilon(0.06));
        SUBCASE("which play begins anew")
        {
            f.playback->play();
            f.run();
            CHECK(trickle(f) == doctest::Approx(10.5).epsilon(0.06));
        }
    }
}

namespace {

constexpr const char *kNoOther = "audio_transcoding_disabled";

/** The app of a telephone, whose server has only the original of these. */
struct PlacelessFixture : Fixture
{
    explicit PlacelessFixture(bool converts)
    {
        skipsRefused = true;
        restart();
        servesOriginals = true;
        if (!converts) incompatibility = kNoOther;
    }
};

} // namespace

TEST_CASE("a song in whose file the player finds no places plays from its beginning where the server has no other version")
{
    PlacelessFixture f(false);
    f.start({song("a", 200), song("b", 200)});
    f.player.playTo(42);
    f.run();
    REQUIRE(f.playback->state() == MusicState::Playing);
    const auto jump = [&f](double to) {
        f.playback->seek(to);
        f.player.end(PlayerEnd::NoPlaces);
        f.advance(3s);
    };
    SUBCASE("after a jump") { jump(100); }
    SUBCASE("after another one")
    {
        jump(100);
        f.player.playTo(5);
        jump(50);
        CHECK(std::ranges::count(f.deliveries, true, [](const Json &asked) { return asked["sourcePlaybackFailed"].boolean(); }) == 2);
    }
    SUBCASE("after a start in the middle")
    {
        f.player.opening = test::FakePlayer::Opening::NeverAnswers;
        f.playback->startQueue({song("a", 200), song("b", 200)}, 0, 42, false);
        f.run();
        REQUIRE(f.player.opens.back().start == 42);
        f.player.opening = test::FakePlayer::Opening::Works;
        f.player.end(PlayerEnd::NoPlaces);
        f.advance(3s);
    }
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.shown() == "a");
    CHECK(f.playing() == "a");
    CHECK(f.player.opens.back().start == 0);
    CHECK(f.playback->position() == 0);
    CHECK(f.playback->errorMessage().empty());

    // It is not remembered as one that cannot play.
    f.playback->playAt(1);
    f.run();
    f.playback->playAt(0);
    f.run();
    CHECK(f.playing() == "a");
    CHECK_FALSE(f.deliveriesOf("a").back().contains("sourcePlaybackFailed"));
}

TEST_CASE("a song without places goes on at its place in the version that the server makes")
{
    PlacelessFixture f(true);
    f.start({song("a", 200)});
    f.player.playTo(42);
    f.encodedTracks = {"a"};
    f.playback->seek(100);
    f.player.end(PlayerEnd::NoPlaces);
    f.advance(3s);
    CHECK(f.deliveriesOf("a").back()["sourcePlaybackFailed"] == Json(true));
    CHECK(f.player.current().buffer != 0);
    CHECK(f.player.current().start == 100);
}

TEST_CASE("a book in whose file the player finds no places keeps its place and does not begin again")
{
    PlacelessFixture f(false);
    f.playback->playFiles({Json::object({{"kind", "spoken"}, {"publicId", "part-1"}, {"length", 3600}})}, 0, 0, false);
    f.run();
    f.player.playTo(42);
    f.playback->seek(1800);
    f.player.end(PlayerEnd::NoPlaces);
    // The first new address could have been that of a copy.
    f.advance(3s);
    if (!f.player.items.empty()) f.player.end(PlayerEnd::NoPlaces);
    f.advance(3s);
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->position() == 1800);
    for (const PlayerItem &opened : f.player.opens | std::views::drop(1)) CHECK(opened.start == 1800);
}

TEST_CASE("the bytes of an item that has been left count for nothing")
{
    Fixture f;
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.start({song("a", 200), song("b", 200)});
    const ItemId left = f.player.currentId();
    f.playback->next();
    f.run();
    for (int passed = 0; passed < 11; ++passed) {
        f.advance(1s);
        f.player.handlers().loading(left);
    }
    CHECK(f.playback->isRecovering());
}

TEST_CASE("a station that sends and never plays is given up")
{
    Fixture f;
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    f.playback->playRadio({.url = "https://radio.baander.app/one", .title = "One", .stationId = "station-1"});
    for (int passed = 0; passed < 120 && f.playback->state() == MusicState::Loading; ++passed) {
        f.advance(1s);
        f.player.handlers().loading(f.player.currentId());
    }
    CHECK(f.playback->state() == MusicState::Error);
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

TEST_CASE("a song that is refused for itself is skipped and named")
{
    SkippingFixture f({"b"});
    f.start(songs({"a", "b", "c", "d"}));
    CHECK(f.shown() == "a");
    CHECK(f.playback->errorMessage().empty());
    f.player.end();
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.shown() == "c");
    CHECK(f.playing() == "c");
    CHECK(f.queue.state().currentIndex == 2);
    CHECK(f.playback->errorMessage() == named("“The b”"));
    CHECK(f.playback->errorReason().empty());
    CHECK(f.count(&MusicChange::failed) == 0);
    CHECK(f.playedIds() == Ids{"a", "c"});
    f.player.end();
    CHECK(f.shown() == "d");
    CHECK(f.playback->errorMessage().empty());
}

TEST_CASE("a fade into the next song ends the word about a skipped one")
{
    SkippingFixture f({"a"});
    f.prefer([](PlayerPreferences &preferences) {
        preferences.crossfadeEnabled = true;
        preferences.crossfadeDuration = 2;
    });
    f.start({song("a", 10), song("b", 10), song("c", 10)});
    REQUIRE(f.shown() == "b");
    REQUIRE(f.playback->errorMessage() == named("“The a”"));
    f.player.playTo(8);
    f.run();
    REQUIRE(f.playback->isCrossfading());
    f.advance(3s);
    CHECK(f.shown() == "c");
    CHECK(f.playback->errorMessage().empty());
}

TEST_CASE("a queue in which nothing can play stops with one message")
{
    SkippingFixture f({"a", "b", "c"});
    f.playback->toggleRepeat();
    REQUIRE(f.playback->repeat() == RepeatMode::All);
    f.start(songs({"a", "b", "c"}));
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == named("“The c” and 2 more songs"));
    CHECK(f.playback->errorReason() == "audio_transcoding_disabled");
    CHECK(f.count(&MusicChange::failed) == 1);
    CHECK(f.deliveries.size() == 3);
    CHECK(f.player.opens.empty());

    // It asks again, and for each song once more.
    f.refusedTracks = {"c"};
    f.playback->togglePause();
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.shown() == "a");
    CHECK(f.playback->errorMessage() == named("“The c”"));
}

TEST_CASE("a long queue stops after fifty refused songs in a row, and play goes on behind them")
{
    std::set<std::string> refused;
    Json::Array queue;
    for (int i = 0; i < 1000; ++i) {
        queue.push_back(song("s" + std::to_string(i)));
        // The 30th and the 111th song play.
        if (i != 29 && i != 110) refused.insert("s" + std::to_string(i));
    }
    SkippingFixture f(std::move(refused));
    f.start(queue);
    CHECK(f.shown() == "s29");
    CHECK(f.playback->state() == MusicState::Playing);
    f.deliveries.clear();
    f.player.end();
    f.run();
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.deliveries.size() == 50);
    CHECK(f.shown() == "s79");
    CHECK(f.playback->errorMessage() == named("“The s79” and 49 more songs"));
    CHECK(f.playback->errorReason() == "audio_transcoding_disabled");
    CHECK(f.count(&MusicChange::failed) == 1);

    f.playback->play();
    f.run();
    CHECK(f.shown() == "s110");
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("the listener goes back past a refused song")
{
    SkippingFixture f({"b"});
    f.start(songs({"a", "b", "c"}), 2);
    f.playback->previous();
    f.run();
    CHECK(f.shown() == "a");
    CHECK(f.playback->state() == MusicState::Playing);

    // With nothing before it that plays, the queue goes on behind it.
    f.refusedTracks = {"x"};
    f.start(songs({"x", "y"}), 1);
    f.playback->previous();
    f.run();
    CHECK(f.shown() == "y");
    CHECK(f.playback->errorMessage() == named("“The x”"));
}

TEST_CASE("the song after a refused one stays paused when the listener paused meanwhile")
{
    SkippingFixture f({"a"});
    f.queue.start("album", "Album", songs({"a", "b"}));
    f.playback->pause();
    f.run();
    CHECK(f.shown() == "b");
    REQUIRE(f.playback->state() == MusicState::Paused);
    CHECK(f.player.items.front().paused);
    CHECK(f.playback->errorMessage() == named("“The a”"));
    CHECK(f.plays.empty());
}

TEST_CASE("a song whose encode the server refuses is skipped")
{
    SkippingFixture f({});
    f.incompatibility.clear();
    f.encodedTracks = {"a"};
    SUBCASE("on a telephone") {}
    SUBCASE("on a television") { f.playback->setLocalPlayback(false, "tv"); }
    f.start(songs({"a", "b"}));
    REQUIRE(f.shown() == "a");
    f.player.handlers().bufferWanted(f.player.current().buffer);
    f.run();
    const char *why = "Audio transcoding is turned off on this server.";
    f.http.at(f.encodes.at(0)).answer(403, test::refusal(why));
    f.clock.settle();
    f.player.end(PlayerEnd::Failed);
    f.run();
    CHECK(f.shown() == "b");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playback->errorMessage() == named("“The a”", why));
    CHECK(f.encodes.size() == 1);
}

TEST_CASE("a failure of the network or of the whole server skips nothing")
{
    SkippingFixture f({});
    f.incompatibility.clear();
    bool recovers = true;
    SUBCASE("no server") { f.down = true; }
    SUBCASE("a busy server")
    {
        f.refusalReason = "too_many";
        f.refusalStatus = 429;
    }
    SUBCASE("an account without the right to play")
    {
        f.refusalReason = "forbidden";
        f.refusalStatus = 403;
        recovers = false;
    }
    f.start(songs({"a", "b"}));
    CHECK(f.shown() == "a");
    CHECK(f.playback->isRecovering() == recovers);
    CHECK(f.deliveriesOf("b").empty());
    f.advance(3min);
    CHECK(f.shown() == "a");
    CHECK(f.playback->state() == MusicState::Error);
}

TEST_CASE("a refused song ends playback in an app that skips none, and in a party")
{
    Fixture f;
    f.incompatibility = "audio_transcoding_disabled";
    f.refusedTracks = {"a"};
    SUBCASE("in an app that skips none") { f.start(songs({"a", "b"})); }
    SUBCASE("in a party")
    {
        f.skipsRefused = true;
        f.restart();
        f.queue.restore({}, {}, songs({"a", "b"}), 0);
        f.playback->loadPartyTrack("party_friday0000000001", song("a"), 0);
        f.run();
    }
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.shown() == "a");
    CHECK(f.playback->errorMessage() == kNotConverted);
    CHECK(f.player.opens.empty());
}
