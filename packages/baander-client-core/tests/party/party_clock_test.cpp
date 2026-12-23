#include "baander/client/party/party_clock.h"
#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <cstdint>
#include <optional>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

/** A clock whose requests the test answers after the round trip it chooses. */
struct Fixture
{
    test::ManualLoop time;
    std::vector<std::int64_t> asked;
    PartyClock clock{time.loop, [this](std::int64_t number) { asked.push_back(number); }};

    /** The server's clock is `ahead` of the loop's; `late` of the round trip passes on the way back. */
    void answer(milliseconds ahead, milliseconds roundTrip, milliseconds late)
    {
        const std::int64_t number = asked.back();
        time.advance(roundTrip - late);
        const WallTime serverTime(time.loop.now().time_since_epoch() + ahead);
        time.advance(late);
        clock.receive(number, serverTime);
    }

    bool untilAsked(std::size_t count)
    {
        return time.advanceUntil([&] { return asked.size() >= count; });
    }

    /** What the estimate has the server's clock ahead of the loop's. */
    std::optional<milliseconds> ahead() const
    {
        const auto now = clock.serverNow();
        if (!now) return std::nullopt;
        return now->time_since_epoch() - time.loop.now().time_since_epoch();
    }
};

} // namespace

TEST_CASE("the sample with the shortest round trip gives the server's time")
{
    Fixture f;
    CHECK_FALSE(f.clock.serverNow());
    f.clock.start();
    // Most of this round trip lies in the way back, which spoils the estimate by half of it.
    f.answer(1000s, 400ms, 390ms);
    CHECK(f.ahead() == 1000s - 190ms);
    REQUIRE(f.untilAsked(2));
    f.answer(1000s, 20ms, 10ms);
    CHECK(f.ahead() == 1000s);
    REQUIRE(f.untilAsked(3));
    f.answer(1000s, 300ms, 299ms);
    CHECK(f.ahead() == 1000s);
}

TEST_CASE("three samples settle the estimate, and the next request follows after half a minute")
{
    Fixture f;
    f.clock.start();
    for (std::size_t count = 1; count <= 3; ++count) {
        REQUIRE(f.untilAsked(count));
        f.answer(1000s, 100ms, 50ms);
    }
    f.time.advance(29'899ms);
    CHECK(f.asked.size() == 3);
    f.time.advance(1ms);
    CHECK(f.asked.size() == 4);
    f.answer(1000s, 100ms, 50ms);
    f.time.advance(29'899ms);
    CHECK(f.asked.size() == 4);
}

TEST_CASE("only the last eight samples count")
{
    Fixture f;
    f.clock.start();
    f.answer(500ms, 2ms, 1ms);
    for (std::size_t count = 2; count <= 8; ++count) {
        REQUIRE(f.untilAsked(count));
        f.answer(9s, 100ms, 50ms);
    }
    CHECK(f.ahead() == 500ms);
    REQUIRE(f.untilAsked(9));
    f.answer(9s, 100ms, 50ms);
    CHECK(f.ahead() == 9s);
}

TEST_CASE("a lost answer does not end the sampling")
{
    Fixture f;
    f.clock.start();
    REQUIRE(f.untilAsked(10));
    CHECK_FALSE(f.clock.serverNow());
    f.clock.receive(f.asked.front(), WallTime(1s));
    CHECK_FALSE(f.clock.serverNow());
    f.answer(70ms, 0ms, 0ms);
    CHECK(f.ahead() == 70ms);
}

TEST_CASE("a stopped clock keeps its estimate and drops late answers")
{
    Fixture f;
    f.clock.start();
    f.answer(1s, 10ms, 5ms);
    REQUIRE(f.untilAsked(2));
    f.clock.stop();
    f.answer(9'999ms, 0ms, 0ms);
    CHECK(f.ahead() == 1s);
    f.time.advance(1min);
    CHECK(f.asked.size() == 2);
    f.clock.start();
    CHECK(f.asked.size() == 3);
    CHECK_FALSE(f.clock.serverNow());
}

TEST_CASE("the estimate starts over when the computer has slept")
{
    Fixture f;
    f.clock.start();
    for (std::size_t count = 1; count <= 3; ++count) {
        REQUIRE(f.untilAsked(count));
        f.answer(500ms, 2ms, 1ms);
    }
    REQUIRE(f.untilAsked(4));
    const std::int64_t beforeSleep = f.asked.back();

    // The system counted the slept time 700 ms too short.
    f.time.jump(10min);
    REQUIRE(f.asked.size() == 5);
    f.clock.receive(beforeSleep, WallTime(1s));
    CHECK(f.ahead() == 500ms);
    f.answer(1'200ms, 100ms, 50ms);
    CHECK(f.ahead() == 1'200ms);
    f.time.advance(900ms);
    CHECK(f.asked.size() == 6);
}
