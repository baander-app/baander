#include "baander/client/playback/playback_queue.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

Json::Array tracks(const std::vector<std::string> &ids)
{
    Json::Array result;
    for (const std::string &id : ids) result.push_back(Json::object({{"publicId", id}, {"later", Json::array({1, "two"})}}));
    return result;
}

struct Fixture
{
    Fixture()
    {
        connections.push_back(queue.changed.connect([this](const QueueChange &change) {
            std::string touched;
            for (const auto &[part, name] : {std::pair(change.tracks, "tracks "), std::pair(change.current, "current "),
                                             std::pair(change.playing, "playing "), std::pair(change.order, "order ")}) {
                if (part) touched += name;
            }
            heard.push_back(touched);
        }));
        connections.push_back(queue.started.connect([this] { heard.push_back("started"); }));
        connections.push_back(queue.startKept.connect([this] { heard.push_back("kept"); }));
    }

    std::vector<std::string> take() { return std::exchange(heard, {}); }
    std::string currentId() const { return queue.currentTrack()["publicId"].string(); }

    PlaybackQueue queue;
    std::vector<std::string> heard;
    std::vector<Connection> connections;
};

using Heard = std::vector<std::string>;

} // namespace

TEST_CASE("a start replaces the queue, plays it and is then announced")
{
    Fixture f;
    CHECK_FALSE(f.queue.start("album", "Album", {}));
    CHECK(f.queue.start("album", "Album", tracks({"a", "b"}), 9));
    CHECK(f.take() == Heard{"tracks current playing ", "started", "kept"});
    CHECK(f.queue.state() == QueueState{.tracks = tracks({"a", "b"}), .currentIndex = 1, .playing = true, .sourceId = "album",
                                        .sourceTitle = "Album", .shuffleOrder = {}, .repeat = {}});
    CHECK(f.currentId() == "b");
}

TEST_CASE("the queue moves between its first and its last track")
{
    Fixture f;
    f.queue.next();
    f.queue.previous();
    f.queue.playAt(0);
    f.queue.togglePlaying();
    CHECK(f.take().empty());
    CHECK(f.queue.currentTrack().isNull());

    f.queue.start("album", "Album", tracks({"a", "b"}));
    f.take();
    f.queue.previous();
    CHECK(f.take().empty());
    f.queue.next();
    f.queue.next();
    CHECK(f.take() == Heard{"current "});
    CHECK(f.currentId() == "b");
    f.queue.togglePlaying();
    CHECK(f.take() == Heard{"playing "});
    f.queue.playAt(-3);
    CHECK(f.take() == Heard{"current playing "});
    CHECK(f.currentId() == "a");
    f.queue.playAt(0);
    CHECK(f.take().empty());
}

TEST_CASE("other tracks keep the source and whether they play")
{
    Fixture f;
    f.queue.start("album", "Album", tracks({"a", "b"}));
    f.take();
    CHECK_FALSE(f.queue.replace(tracks({"a"}), 1));
    CHECK_FALSE(f.queue.replace({}, 1));
    CHECK_FALSE(f.queue.replace(tracks({"a"}), -1));
    CHECK(f.queue.replace(tracks({"a", "b"}), 0));
    CHECK(f.take().empty());
    CHECK(f.queue.replace(tracks({"a", "c"}), 0));
    CHECK(f.take() == Heard{"tracks "});
    CHECK(f.queue.replace(tracks({"c", "a"}), 0));
    CHECK(f.take() == Heard{"tracks current "});
    CHECK(f.queue.state().sourceTitle == "Album");
    CHECK(f.queue.state().playing);
    CHECK(f.queue.replace({}, 0));
    CHECK(f.queue.state().sourceId.empty());
    CHECK(f.queue.state().sourceTitle.empty());
}

TEST_CASE("a queue that is put back or cleared does not play")
{
    Fixture f;
    f.queue.start("album", "Album", tracks({"a"}));
    f.take();
    f.queue.restore("list", "List", tracks({"b", "c"}), 1);
    CHECK(f.take() == Heard{"tracks current playing "});
    CHECK(f.currentId() == "c");
    CHECK_FALSE(f.queue.state().playing);
    f.queue.clear();
    CHECK(f.take() == Heard{"tracks current "});
    CHECK(f.queue.state() == QueueState());
    f.queue.clear();
    CHECK(f.take().empty());
}

TEST_CASE("a listener can undo a start while it is announced")
{
    Fixture f;
    f.queue.start("album", "Album", tracks({"a", "b"}), 1);
    f.queue.setOrder({1, 0}, {});
    const QueueState before = f.queue.state();
    f.take();

    SUBCASE("when it hears of the start")
    {
        const Connection refuses = f.queue.started.connect([&f] { f.queue.undoStart(); });
        CHECK(f.queue.start("other", "Other", tracks({"c"})));
        CHECK(f.take() == Heard{"tracks current ", "started", "tracks current "});
    }
    SUBCASE("when it hears of the change")
    {
        Connection refuses;
        refuses = f.queue.changed.connect([&](const QueueChange &) {
            refuses.disconnect();
            f.queue.undoStart();
        });
        CHECK(f.queue.start("other", "Other", tracks({"c"})));
        CHECK(f.take() == Heard{"tracks current ", "tracks current "});
    }
    CHECK(f.queue.state() == before);
    f.queue.undoStart();
    CHECK(f.queue.state() == before);
}

TEST_CASE("a start is over once it was kept")
{
    Fixture f;
    f.queue.start("album", "Album", tracks({"a"}));
    f.queue.start("other", "Other", tracks({"b"}));
    f.queue.undoStart();
    CHECK(f.currentId() == "b");
}

TEST_CASE("a listener can start another queue or delete this one")
{
    Fixture f;
    Connection again;
    again = f.queue.started.connect([&] {
        again.disconnect();
        f.queue.start("second", "Second", tracks({"b"}));
    });
    f.queue.start("first", "First", tracks({"a"}));
    CHECK(f.take() == Heard{"tracks current playing ", "started", "tracks current ", "started", "kept"});
    CHECK(f.queue.state().sourceId == "second");

    auto queue = std::make_unique<PlaybackQueue>();
    const Connection deletes = queue->changed.connect([&queue](const QueueChange &) { queue.reset(); });
    CHECK(queue->start("album", "Album", tracks({"a"})));
    CHECK(queue == nullptr);
}

TEST_CASE("the order belongs to the tracks and the repeat mode does not")
{
    Fixture f;
    const auto repeat = static_cast<RepeatMode>(1);
    f.queue.start("album", "Album", tracks({"a", "b", "c"}));
    f.take();
    f.queue.setOrder({0, 2, 1}, repeat);
    f.queue.setOrder({0, 2, 1}, repeat);
    CHECK(f.take() == Heard{"order "});
    QueueState other = f.queue.state();
    CHECK(other == f.queue.state());
    other.shuffleOrder = {0, 1, 2};
    CHECK_FALSE(other == f.queue.state());

    f.queue.replace(tracks({"a", "b", "c"}), 1);
    CHECK(f.queue.state().shuffleOrder == std::vector{0, 2, 1});
    f.queue.replace(tracks({"a", "b"}), 1);
    CHECK(f.queue.state().shuffleOrder.empty());
    f.queue.start("other", "Other", tracks({"d"}));
    CHECK(f.queue.state().repeat == repeat);
}
