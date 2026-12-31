#include "baander/client/library/reader_hands.h"

#include "baander/client/base/scope.h"

#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

/** A page whose words lie above 300, with a highlight above 100. */
struct SampleWords final : HandsOnWords
{
    bool dragFrom(const StagePoint &at) override
    {
        if (at.y > 300) return false;
        done.emplace_back("drag");
        return true;
    }
    Hold holdAt(const StagePoint &at) override
    {
        done.emplace_back("hold");
        return at.y > 600 ? Hold::Refused : at.y > 300 ? Hold::Nothing : Hold::Selects;
    }
    void selectTo(const StagePoint &at) override { done.push_back("to " + std::to_string(static_cast<int>(at.x))); }
    void endSelecting() override { done.emplace_back("end"); }
    bool tapAt(const StagePoint &at) override { return at.y < 100; }

    std::vector<std::string> done;
};

/** Seven pages of 400 by 800 on a stage of 600 by 800, open at the third. */
struct Fixture
{
    Fixture()
    {
        pages.resize({.width = 600, .height = 800});
        scope.connect(hands.tapped, [this] { ++taps; });
        scope.connect(hands.held, [this] { ++holds; });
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
    SampleWords words;
    /** Whether the hands know of the words. */
    bool hasWords = false;
    ReaderHands hands{clock.loop, [this]() -> ReaderPages & { return pages; }, [this]() -> HandsOnWords * { return hasWords ? &words : nullptr; }};
    milliseconds time{0};
    int taps = 0;
    int holds = 0;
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

TEST_CASE_FIXTURE(Fixture, "a finger pulls the next page in from the left where the issue is read from right to left")
{
    pages.setRightToLeft(true);
    drag({.x = 100, .y = 400}, {.x = 400, .y = 410}, 60);
    CHECK(pages.page() == 4);
    drag({.x = 160, .y = 400}, {.x = 100, .y = 400}, 4);
    CHECK(pages.page() == 3);
    // An enlarged page moves first, and turns at its left edge.
    pages.zoomBy(2, {.x = 300, .y = 400});
    drag({.x = 100, .y = 400}, {.x = 300, .y = 400}, 20);
    CHECK(pages.page() == 3);
    CHECK_FALSE(pages.room().left);
    drag({.x = 100, .y = 400}, {.x = 300, .y = 400}, 20);
    CHECK(pages.page() == 4);
    CHECK_FALSE(pages.room().right);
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

TEST_CASE_FIXTURE(Fixture, "a mouse that drags from a word selects, and moves the page from anywhere else")
{
    hasWords = true;
    pages.zoomBy(2, {.x = 300, .y = 0});
    const double left = pages.place({3}, 0).left;
    drag({.x = 300, .y = 200}, {.x = 200, .y = 200}, 2, true);
    CHECK(words.done == std::vector<std::string>{"drag", "to 250", "to 200", "end"});
    CHECK(pages.place({3}, 0).left == left);
    drag({.x = 300, .y = 400}, {.x = 200, .y = 400}, 2, true);
    CHECK(pages.place({3}, 0).left < left);
    CHECK(words.done.size() == 4);
}

TEST_CASE_FIXTURE(Fixture, "a finger turns the page also from a word, unless it has rested there")
{
    hasWords = true;
    drag({.x = 500, .y = 200}, {.x = 200, .y = 200}, 60);
    CHECK(pages.page() == 4);
    CHECK(words.done.empty());

    hands.down(1, {.x = 500, .y = 200}, false);
    clock.advance(499ms);
    CHECK(words.done.empty());
    clock.advance(1ms);
    CHECK(holds == 1);
    hands.moved(1, {.x = 200, .y = 200}, 600ms);
    hands.up(1, {.x = 200, .y = 200}, 700ms);
    CHECK(words.done == std::vector<std::string>{"hold", "to 200", "end"});
    CHECK(pages.page() == 4);
    clock.advance(1s);
    CHECK(taps == 0);
}

TEST_CASE_FIXTURE(Fixture, "a rest where nothing can be selected leaves the finger as it was, and one that was refused does nothing more")
{
    hasWords = true;
    hands.down(1, {.x = 500, .y = 400}, false);
    clock.advance(500ms);
    CHECK(holds == 0);
    hands.moved(1, {.x = 200, .y = 400}, 600ms);
    hands.up(1, {.x = 200, .y = 400}, 1000ms);
    CHECK(pages.page() == 4);

    hands.down(1, {.x = 500, .y = 700}, false);
    clock.advance(500ms);
    CHECK(holds == 1);
    hands.up(1, {.x = 500, .y = 700}, 1600ms);
    clock.advance(1s);
    CHECK(taps == 0);
}

TEST_CASE_FIXTURE(Fixture, "a second finger ends a selection, and no finger that moves, leaves or belongs to a mouse counts as resting")
{
    hasWords = true;
    hands.down(1, {.x = 300, .y = 200}, false);
    clock.advance(500ms);
    hands.down(2, {.x = 400, .y = 200}, false);
    CHECK(words.done == std::vector<std::string>{"hold", "end"});
    hands.up(1, {.x = 300, .y = 200}, 600ms);
    hands.up(2, {.x = 400, .y = 200}, 600ms);
    words.done.clear();

    hands.down(1, {.x = 300, .y = 200}, false);
    hands.moved(1, {.x = 300, .y = 230}, 700ms);
    clock.advance(1s);
    hands.up(1, {.x = 300, .y = 230}, 800ms);
    tap({.x = 300, .y = 200});
    clock.advance(1s);
    hands.down(1, {.x = 300, .y = 200}, true);
    clock.advance(1s);
    hands.up(1, {.x = 300, .y = 200}, 900ms);
    CHECK(words.done.empty());

    // The rest of a finger that has left is none of the mouse that comes after it.
    hands.down(1, {.x = 300, .y = 200}, false);
    clock.advance(400ms);
    hands.up(1, {.x = 300, .y = 200}, 1300ms);
    hands.down(2, {.x = 300, .y = 200}, true);
    clock.advance(400ms);
    CHECK(words.done.empty());
}

TEST_CASE_FIXTURE(Fixture, "a tap that was for the words does nothing else, and is no first half of a double tap")
{
    hasWords = true;
    tap({.x = 300, .y = 50});
    tap({.x = 300, .y = 50});
    clock.advance(1s);
    CHECK(taps == 0);
    CHECK(pages.view().zoom == 1);
    tap({.x = 300, .y = 200});
    clock.advance(1s);
    CHECK(taps == 1);
}
