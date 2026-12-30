#include "baander/client/base/uuid.h"

#include "playback/music_fixture.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using test::song;
using test::songs;
using Fixture = test::MusicFixture;
using Ids = std::vector<std::string>;
using Action = PlaybackIntent::Action;

namespace {

constexpr const char *kAnna = "https://music.baander.app user_anna0000000000001";
constexpr const char *kParty = "party_friday0000000001";

Ids idsOf(const Json::Array &tracks)
{
    Ids ids;
    for (const Json &track : tracks) ids.push_back(track["publicId"].string());
    return ids;
}

/** Writes down every intent, and says whether it was dealt with. */
PlaybackAuthority::Handler record(std::vector<PlaybackIntent> &intents, bool taken = true)
{
    return [&intents, taken](const PlaybackIntent &intent) {
        intents.push_back(intent);
        return taken;
    };
}

} // namespace

TEST_CASE("a started queue plays, with the next two tracks behind it")
{
    Fixture f;
    f.start(songs({"a", "b", "c", "d"}));
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playback->currentIndex() == 0);
    CHECK(f.player.opens.size() == 1);
    CHECK(f.inPlayer() == Ids{"a", "b", "c"});
    CHECK_FALSE(f.player.items.front().paused);

    f.player.reportDuration(180);
    CHECK(f.playback->duration() == 180);
    f.player.playTo(179);
    f.player.end();
    CHECK(f.playback->currentIndex() == 1);
    CHECK(f.queue.state().currentIndex == 1);
    CHECK(f.shown() == "b");
    f.run();
    CHECK(f.inPlayer() == Ids{"b", "c", "d"});
    f.player.end();
    f.run();
    f.player.end();
    CHECK(f.shown() == "d");
    f.player.end();
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.count(&MusicChange::finished) == 1);
    CHECK_FALSE(f.queue.state().playing);
    CHECK(f.player.opens.size() == 1);

    // The last track is still the current one, and plays again.
    f.playback->togglePause();
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.shown() == "d");
    CHECK(f.queue.state().playing);
}

TEST_CASE("a track is held until the next ones are behind it")
{
    Fixture f;
    f.silentTracks = {"b"};
    f.start(songs({"a", "b"}));
    CHECK(f.player.opens.empty());
    CHECK(f.playback->state() == MusicState::Loading);
    f.silentTracks.clear();
    f.run();
    CHECK(f.inPlayer() == Ids{"a", "b"});
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("events of an earlier item change nothing")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}));
    const ItemId first = f.player.currentId();
    const ItemId second = f.player.items[1].opened.id;
    f.playback->playAt(2);
    f.run();
    f.changes.clear();
    const test::MusicFixture &state = f;
    for (const ItemId late : {first, second}) {
        f.player.handlers().started(late);
        f.player.handlers().settled(late);
        f.player.handlers().position(late, 99);
        f.player.handlers().duration(late, 99);
        f.player.handlers().pauseChanged(late, true);
        f.player.handlers().waitingChanged(late, true);
        f.player.handlers().ended(late, PlayerEnd::Failed);
        f.player.handlers().ended(late, PlayerEnd::Finished);
    }
    CHECK(state.changes.empty());
    CHECK(f.playback->currentIndex() == 2);
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK_FALSE(f.playback->isRecovering());
}

TEST_CASE("the end of the previous item comes too late to skip a track")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}));
    const ItemId first = f.player.currentId();
    f.player.end();
    CHECK(f.shown() == "b");
    f.player.handlers().ended(first, PlayerEnd::Finished);
    f.run();
    CHECK(f.shown() == "b");
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("a player that takes one item gets the next track after the end, and the queue goes on once")
{
    PlayerAbilities abilities = test::FakePlayer::allAbilities();
    abilities.followingItems = abilities.gapless = false;
    Fixture f(abilities);
    f.start(songs({"a", "b", "c"}));
    CHECK(f.inPlayer() == Ids{"a"});
    f.player.playTo(170);
    f.player.end();
    CHECK(f.playback->currentIndex() == 1);
    f.run();
    CHECK(f.inPlayer() == Ids{"b"});
    CHECK(f.playback->currentIndex() == 1);
    CHECK(f.queue.state().currentIndex == 1);
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.size() == 2);
    CHECK(f.playedIds() == Ids{"a", "b"});
}

TEST_CASE("every track that starts is recorded once")
{
    Fixture f;
    Json first = song("a");
    first.set("albumId", "album-1");
    f.start({first, song("b"), song("c")});
    f.playback->seek(30);
    f.playback->pause();
    f.playback->resume();
    f.run();
    f.player.end();
    f.player.end();
    f.run();
    CHECK(f.playedIds() == Ids{"a", "b", "c"});
    Json play = f.plays[0];
    CHECK(play["playedAt"] == Json(isoTime(f.clock.loop.wallNow())));
    CHECK(isUuid(play["playId"].string()));
    CHECK(play["playId"] != f.plays[1]["playId"]);
    play.remove("playedAt");
    play.remove("playId");
    CHECK(play == Json::object({{"songId", "a"}, {"platform", "desktop"}, {"player", "baander-test"}, {"albumId", "album-1"}}));
    CHECK_FALSE(f.plays[1].contains("albumId"));
}

TEST_CASE("a paused track is recorded when it plays")
{
    Fixture f;
    f.queue.start("album", "Album", songs({"a", "b"}));
    f.playback->pause();
    f.run();
    CHECK(f.playback->state() == MusicState::Paused);
    CHECK(f.player.items.front().paused);
    CHECK(f.plays.empty());
    f.playback->togglePause();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK_FALSE(f.player.items.front().paused);
    f.run();
    CHECK(f.playedIds() == Ids{"a"});
}

TEST_CASE("a pause that the device makes shows, and the core's own is told once")
{
    Fixture f;
    f.start(songs({"a"}));
    f.player.handlers().pauseChanged(f.player.currentId(), true);
    CHECK(f.playback->state() == MusicState::Paused);
    CHECK(f.playback->isPaused());
    f.player.handlers().pauseChanged(f.player.currentId(), false);
    CHECK(f.playback->state() == MusicState::Playing);
    f.changes.clear();
    f.playback->pause();
    CHECK(f.changes.size() == 1);
    CHECK(f.changes[0].paused);
    CHECK(f.changes[0].state);
    CHECK_FALSE(f.changes[0].track);
}

TEST_CASE("a seek settles once the player goes on")
{
    Fixture f;
    f.start({song("a", 200)});
    f.changes.clear();
    f.playback->seek(80);
    CHECK(f.playback->isSettling());
    CHECK(f.playback->playhead() == 80);
    CHECK(f.playback->position() == 80);
    f.run();
    CHECK_FALSE(f.playback->isSettling());
    CHECK(f.count(&MusicChange::settled) == 1);
    f.playback->seek(500);
    CHECK(f.player.seeks == std::vector{80.0, 200.0});
}

TEST_CASE("previous starts a track again that has played for a while")
{
    Fixture f;
    f.start(songs({"a", "b"}), 1);
    f.player.playTo(5);
    f.playback->previous();
    CHECK(f.playback->currentIndex() == 1);
    CHECK(f.player.seeks == std::vector{0.0});
    f.player.playTo(1);
    f.playback->previous();
    CHECK(f.playback->currentIndex() == 0);
    f.run();
    f.playback->previous();
    CHECK(f.playback->currentIndex() == 1);
}

TEST_CASE("previous leaves a track that failed, however long it had played")
{
    Fixture f;
    f.start(songs({"a", "b"}), 1);
    f.player.playTo(5);
    f.player.end(PlayerEnd::NoOutput);
    REQUIRE(f.playback->state() == MusicState::Error);
    f.playback->previous();
    f.run();
    CHECK(f.shown() == "a");
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("a client of a television leaves volume, order and reconnecting to its device")
{
    Fixture f;
    f.playback->setLocalPlayback(false, "tv");
    f.playback->toggleShuffle();
    f.playback->toggleRepeat();
    CHECK_FALSE(f.playback->isShuffled());
    CHECK(f.playback->repeat() == RepeatMode::Off);

    // The mute is the television's own.
    f.playback->setMuted(true);
    CHECK(f.playback->isMuted());
    CHECK(f.player.muted);
    CHECK_FALSE(f.playback->playerPreferences().muted);
    f.playback->setVolume(0.5);
    CHECK_FALSE(f.playback->isMuted());
    CHECK_FALSE(f.player.muted);
    f.playback->setMuted(true);
    f.playback->setMuted(false);
    CHECK_FALSE(f.player.muted);
    f.start(songs({"a", "b"}));
    CHECK(f.plays.at(0)["platform"].string() == "tv");
    f.playback->previous();
    CHECK(f.playback->currentIndex() == 0);

    f.player.opening = test::FakePlayer::Opening::Fails;
    f.playback->next();
    f.run();
    CHECK(f.playback->state() == MusicState::Error);
    CHECK_FALSE(f.playback->isRecovering());
    CHECK(f.deliveriesOf("b").back()["sourcePlaybackFailed"].boolean());
}

TEST_CASE("a telephone keeps its own volume, and the rest of the account's choices")
{
    Fixture f;
    f.platform = "mobile";
    const auto account = [&f](double volume, int version) {
        f.data["/api/user/player-preferences/"] = Json::object({
            {"payload", Json::object({{"volume", volume}, {"muted", true}, {"repeat", "all"}})}, {"version", version}});
    };
    account(0.3, 3);
    f.restart();
    f.playback->setAccount(kAnna);
    f.run();
    f.start(songs({"a", "b"}));
    CHECK(f.plays.at(0)["platform"].string() == "mobile");
    CHECK(f.playback->repeat() == RepeatMode::All);
    CHECK(f.player.volume == 1);
    CHECK_FALSE(f.player.muted);
    CHECK(f.playback->volume() == 1);
    CHECK_FALSE(f.playback->isMuted());

    const std::size_t asked = f.http.count();
    f.playback->setVolume(0.2);
    f.playback->setMuted(true);
    f.advance(1s);
    CHECK(f.player.volume == 1);
    CHECK_FALSE(f.player.muted);
    CHECK(f.http.count() == asked);

    // The choices kept on this device are older than those of the account, which another device has made louder.
    f.playback->pause();
    f.advance(1s);
    account(0.8, 4);
    f.restart();
    f.playback->setAccount(kAnna);
    f.playback->toggleShuffle();
    f.run();
    f.advance(1s);
    CHECK(f.player.volume == 1);
    CHECK_FALSE(f.player.muted);
    REQUIRE(f.http.last().request.method == "PUT");
    const Json saved = f.http.last().json()["payload"];
    CHECK(saved["shuffle"].boolean());
    CHECK(saved["volume"].number() == 0.8);
    CHECK(saved["muted"].boolean());
}

TEST_CASE("shuffle plays every track once, from the one that was chosen")
{
    Fixture f;
    f.playback->toggleShuffle();
    f.start(songs({"a", "b", "c", "d", "e", "f"}), 3);
    CHECK(f.playback->isShuffled());
    Ids played{f.shown()};
    while (f.player.items.size() > 1) {
        f.player.end();
        f.run();
        played.push_back(f.shown());
    }
    f.player.end();
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(played.front() == "d");
    CHECK(played != Ids{"d", "e", "f"});
    std::ranges::sort(played);
    CHECK(played == Ids{"a", "b", "c", "d", "e", "f"});
}

TEST_CASE("the repeat modes follow each other and take the place of shuffle")
{
    Fixture f;
    f.start(songs({"a", "b"}), 1);
    CHECK(f.inPlayer() == Ids{"b"});
    f.playback->toggleShuffle();
    f.playback->toggleRepeat();
    CHECK(f.playback->repeat() == RepeatMode::All);
    CHECK_FALSE(f.playback->isShuffled());
    f.run();
    CHECK(f.inPlayer() == Ids{"b", "a", "b"});
    f.player.end();
    CHECK(f.playback->currentIndex() == 0);

    f.playback->toggleRepeat();
    CHECK(f.playback->repeat() == RepeatMode::One);
    CHECK(f.inPlayer() == Ids{"a"});
    f.player.end();
    f.run();
    CHECK(f.playback->currentIndex() == 0);
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.size() == 2);

    f.playback->toggleRepeat();
    CHECK(f.playback->repeat() == RepeatMode::Off);
    f.playback->next();
    CHECK(f.playback->currentIndex() == 1);
    f.run();
    // The end of the queue pauses.
    f.playback->next();
    CHECK(f.playback->state() == MusicState::Paused);
    f.playback->toggleShuffle();
    CHECK(f.playback->isShuffled());
    CHECK(f.playback->repeat() == RepeatMode::Off);
}

TEST_CASE("tracks are added behind the current one or at the end, each once")
{
    Fixture f;
    f.start(songs({"a", "b"}));
    CHECK(f.playback->insertAfterCurrent(songs({"c"})));
    CHECK(idsOf(f.queue.state().tracks) == Ids{"a", "c", "b"});
    CHECK(f.playback->currentIndex() == 0);
    CHECK(f.playback->addToQueue(songs({"b", "d"})) == 1);
    CHECK(f.playback->addToQueue(songs({"b", "d"})) == 0);
    CHECK(idsOf(f.queue.state().tracks) == Ids{"a", "c", "b", "d"});
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.size() == 1);
    CHECK(f.inPlayer() == Ids{"a", "c", "b"});

    Json missing = song("e");
    missing.set("available", false);
    CHECK_FALSE(f.playback->insertAfterCurrent({missing, Json::object({{"title", "Without an id"}})}));

    Fixture empty;
    CHECK(empty.playback->insertAfterCurrent(songs({"a"})));
    CHECK(empty.queue.currentTrack()["publicId"].string() == "a");
    CHECK(empty.playback->state() == MusicState::Idle);
}

TEST_CASE("tracks are inserted at any place, and the one that plays goes on")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}), 1);
    CHECK(f.playback->insertIntoQueue(songs({"x", "y"}), 0));
    CHECK(idsOf(f.queue.state().tracks) == Ids{"x", "y", "a", "b", "c"});
    CHECK(f.playback->currentIndex() == 3);
    CHECK(f.playback->insertIntoQueue(songs({"z"}), 4));
    CHECK(f.playback->insertIntoQueue(songs({"end"}), 99));
    CHECK(idsOf(f.queue.state().tracks) == Ids{"x", "y", "a", "b", "z", "c", "end"});
    CHECK(f.playback->currentIndex() == 3);
    f.run();
    CHECK(f.shown() == "b");
    CHECK(f.player.opens.size() == 1);
}

TEST_CASE("an edit of the queue keeps the track that plays")
{
    Fixture f;
    f.start(songs({"a", "b", "c", "d"}), 1);
    CHECK(f.playback->moveInQueue(3, 0));
    CHECK(f.playback->currentIndex() == 2);
    CHECK(f.shown() == "b");
    f.run();
    CHECK(f.inPlayer() == Ids{"b", "c"});
    CHECK(f.player.opens.size() == 1);

    CHECK(f.playback->removeFromQueue(0));
    CHECK(f.playback->currentIndex() == 1);
    // Without the current track, the one behind it plays.
    CHECK(f.playback->removeFromQueue(1));
    f.run();
    CHECK(f.shown() == "c");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.size() == 2);
    CHECK_FALSE(f.playback->removeFromQueue(7));
    CHECK_FALSE(f.playback->moveInQueue(0, 7));

    f.playback->clearQueue();
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.playback->currentIndex() == -1);
    CHECK(f.player.items.empty());
}

TEST_CASE("a track that leaves the queue as the player moves on to it does not play")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}));
    // The player reports its move after the queue has changed.
    const ItemId first = f.player.currentId();
    f.player.items.pop_front();
    const ItemId second = f.player.currentId();
    CHECK(f.playback->removeFromQueue(1));
    f.player.handlers().ended(first, PlayerEnd::Finished);
    f.player.handlers().started(second);
    f.run();
    CHECK(f.shown() == "c");
    CHECK(f.playing() == "c");
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("a plan made as the player moves on does not queue a track twice")
{
    Fixture f;
    f.start(songs({"a", "b", "c", "d"}));
    const ItemId first = f.player.currentId();
    f.player.items.pop_front();
    const ItemId second = f.player.currentId();
    f.playback->toggleRepeat();
    f.run();
    f.player.handlers().ended(first, PlayerEnd::Finished);
    f.player.handlers().started(second);
    f.run();
    CHECK(f.shown() == "b");
    CHECK(f.inPlayer() == Ids{"b", "c", "d"});
}

TEST_CASE("what another part of the app does to the queue is carried out")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}));
    f.queue.next();
    f.run();
    CHECK(f.playing() == "b");
    f.queue.togglePlaying();
    CHECK(f.playback->state() == MusicState::Paused);
    f.queue.togglePlaying();
    CHECK(f.playback->state() == MusicState::Playing);

    // New tracks wait for their start, and what follows them is carried out again.
    CHECK(f.queue.replace(songs({"d", "e", "f"}), 0));
    f.run();
    CHECK(f.playing() == "b");
    f.queue.playAt(2);
    f.run();
    CHECK(f.playing() == "f");
    f.queue.clear();
    CHECK(f.playback->state() == MusicState::Idle);
}

TEST_CASE("each account has its queue, its choices and its place")
{
    Fixture f;
    f.playback->setAccount(kAnna);
    f.start(songs({"a", "b", "c"}), 2);
    f.playback->setVolume(0.4);
    f.playback->setMuted(true);
    f.playback->toggleRepeat();
    f.playback->setAccount("https://music.baander.app user_bo000000000000001");
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.queue.state().tracks.empty());
    CHECK(f.playback->volume() == 1);
    CHECK_FALSE(f.playback->isMuted());

    f.restart();
    f.playback->setAccount(kAnna);
    CHECK(f.queue.state().tracks.size() == 3);
    CHECK(f.queue.state().sourceTitle == "Album");
    CHECK_FALSE(f.queue.state().playing);
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.playback->volume() == 0.4);
    CHECK(f.player.volume == 0.4);
    CHECK(f.player.muted);
    CHECK(f.playback->repeat() == RepeatMode::All);
    f.playback->play();
    f.run();
    CHECK(f.playback->currentIndex() == 2);
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("the queue of another device is shown and leaves the own one as it is")
{
    Fixture f;
    f.playback->setAccount(kAnna);
    f.start(songs({"a", "b"}), 1);
    f.playback->stop();
    f.playback->mirrorQueue(songs({"y", "z"}), 1, true);
    CHECK(f.queue.currentTrack()["publicId"].string() == "z");
    CHECK(f.queue.state().playing);
    CHECK(f.queue.state().sourceTitle.empty());
    CHECK(f.playback->state() == MusicState::Idle);
    f.playback->endMirror(false);
    CHECK(f.queue.currentTrack()["publicId"].string() == "b");
    CHECK(f.queue.state().sourceTitle == "Album");
    CHECK_FALSE(f.queue.state().playing);

    f.playback->mirrorQueue(songs({"y", "z"}), 0, true);
    f.playback->endMirror(true);
    f.restart();
    f.playback->setAccount(kAnna);
    CHECK(f.queue.currentTrack()["publicId"].string() == "y");
}

TEST_CASE("the queue of another device shows its own track after the one here ended or failed")
{
    Fixture f;
    f.start({song("a", 200), song("b", 200)}, 1);
    SUBCASE("ended")
    {
        f.player.playTo(199);
        f.player.end();
        REQUIRE(f.playback->state() == MusicState::Idle);
    }
    SUBCASE("failed")
    {
        f.player.playTo(60);
        f.player.end(PlayerEnd::NoOutput);
        REQUIRE(f.playback->state() == MusicState::Error);
    }
    f.playback->mirrorQueue(songs({"x", "y", "z"}), 0, true);
    CHECK(f.shown() == "x");
    CHECK(f.playback->currentIndex() == 0);
    f.playback->mirrorQueue(songs({"x", "y", "z"}), 2, true);
    CHECK(f.shown() == "z");
    f.playback->endMirror(false);
    CHECK(f.shown() == "b");
    CHECK(f.playback->currentIndex() == 1);

    f.playback->mirrorQueue(songs({"x", "y", "z"}), 0, true);
    f.playback->setAccount(kAnna);
    CHECK(f.playback->currentIndex() == -1);
}

TEST_CASE("showing the same queue again keeps the order it is shuffled in")
{
    Fixture f;
    f.playback->toggleShuffle();
    f.playback->mirrorQueue(songs({"a", "b", "c", "d", "e"}), 1, true);
    const std::vector<int> order = f.queue.state().shuffleOrder;
    CHECK(order.size() == 5);
    Json::Array again = songs({"a", "b", "c", "d", "e"});
    again[0].set("title", "Another title");
    f.playback->mirrorQueue(std::move(again), 2, true);
    CHECK(f.queue.state().shuffleOrder == order);
}

TEST_CASE("a queue started for another device is shuffled as one that starts here is")
{
    PlaybackAuthority authority;
    Fixture f;
    f.playback->setAuthority(&authority);
    f.playback->toggleShuffle();
    authority.take(PlaybackOwner::Remote, [](const PlaybackIntent &) { return true; });
    f.queue.start("album-1", "Arrival", songs({"a", "b", "c", "d", "e"}), 2);
    SUBCASE("which plays it") { f.playback->mirrorQueue(songs({"a", "b", "c", "d", "e"}), 2, true); }
    SUBCASE("before this one takes it over")
    {
        authority.release(PlaybackOwner::Remote);
        CHECK(f.playback->startQueue(songs({"a", "b", "c", "d", "e"}), 2, 0, false));
    }
    CHECK(f.queue.state().shuffleOrder.size() == 5);
    CHECK(f.queue.state().sourceTitle == "Arrival");
}

TEST_CASE("a queue that comes from another device goes on there and is no new play")
{
    Fixture f;
    CHECK(f.playback->startQueue(songs({"a", "b"}), 0, 42, false));
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.back().start == 42);
    f.player.end();
    f.run();
    CHECK(f.playedIds() == Ids{"b"});
    CHECK_FALSE(f.playback->startQueue(songs({"a"}), 1, 0, false));
}

TEST_CASE("whoever has playback receives what the listener asks for")
{
    Fixture f;
    std::vector<PlaybackIntent> intents;
    f.authority.take(PlaybackOwner::Remote, record(intents));
    f.playback->mirrorQueue(songs({"a", "b", "c"}), 1, true);
    f.playback->togglePause();
    f.playback->next();
    f.playback->previous();
    f.playback->seek(30);
    f.playback->setVolume(0.5);
    CHECK(f.playback->removeFromQueue(1));
    CHECK(f.playback->removeFromQueue(2));
    f.playback->playAt(0);
    f.playback->clearQueue();
    f.start(songs({"a", "b"}), 1);

    std::vector<Action> actions;
    for (const PlaybackIntent &intent : intents) actions.push_back(intent.action);
    CHECK((actions == std::vector{Action::TogglePause, Action::Next, Action::Previous, Action::Seek, Action::Volume, Action::Load,
                                  Action::Queue, Action::Load, Action::Queue, Action::Load}));
    REQUIRE(intents.size() == 10);
    CHECK(intents[1].index == 2);
    CHECK(intents[2].index == 0);
    CHECK(intents[3].value == 30);
    // The current track left the queue, so the one behind it takes its place in the same state.
    CHECK(intents[5].media == Json::object({{"kind", "song"}, {"publicId", "c"}}));
    CHECK(intents[5].keepState);
    CHECK(intents[6].index == 1);
    CHECK(intents[9].media["publicId"].string() == "b");
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.playback->volume() == 1);
    CHECK(f.player.opens.empty());

    // The owner's own command is carried out.
    const PlaybackAuthority::Driver driver(f.authority);
    f.playback->setVolume(0.5);
    CHECK(f.playback->volume() == 0.5);
}

TEST_CASE("a start that is held leaves the queue as it was")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}), 1);
    f.authority.watch([&f](const PlaybackIntent &intent) {
        if (intent.action != Action::Load) return false;
        f.playback->dropStart();
        return true;
    });
    f.start(songs({"x"}));
    CHECK(idsOf(f.queue.state().tracks) == Ids{"a", "b", "c"});
    CHECK(f.queue.state().currentIndex == 1);
    CHECK(f.queue.state().playing);
    CHECK(f.playback->state() == MusicState::Playing);
    f.playback->next();
    f.run();
    CHECK(f.shown() == "c");
}

TEST_CASE("a radio stream plays and leaves the queue where it is")
{
    Fixture f;
    f.start(songs({"a", "b"}));
    const ItemId earlier = f.player.currentId();
    CHECK(f.playback->playRadio({.url = "https://radio.baander.app/live", .title = " Radio One ", .stationId = "one", .artworkUrl = "logo"}));
    CHECK(f.playback->state() == MusicState::Loading);
    f.run();
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.current().url == "https://radio.baander.app/live");
    f.player.handlers().ended(earlier, PlayerEnd::Failed);
    f.player.handlers().ended(earlier, PlayerEnd::NoOutput);
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.playback->currentTrack() == Json::object({
        {"publicId", "radio:one"}, {"title", "Radio One"}, {"artistName", "Radio"}, {"albumName", "Live radio"},
        {"subtitle", "Radio"}, {"artworkUrl", "logo"}, {"isRadio", true}, {"stationId", "one"}}));
    CHECK(f.playback->currentIndex() == -1);
    CHECK(f.queue.state().tracks.size() == 2);
    CHECK_FALSE(f.queue.state().playing);
    CHECK(f.playedIds() == Ids{"a"});

    f.playback->pause();
    CHECK(f.playback->state() == MusicState::Paused);
    f.playback->resume();
    CHECK(f.playback->state() == MusicState::Playing);
    f.playback->next();
    CHECK(f.queue.state().currentIndex == 0);
    f.player.end();
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "The radio stream ended.");
    f.playback->stop();
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK_FALSE(f.playback->radio());

    CHECK_FALSE(f.playback->playRadio({.url = " ", .title = {}, .stationId = {}, .artworkUrl = {}}));
    CHECK(f.playback->errorMessage() == "The radio station has no stream URL.");
}

TEST_CASE("a radio stream that never starts fails")
{
    Fixture f;
    f.player.opening = test::FakePlayer::Opening::NeverAnswers;
    const RadioStream stream{.url = "https://radio.baander.app/live", .title = "Radio", .stationId = "one", .artworkUrl = {}};
    CHECK(f.playback->playRadio(stream));
    f.advance(29s);
    CHECK(f.playback->state() == MusicState::Loading);
    // The same one again has its whole time again.
    CHECK(f.playback->playRadio(stream));
    f.advance(29s);
    CHECK(f.playback->state() == MusicState::Loading);
    f.advance(2s);
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorMessage() == "The radio stream could not be played.");
    CHECK(f.player.items.empty());

    // One that plays may wait for its data as long as it likes.
    f.player.opening = test::FakePlayer::Opening::Works;
    CHECK(f.playback->playRadio(stream));
    f.run();
    f.player.handlers().waitingChanged(f.player.currentId(), true);
    f.advance(60s);
    CHECK(f.playback->state() == MusicState::Playing);
}

TEST_CASE("a radio stream that is held can start later")
{
    Fixture f;
    std::vector<PlaybackIntent> held;
    f.authority.watch(record(held));
    CHECK(f.playback->playRadio({.url = "https://radio.baander.app/live", .title = "Radio", .stationId = "one", .artworkUrl = {}}));
    REQUIRE(held.size() == 1);
    CHECK(held[0].title == "Radio");
    CHECK_FALSE(f.playback->radio());
    f.authority.watch({});
    held[0].start();
    REQUIRE(f.playback->radio());
    CHECK(f.playback->radio()->stationId == "one");
}

TEST_CASE("a party's track plays beside the queue")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}), 1);
    f.playback->pause();
    f.playback->loadPartyTrack(kParty, song("p", 200), 30);
    f.run();
    CHECK(f.playback->playsForParty());
    CHECK(f.shown() == "p");
    CHECK(f.playback->currentIndex() == -1);
    CHECK(f.playback->state() == MusicState::Paused);
    CHECK(f.player.current().start == 30);
    CHECK(f.inPlayer() == Ids{"p"});
    CHECK(f.queue.state().currentIndex == 1);
    CHECK(f.deliveriesOf("p").back()["party"].string() == kParty);
    CHECK(f.meter.asked.size() < 4);

    f.playback->resume();
    f.player.playTo(31);
    CHECK(f.playback->playhead() == 31);
    f.run();
    CHECK(f.playedIds() == Ids{"b"});
    CHECK(std::ranges::none_of(f.meter.asked, [](const auto &asked) { return asked.first.ends_with("/p"); }));

    // The queue can be edited meanwhile.
    CHECK(f.playback->removeFromQueue(0));
    CHECK(f.playback->addToQueue(songs({"d"})) == 1);
    CHECK(idsOf(f.queue.state().tracks) == Ids{"b", "c", "d"});
    CHECK(f.queue.state().currentIndex == 0);
    f.playback->clearQueue();
    CHECK(f.queue.state().tracks.empty());
    CHECK(f.shown() == "p");
    CHECK(f.playback->state() == MusicState::Playing);
    CHECK(f.player.opens.size() == 2);
}

TEST_CASE("the end of a party brings the own track back, paused where it was")
{
    Fixture f;
    f.start(songs({"a", "b", "c"}), 1);
    f.player.playTo(42);
    f.playback->loadPartyTrack(kParty, song("p", 200), 0);
    f.run();
    f.playback->setSpeed(1.03);
    CHECK(f.player.speed == 1.03);
    f.playback->loadPartyTrack(kParty, song("q", 200), 0);
    f.run();
    CHECK(f.playback->removeFromQueue(0));
    f.playback->endParty(true);
    f.run();
    CHECK_FALSE(f.playback->playsForParty());
    CHECK(f.playback->currentIndex() == 0);
    CHECK(f.shown() == "b");
    CHECK(f.playback->position() == 42);
    CHECK(f.playback->state() == MusicState::Paused);
    CHECK_FALSE(f.deliveriesOf("b").back().contains("party"));
    CHECK(f.player.speed == 1);
    f.playback->play();
    CHECK(f.playback->state() == MusicState::Playing);
    f.run();
    // It was recorded when it first started.
    CHECK(f.playedIds() == Ids{"b"});

    f.playback->loadPartyTrack(kParty, song("p", 200), 0);
    f.run();
    CHECK(f.playback->removeFromQueue(0));
    f.playback->endParty(true);
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.playback->currentTrack().isNull());
}

TEST_CASE("nothing follows a party's track, and playback stands at its end")
{
    Fixture f;
    f.start(songs({"a", "b"}));
    f.playback->loadPartyTrack(kParty, song("p", 200), 199);
    f.run();
    f.playback->resume();
    f.player.playTo(199.9);
    f.player.end();
    CHECK(f.count(&MusicChange::finished) == 1);
    CHECK(f.playback->state() == MusicState::Idle);
    CHECK(f.playback->playhead() == 200);
    CHECK(f.shown() == "p");
}

TEST_CASE("everything the listener asks for is offered, also with an empty queue")
{
    Fixture f;
    f.playback->loadPartyTrack(kParty, song("p", 200), 0);
    f.run();
    std::vector<PlaybackIntent> intents;
    f.authority.take(PlaybackOwner::Party, record(intents));
    f.playback->play();
    f.playback->next();
    f.playback->previous();
    f.playback->seek(12);
    f.playback->togglePause();
    std::vector<Action> actions;
    for (const PlaybackIntent &intent : intents) actions.push_back(intent.action);
    CHECK((actions == std::vector{Action::Play, Action::Next, Action::Previous, Action::Seek, Action::TogglePause}));
    CHECK(f.playback->state() == MusicState::Paused);
    CHECK(f.player.seeks.empty());
}

TEST_CASE("a refusal of the party is named")
{
    Fixture f;
    f.refusalReason = "party_no_stream_free";
    f.playback->loadPartyTrack(kParty, song("p", 200), 0);
    f.run();
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorReason() == "party_no_stream_free");

    // An encode is refused only when the player wants its bytes.
    f.refusalReason.clear();
    f.encodedTracks = {"q"};
    f.playback->loadPartyTrack(kParty, song("q", 200), 0);
    f.run();
    CHECK(f.playback->errorReason().empty());
    f.player.handlers().bufferWanted(f.player.current().buffer);
    f.run();
    REQUIRE(f.encodes.size() == 1);
    CHECK(f.target(f.encodes[0]) == "/api/stream/track?format=opus&id=q&party=" + std::string(kParty));
    f.http.at(f.encodes[0]).answer(409, test::refusal("Refused.", Json::object({{"reason", "party_no_stream_free"}})));
    f.clock.settle();
    f.player.end(PlayerEnd::Failed);
    CHECK(f.playback->state() == MusicState::Error);
    CHECK(f.playback->errorReason() == "party_no_stream_free");
}

TEST_CASE("changed preferences are saved, and another client's version only adds to them")
{
    Fixture f;
    f.run();
    f.changes.clear();
    f.data["/api/user/player-preferences/"] = Json::object({{"payload", Json::object({{"volume", 0.8}, {"repeat", "all"}})}, {"version", 3}});
    f.playback->refreshPreferences();
    f.run();
    CHECK(f.count(&MusicChange::preferencesLoaded) == 1);
    CHECK(f.playback->volume() == 0.8);
    CHECK(f.playback->repeat() == RepeatMode::All);
    f.playback->setVolume(0.3);
    f.playback->setMuted(true);
    f.advance(1s);
    const Json saved = f.http.last().json();
    CHECK(f.http.last().request.method == "PUT");
    CHECK(saved["payload"]["volume"].number() == 0.3);
    CHECK(saved["payload"]["muted"].boolean());
    CHECK(saved["payload"]["repeat"].string() == "all");
}

TEST_CASE("a listener may end playback")
{
    Fixture f;
    f.start(songs({"a"}));
    Scope scope;
    scope.connect(f.playback->changed, [&f](const MusicChange &change) {
        if (change.finished) f.playback.reset();
    });
    f.player.end();
    CHECK(f.playback == nullptr);
    f.clock.settle();
}
