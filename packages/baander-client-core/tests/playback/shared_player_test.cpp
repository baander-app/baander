#include "baander/client/playback/shared_player.h"

#include "support/fake_player.h"
#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <string>
#include <vector>

using namespace baander::client;
using test::FakePlayer;

namespace {

struct Fixture
{
    /** What a part heard of its items. */
    struct Heard
    {
        std::vector<ItemId> started;
        std::vector<ItemId> ended;
        double position = 0;
        int outputs = 0;

        PlayerHandlers handlers()
        {
            PlayerHandlers handlers;
            handlers.started = [this](ItemId id) { started.push_back(id); };
            handlers.ended = [this](ItemId id, PlayerEnd) { ended.push_back(id); };
            handlers.position = [this](ItemId, double seconds) { position = seconds; };
            handlers.outputsChanged = [this](const std::vector<AudioOutput> &) { ++outputs; };
            return handlers;
        }
    };

    Fixture()
    {
        shared.music().setHandlers(music.handlers());
        shared.video().setHandlers(video.handlers());
    }

    static PlayerItem item(ItemId id, const char *url)
    {
        PlayerItem item;
        item.id = id;
        item.url = url;
        return item;
    }

    test::ManualLoop clock;
    FakePlayer player{clock.loop};
    Heard music;
    Heard video;
    SharedPlayer shared{&player};
};

} // namespace

TEST_CASE("music and videos number their items as they like")
{
    Fixture f;
    REQUIRE(f.shared.music().open(f.item(1, "song"), false));
    REQUIRE(f.shared.music().append(f.item(2, "next song")));
    const ItemId song = f.player.currentId();
    f.clock.settle();
    CHECK(f.music.started == std::vector<ItemId>{1});
    f.shared.music().close(1);
    REQUIRE(f.shared.video().open(f.item(1, "film"), false));
    CHECK(f.player.currentId() != song);
    f.clock.settle();
    f.player.playTo(12);
    CHECK(f.video.started == std::vector<ItemId>{1});
    CHECK(f.video.position == 12);
    CHECK(f.shared.video().position(1) == 12);
    CHECK(f.music.position == 0);
    f.player.end();
    CHECK(f.video.ended == std::vector<ItemId>{1});
    // An event of the song that comes late.
    f.player.handlers().ended(song, PlayerEnd::Failed);
    CHECK(f.music.ended == std::vector<ItemId>{1});
    CHECK(f.video.ended.size() == 1);
}

TEST_CASE("a part's settings hold while it plays")
{
    Fixture f;
    f.shared.music().setVolume(0.3);
    f.shared.music().setExclusive(true);
    CHECK(f.player.volume == 1);
    REQUIRE(f.shared.music().open(f.item(1, "song"), false));
    CHECK(f.player.volume == 0.3);
    CHECK(f.player.exclusive);
    f.shared.video().setVolume(0.8);
    CHECK(f.player.volume == 0.3);
    // The part that does not play cannot end what does.
    f.shared.video().dropFollowing();
    f.shared.video().close(1);
    CHECK(f.player.items.size() == 1);
    REQUIRE(f.shared.video().open(f.item(1, "film"), false));
    CHECK(f.player.volume == 0.8);
    CHECK_FALSE(f.player.exclusive);
    f.shared.music().setMuted(true);
    CHECK_FALSE(f.player.muted);
    REQUIRE(f.shared.music().open(f.item(2, "song"), false));
    CHECK(f.player.volume == 0.3);
    CHECK(f.player.muted);
}

TEST_CASE("without a player nothing can be opened")
{
    SharedPlayer none(nullptr);
    CHECK_FALSE(none.video().prepare());
    CHECK_FALSE(none.music().open(Fixture::item(1, "song"), false));
    CHECK_FALSE(none.music().append(Fixture::item(2, "song")));
    CHECK_FALSE(none.music().abilities().processing);
    none.music().close(1);
    none.music().setVolume(0.5);
    none.music().followOutputs();
    CHECK(none.music().position(1) == 0);
}
