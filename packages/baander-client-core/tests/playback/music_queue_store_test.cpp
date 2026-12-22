#include "baander/client/playback/music_queue_store.h"

#include "support/manual_host.h"
#include "support/print.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

constexpr const char *kAnna = "https://music.baander.app user_anna0000000000001";
constexpr const char *kAnnasEntry = "music-queues/215c30382d99df479e4b34c7dc2c62942f7093c3780fef112e279e6991ae041c.json";

Json::Array tracks(std::initializer_list<const char *> ids)
{
    Json::Array result;
    for (const char *id : ids) result.push_back(Json::object({{"publicId", id}}));
    return result;
}

struct Fixture
{
    explicit Fixture(test::FakeStorage stored = {}) : storage(std::move(stored))
    {
        store->setQueue(&queue);
    }

    Json entry(const char *name = kAnnasEntry) { return Json::parse(storage.entries[name]).value_or(Json()); }
    std::string currentId() const { return queue.currentTrack()["publicId"].string(); }

    test::ManualLoop clock;
    test::FakeStorage storage;
    test::FakeLog log;
    PlaybackQueue queue;
    std::unique_ptr<MusicQueueStore> store = std::make_unique<MusicQueueStore>(clock.loop, storage, log);
};

} // namespace

TEST_CASE("a queue stored by an earlier client is restored and written back unchanged")
{
    Fixture f(test::storedByEarlierClient());
    const std::string before = f.storage.entries[kAnnasEntry];
    const Json stored = f.store->open(kAnna);
    CHECK(stored["preferences"]["volume"].number() == 0.4);
    CHECK(stored["preferences"]["repeat"].string() == "all");
    CHECK(stored.contains("audioOutput"));

    const QueueState &queue = f.queue.state();
    REQUIRE(queue.tracks.size() == 3);
    CHECK(queue.currentIndex == 1);
    CHECK_FALSE(queue.playing);
    CHECK(queue.sourceId == "album_nordlys0000000001");
    CHECK(queue.sourceTitle == "Nordlys");
    CHECK(queue.tracks[0]["title"].string() == "Første \"sne\"");
    CHECK(queue.tracks[0]["length"].number() == 201.44);
    CHECK(queue.tracks[0]["artistId"].string() == "artist_bo000000000001");
    CHECK(f.currentId() == "song_2");

    f.clock.advance(1s);
    CHECK(f.storage.writes == 0);
    f.store->setSettings([&stored] {
        return Json::object({{"preferences", stored["preferences"]}, {"audioOutput", stored["audioOutput"]}});
    });
    f.store->flush();
    CHECK(f.storage.entries[kAnnasEntry] == before);
}

TEST_CASE("changes are written together, a moment after the last one")
{
    Fixture f;
    f.store->setSettings([] { return Json::object({{"preferences", Json::object({{"volume", 0.4}})}}); });
    f.store->open(kAnna);
    f.queue.start("album", "Album", tracks({"a", "b"}));
    f.clock.advance(200ms);
    f.queue.next();
    f.clock.advance(200ms);
    CHECK(f.storage.writes == 0);
    f.clock.advance(50ms);
    CHECK(f.storage.writes == 1);
    CHECK(f.entry() == Json::object({
        {"queue", tracks({"a", "b"})}, {"currentIndex", 1}, {"preferences", Json::object({{"volume", 0.4}})},
        {"source", Json::object({{"id", "album"}, {"title", "Album"}})}}));

    // Whether it plays is not stored.
    f.queue.togglePlaying();
    f.clock.advance(1s);
    CHECK(f.storage.writes == 1);
    f.store->saveLater();
    f.clock.advance(250ms);
    CHECK(f.storage.writes == 2);
}

TEST_CASE("each account has its own queue, and nobody's is not stored")
{
    Fixture f;
    f.store->open(kAnna);
    f.queue.start("album", "Album", tracks({"a"}));
    // The change that still waits is written before the next account opens.
    f.store->open("https://music.baander.app user_bo000000000000001");
    CHECK(f.queue.state() == QueueState());
    CHECK(f.entry()["queue"] == Json(tracks({"a"})));
    f.queue.start("album", "Album", tracks({"b"}));
    f.store->open({});
    CHECK(f.storage.entries.size() == 2);

    f.queue.start("album", "Album", tracks({"c"}));
    f.clock.advance(1s);
    f.store->flush();
    CHECK(f.storage.entries.size() == 2);
    f.store->open(kAnna);
    CHECK(f.currentId() == "a");
}

TEST_CASE("what waits is written when the store goes")
{
    Fixture f;
    f.store->open(kAnna);
    f.queue.start("album", "Album", tracks({"a"}));
    f.store.reset();
    CHECK(f.storage.writes == 1);
    f.queue.next();
    f.clock.advance(1s);
    CHECK(f.storage.writes == 1);
}

TEST_CASE("the own queue is stored while another device's is shown")
{
    Fixture f;
    f.store->open(kAnna);
    f.queue.start("album", "Album", tracks({"a", "b"}), 1);
    f.store->hold();
    f.queue.restore({}, {}, tracks({"theirs"}), 0);
    // The first queue that is held is the own one.
    f.store->hold();
    f.clock.advance(1s);
    CHECK(f.entry()["queue"] == Json(tracks({"a", "b"})));

    SUBCASE("and comes back")
    {
        f.store->release(false);
        CHECK(f.currentId() == "b");
        CHECK(f.queue.state().sourceTitle == "Album");
        CHECK_FALSE(f.queue.state().playing);
    }
    SUBCASE("unless the shown one is taken over")
    {
        f.store->release(true);
        CHECK(f.currentId() == "theirs");
        f.clock.advance(1s);
        CHECK(f.entry()["queue"] == Json(tracks({"theirs"})));
    }
    SUBCASE("and belongs to its account only")
    {
        f.store->open({});
        f.store->release(false);
        CHECK(f.queue.state() == QueueState());
        f.store->open(kAnna);
        CHECK(f.currentId() == "b");
    }
}

TEST_CASE("a queue that cannot be read or written is reported")
{
    Fixture f(test::storedByEarlierClient());
    f.storage.readFailure = "Permission denied";
    CHECK(f.store->open(kAnna).isNull());
    CHECK(f.queue.state() == QueueState());
    f.storage.readFailure.clear();
    f.storage.entries[kAnnasEntry] = "{";
    CHECK(f.store->open(kAnna).isNull());
    f.storage.writeFailure = "No space left";
    f.store->flush();
    CHECK(f.log.lines == std::vector<std::string>{"The music queue could not be read: Permission denied",
                                                  "The music queue could not be saved: No space left"});
}

TEST_CASE("without a queue there is nothing to store")
{
    Fixture f(test::storedByEarlierClient());
    f.store->setQueue(nullptr);
    f.store->hold();
    CHECK(f.store->open(kAnna).isNull());
    f.store->flush();
    CHECK(f.storage.writes == 0);
}
