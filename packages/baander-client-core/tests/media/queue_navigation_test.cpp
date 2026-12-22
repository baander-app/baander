#include "baander/client/media/queue_navigation.h"

#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <algorithm>

using namespace baander::client;

namespace {

const std::vector<int> kInOrder;

AvailableAt allBut(std::vector<int> missing)
{
    return [missing = std::move(missing)](int index) { return !std::ranges::contains(missing, index); };
}

} // namespace

TEST_CASE("the next track of a queue")
{
    CHECK(nextIndex(4, 0, RepeatMode::Off, kInOrder, allBut({})) == 1);
    CHECK(nextIndex(4, 0, RepeatMode::Off, kInOrder, allBut({1, 2})) == 3);
    CHECK(nextIndex(4, 3, RepeatMode::Off, kInOrder, allBut({})) == -1);
    CHECK(nextIndex(4, 2, RepeatMode::Off, kInOrder, allBut({3})) == -1);
    CHECK(nextIndex(4, -1, RepeatMode::Off, kInOrder, allBut({0})) == 1);
    CHECK(nextIndex(0, 0, RepeatMode::All, kInOrder, allBut({})) == -1);
}

TEST_CASE("repeating the whole queue goes on at its start, with the track itself as the last choice")
{
    CHECK(nextIndex(3, 2, RepeatMode::All, kInOrder, allBut({})) == 0);
    CHECK(nextIndex(3, 2, RepeatMode::All, kInOrder, allBut({0})) == 1);
    CHECK(nextIndex(3, 1, RepeatMode::All, kInOrder, allBut({0, 2})) == 1);
    CHECK(nextIndex(3, 1, RepeatMode::All, kInOrder, allBut({0, 1, 2})) == -1);
}

TEST_CASE("a shuffled order leads the queue")
{
    const std::vector<int> order{2, 0, 3, 1};
    CHECK(nextIndex(4, 0, RepeatMode::Off, order, allBut({})) == 3);
    CHECK(nextIndex(4, 0, RepeatMode::Off, order, allBut({3})) == 1);
    CHECK(nextIndex(4, 1, RepeatMode::Off, order, allBut({})) == -1);
    CHECK(nextIndex(4, 1, RepeatMode::All, order, allBut({})) == 2);
    // The order can be older than a queue that lost tracks.
    CHECK(nextIndex(2, 0, RepeatMode::Off, order, allBut({})) == 1);
}

TEST_CASE("the previous track continues at the end")
{
    CHECK(previousIndex(4, 2, allBut({})) == 1);
    CHECK(previousIndex(4, 2, allBut({0, 1})) == 3);
    CHECK(previousIndex(4, 0, allBut({})) == 3);
    CHECK(previousIndex(4, -1, allBut({})) == 3);
    CHECK(previousIndex(2, 0, allBut({1})) == 0);
    CHECK(previousIndex(2, 0, allBut({0, 1})) == -1);
    CHECK(previousIndex(0, 0, allBut({})) == -1);
}

TEST_CASE("a shuffled order holds every track once and starts with the current one")
{
    const test::ManualLoop clock;
    std::vector<int> order = shuffledOrder(50, 7, clock.loop);
    CHECK(order.front() == 7);
    CHECK(shuffledOrder(50, 7, clock.loop) != order);
    std::ranges::sort(order);
    REQUIRE(order.size() == 50);
    for (int index = 0; index < 50; ++index) CHECK(order[static_cast<std::size_t>(index)] == index);

    CHECK(shuffledOrder(3, -1, clock.loop).size() == 3);
    CHECK(shuffledOrder(0, 0, clock.loop).empty());
}

TEST_CASE("a track is unavailable only when it is marked so")
{
    CHECK(isAvailable(Json::object({{"publicId", "song"}})));
    CHECK(isAvailable(Json::object({{"available", true}})));
    CHECK_FALSE(isAvailable(Json::object({{"available", false}})));
}

TEST_CASE("names of the repeat modes")
{
    for (const RepeatMode mode : {RepeatMode::Off, RepeatMode::All, RepeatMode::One}) CHECK(repeatModeFromName(repeatModeName(mode)) == mode);
    CHECK(repeatModeFromName("shuffle") == RepeatMode::Off);
}
