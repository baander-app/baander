#include "baander/client/library/reader_hands.h"

#include "baander/client/base/scope.h"

#include "support/manual_host.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

/** Seven pages of 400 by 800 on a stage of 600 by 800, open at the third. */
struct Fixture
{
    Fixture()
    {
        pages.resize({.width = 600, .height = 800});
        scope.connect(hands.tapped, [this] { ++taps; });
    }

    /** One finger goes this way in steps of 10 ms and leaves the stage. */
    void drag(const StagePoint &from, const StagePoint &to, int steps, bool isMouse = false)
    {
        hands.down(1, from, isMouse);
        StagePoint at = from;
        for (int i = 1; i <= steps; ++i) {
            time += 10ms;
            at = {.x = from.x + (to.x - from.x) * i / steps, .y = from.y + (to.y - from.y) * i / steps};
            hands.moved(1, at, time);
        }
        hands.up(1, at, time);
    }
    void tap(const StagePoint &at, bool isMouse = false)
    {
        hands.down(1, at, isMouse);
        hands.up(1, at, time);
    }

    test::ManualLoop clock;
    ReaderPages pages{7, std::vector<PageSize>(7, {.width = 400, .height = 800}), 3};
    ReaderHands hands{clock.loop, [this]() -> ReaderPages & { return pages; }};
    milliseconds time{0};
    int taps = 0;
    Scope scope;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a finger turns a page that fits, and a mouse does not")
{
    drag({.x = 500, .y = 400}, {.x = 200, .y = 410}, 60);
    CHECK(pages.page() == 4);
    drag({.x = 100, .y = 400}, {.x = 160, .y = 400}, 4);
    CHECK(pages.page() == 3);
    drag({.x = 500, .y = 400}, {.x = 100, .y = 400}, 10, true);
    CHECK(pages.page() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a finger moves a page that is larger than the stage, and turns it at its edge")
{
    pages.zoomBy(2, {.x = 300, .y = 400});
    drag({.x = 500, .y = 400}, {.x = 300, .y = 400}, 20);
    CHECK(pages.page() == 3);
    CHECK_FALSE(pages.room().right);
    drag({.x = 500, .y = 400}, {.x = 300, .y = 400}, 20);
    CHECK(pages.page() == 4);
    drag({.x = 300, .y = 500}, {.x = 300, .y = 300}, 20);
    CHECK(pages.page() == 4);
    CHECK(pages.view().down == doctest::Approx(0.25));
}

TEST_CASE_FIXTURE(Fixture, "two fingers zoom, and the one that stays moves the page")
{
    hands.down(1, {.x = 250, .y = 400}, false);
    hands.down(2, {.x = 350, .y = 400}, false);
    hands.moved(1, {.x = 200, .y = 400}, 10ms);
    hands.moved(2, {.x = 400, .y = 400}, 10ms);
    CHECK(pages.view().zoom == doctest::Approx(2));
    const double down = pages.view().down;
    hands.up(1, {.x = 200, .y = 400}, 20ms);
    hands.moved(2, {.x = 400, .y = 300}, 30ms);
    CHECK(pages.view().down > down);
    CHECK(pages.view().zoom == doctest::Approx(2));
    hands.up(2, {.x = 400, .y = 300}, 40ms);
    clock.advance(1s);
    CHECK(taps == 0);
}

TEST_CASE_FIXTURE(Fixture, "one tap of a finger is told once no second one has followed")
{
    tap({.x = 300, .y = 400});
    CHECK(taps == 0);
    clock.advance(300ms);
    CHECK(taps == 1);

    time += 1s;
    tap({.x = 300, .y = 400});
    time += 200ms;
    tap({.x = 310, .y = 400});
    clock.advance(1s);
    CHECK(taps == 1);
    CHECK(pages.view().zoom == doctest::Approx(2.5));
}

TEST_CASE_FIXTURE(Fixture, "a click tells nothing, and a double click zooms")
{
    tap({.x = 300, .y = 400}, true);
    clock.advance(1s);
    CHECK(taps == 0);
    time += 1s;
    tap({.x = 300, .y = 400}, true);
    time += 100ms;
    tap({.x = 300, .y = 400}, true);
    CHECK(pages.view().zoom == doctest::Approx(2.5));
}

TEST_CASE_FIXTURE(Fixture, "a swipe that the system takes away goes back")
{
    hands.down(1, {.x = 500, .y = 400}, false);
    hands.moved(1, {.x = 200, .y = 400}, 10ms);
    CHECK(pages.swipe() == -300);
    hands.cancelled(1);
    CHECK(pages.swipe() == 0);
    CHECK(pages.page() == 3);
}

TEST_CASE_FIXTURE(Fixture, "the wheel moves the page, or zooms at the pointer")
{
    const StagePoint at{.x = 300, .y = 400};
    hands.wheel(at, 0, -100, true);
    CHECK(pages.view().zoom == doctest::Approx(1.284).epsilon(0.001));
    pages.zoomBy(2, at);
    const double down = pages.view().down;
    hands.wheel(at, 0, 50, false);
    CHECK(pages.view().down > down);
    CHECK(pages.page() == 3);
}
