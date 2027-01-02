#include "baander/client/library/wheel_turns.h"

#include <doctest/doctest.h>

#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

/** A swipe on a touchpad, which goes on for a while after the fingers have left it. */
const std::vector<double> kSwipe{4, 12, 30, 40, 40, 34, 28, 20, 14, 9, 5, 2, 1};


/** The steps for these moves down, each of which comes so long after the one before. */
std::vector<int> stepsOf(const std::vector<double> &moves, milliseconds gap, WheelTurns turns = {}, milliseconds time = 1000ms)
{
    std::vector<int> steps;
    for (const double down : moves) {
        if (const auto step = turns.stepOf(0, down, time, false)) steps.push_back(*step);
        time += gap;
    }
    return steps;
}

} // namespace

TEST_CASE("the wheel turns once for each notch, also for two that follow closely")
{
    CHECK(stepsOf({100}, 0ms) == std::vector{1});
    CHECK(stepsOf({100, 100}, 31ms) == std::vector{1, 1});
    CHECK(stepsOf({100, -100, -100}, 31ms) == std::vector{1, -1, -1});
}

TEST_CASE("the wheel turns once for a swipe on a touchpad, however often it reports, and again when that has rested")
{
    CHECK(stepsOf(kSwipe, 12ms) == std::vector{1});
    std::vector<double> back;
    for (const double down : kSwipe) back.push_back(-down);
    CHECK(stepsOf(back, 12ms) == std::vector{-1});

    WheelTurns turns;
    milliseconds time = 1000ms;
    int steps = 0;
    for (const milliseconds rest : {0ms, 141ms, 100ms}) {
        time += rest;
        for (const double down : kSwipe) {
            steps += turns.stepOf(0, down, time, false).value_or(0);
            time += 12ms;
        }
    }
    CHECK(steps == 2);
}

TEST_CASE("the wheel does not turn for a touch of it")
{
    CHECK(stepsOf({10, 10, 10}, 20ms).empty());
    CHECK(stepsOf({0}, 0ms).empty());
}

TEST_CASE("the wheel follows the way of the pages sideways, and not up and down")
{
    CHECK(WheelTurns().stepOf(100, 0, 1s, false) == 1);
    CHECK(WheelTurns().stepOf(100, 0, 1s, true) == -1);
    CHECK(WheelTurns().stepOf(0, 100, 1s, true) == 1);
}
