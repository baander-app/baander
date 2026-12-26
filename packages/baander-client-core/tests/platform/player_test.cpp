#include "support/fake_player.h"
#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

/** A player whose events are written down. */
struct Fixture
{
    Fixture()
    {
        player.setHandlers({
            .started = [this](ItemId id) { note("started", id); },
            .settled = [this](ItemId id) { note("settled", id); },
            .ended = [this](ItemId id, PlayerEnd end) { note(end == PlayerEnd::Finished ? "finished" : "failed", id); },
            .position = [this](ItemId id, double) { note("position", id); },
            .duration = [this](ItemId id, double) { note("duration", id); },
            .sampleRate = {},
            .pauseChanged = {},
            .waitingChanged = {},
            .exactnessChanged = {},
            .outputsChanged = [this](const std::vector<AudioOutput> &outputs) { note("outputs", outputs.size()); },
            .bufferWanted = {},
            .bufferGrew = {},
            .bufferFailed = {},
        });
    }

    void note(const char *event, std::uint64_t number) { events.push_back(event + (' ' + std::to_string(number))); }
    void open(ItemId id) { CHECK(player.open({.id = id, .url = "https://media.baander.app/track"}, false)); }

    /** What was reported since the last call, after the loop has run. */
    std::vector<std::string> reported()
    {
        clock.settle();
        return std::exchange(events, {});
    }

    test::ManualLoop clock;
    test::FakePlayer player{clock.loop};
    std::vector<std::string> events;
};

using Events = std::vector<std::string>;

} // namespace

TEST_CASE("the player in memory reports an open item only after the command")
{
    Fixture f;
    f.open(1);
    CHECK(f.events.empty());
    CHECK(f.reported() == Events{"started 1", "settled 1"});
    f.player.seek(1, 30);
    CHECK(f.events.empty());
    CHECK(f.reported() == Events{"settled 1"});
    CHECK(f.player.position(1) == 30);
}

TEST_CASE("the player in memory goes on with the item that follows")
{
    Fixture f;
    f.open(1);
    CHECK(f.player.append({.id = 2}));
    CHECK(f.player.append({.id = 3}));
    f.player.dropFollowing();
    CHECK(f.player.append({.id = 4}));
    f.reported();
    f.player.end();
    CHECK(f.reported() == Events{"finished 1", "started 4", "settled 4"});
    f.player.end();
    CHECK(f.reported() == Events{"finished 4"});
    CHECK_FALSE(f.player.append({.id = 5}));
}

TEST_CASE("the player in memory reports nothing of an item that was closed or replaced")
{
    Fixture f;
    f.open(1);
    f.player.close(1);
    CHECK(f.reported().empty());
    f.open(2);
    f.open(3);
    CHECK(f.reported() == Events{"started 3", "settled 3"});
}

TEST_CASE("the player in memory ignores commands for an item that is gone")
{
    Fixture f;
    f.open(1);
    f.open(2);
    f.reported();
    f.player.seek(1, 30);
    f.player.setPaused(1, true);
    f.player.close(1);
    CHECK(f.reported().empty());
    CHECK(f.player.currentId() == 2);
    CHECK_FALSE(f.player.items.front().paused);
}

TEST_CASE("an item beside the current one takes its place when that is closed")
{
    Fixture f;
    f.open(1);
    CHECK(f.player.append({.id = 2}));
    CHECK(f.player.openBeside({.id = 3, .level = 0}));
    f.reported();
    f.player.setLevel(3, 0.5);
    CHECK(f.player.beside->level == 0.5);
    CHECK(f.player.items.front().level == 1);
    f.player.close(1);
    CHECK(f.player.currentId() == 3);
    CHECK(f.player.items.size() == 1);
    CHECK(f.reported().empty());
}

TEST_CASE("the player in memory refuses an ability it does not have")
{
    Fixture f;
    f.player.has = {};
    f.open(1);
    CHECK_THROWS(f.player.append({.id = 2}));
    CHECK_THROWS(f.player.dropFollowing());
    CHECK_THROWS(f.player.openBeside({.id = 2}));
    CHECK_THROWS(f.player.setSound(1, {}));
    CHECK_THROWS(f.player.setExclusive(true));
    CHECK_THROWS(f.player.setAudioDelay(1, 0.1));
    CHECK_THROWS(f.player.setOutput(""));
    CHECK_THROWS(f.player.followOutputs());
    CHECK_THROWS(f.player.selectTrack(1, {.kind = TrackKind::Audio, .stream = 2}));
    CHECK_THROWS(f.player.selectTrack(1, {.kind = TrackKind::Subtitle}));
    CHECK_THROWS(f.player.showSubtitleFile(1, {}));
    CHECK_THROWS(f.player.hideSubtitleFile(1));
    CHECK_THROWS(f.player.setSubtitleDelay(1, 0.1));
}

TEST_CASE("a video in the player in memory stays at its end")
{
    Fixture f;
    CHECK(f.player.open({.id = 1, .url = "https://media.baander.app/video", .staysAtEnd = true}, false));
    f.reported();
    f.player.end();
    CHECK(f.reported() == Events{"finished 1"});
    f.player.seek(1, 0);
    CHECK(f.reported() == Events{"settled 1"});
    f.player.end(PlayerEnd::Failed);
    CHECK(f.reported() == Events{"failed 1"});
    CHECK(f.player.currentId() == 0);
}
