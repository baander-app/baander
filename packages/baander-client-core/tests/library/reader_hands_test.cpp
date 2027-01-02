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
    std::optional<ColumnOnPage> columnAt(const StagePoint &) const override { return column; }

    std::vector<std::string> done;
    std::optional<ColumnOnPage> column;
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
    /** Whether text has the place of the pages. */
    bool isText = false;
    ReaderHands hands{clock.loop, [this]() -> ReaderPages & { return pages; }, [this]() -> HandsOnWords * { return hasWords ? &words : nullptr; },
                      [this] { return isText; }};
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

TEST_CASE_FIXTURE(Fixture, "a finger that taps at an edge turns at once, and two quick taps turn twice")
{
    tap({.x = 590, .y = 400});
    CHECK(pages.page() == 4);
    time += 100ms;
    tap({.x = 590, .y = 400});
    CHECK(pages.page() == 5);
    CHECK(pages.view().zoom == 1);
    tap({.x = 70, .y = 400});
    CHECK(pages.page() == 4);
    clock.advance(1s);
    CHECK(taps == 0);

    // One right beside the edge is the first of its own, and no second one that enlarges.
    time += 100ms;
    tap({.x = 80, .y = 400});
    CHECK(pages.view().zoom == 1);
    clock.advance(1s);
    CHECK(taps == 1);
}

TEST_CASE_FIXTURE(Fixture, "a tap at an edge ends the wait for a second one in the middle")
{
    tap({.x = 300, .y = 400});
    time += 100ms;
    tap({.x = 590, .y = 400});
    clock.advance(1s);
    CHECK(taps == 0);
    CHECK(pages.page() == 4);
}

TEST_CASE_FIXTURE(Fixture, "a tap at an edge moves an enlarged page first, and turns it at its end")
{
    pages.zoomBy(2, {.x = 300, .y = 400});
    for (int taken = 0; pages.room().right; ++taken) {
        REQUIRE(taken < 10);
        CHECK(pages.page() == 3);
        tap({.x = 590, .y = 400});
    }
    CHECK(pages.page() == 3);
    tap({.x = 590, .y = 400});
    CHECK(pages.page() == 4);
}

TEST_CASE_FIXTURE(Fixture, "a tap at the left edge leads on where the issue is read from right to left")
{
    pages.setRightToLeft(true);
    tap({.x = 10, .y = 400});
    CHECK(pages.page() == 4);
    tap({.x = 590, .y = 400});
    CHECK(pages.page() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a tap at an edge is one like any other where nothing follows, on the words, after a rest and with a mouse")
{
    SUBCASE("after the last page")
    {
        pages.jumpTo(7);
        tap({.x = 590, .y = 400});
        clock.advance(1s);
        CHECK(pages.page() == 7);
        CHECK(taps == 1);
    }
    SUBCASE("on a highlight")
    {
        hasWords = true;
        tap({.x = 590, .y = 50});
        clock.advance(1s);
        CHECK(pages.page() == 3);
        CHECK(taps == 0);
    }
    SUBCASE("after a rest")
    {
        hands.down(1, {.x = 590, .y = 400}, false);
        clock.advance(500ms);
        hands.up(1, {.x = 590, .y = 400}, 500ms);
        clock.advance(1s);
        CHECK(pages.page() == 3);
        CHECK(taps == 1);
    }
    SUBCASE("with a mouse")
    {
        tap({.x = 590, .y = 400}, true);
        clock.advance(1s);
        CHECK(pages.page() == 3);
        CHECK(taps == 0);
    }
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
    // An enlarged page never turns, however far the wheel goes.
    for (int notch = 1; notch <= 30; ++notch) hands.wheel(at, 0, 100, false, notch * 200ms);
    CHECK_FALSE(pages.room().down);
    CHECK(pages.page() == 3);
}

TEST_CASE_FIXTURE(Fixture, "the wheel turns a page that fits, one for each notch and one for a swipe on a touchpad")
{
    const StagePoint at{.x = 300, .y = 400};
    hands.wheel(at, 0, 100, false, 1000ms);
    CHECK(pages.page() == 4);
    hands.wheel(at, 0, 100, false, 1031ms);
    CHECK(pages.page() == 5);
    hands.wheel(at, 0, -100, false, 1100ms);
    CHECK(pages.page() == 4);
    for (int event = 0; event < 20; ++event) hands.wheel(at, 0, 12, false, 2000ms + event * 12ms);
    CHECK(pages.page() == 5);

    pages.setRightToLeft(true);
    hands.wheel(at, -100, 0, false, 3000ms);
    CHECK(pages.page() == 6);
    hands.wheel(at, 0, 100, false, 4000ms);
    CHECK(pages.page() == 7);
}

TEST_CASE_FIXTURE(Fixture, "the wheel counts by the clock of the loop where an app knows no time")
{
    const StagePoint at{.x = 300, .y = 400};
    hands.wheel(at, 0, 50, false);
    hands.wheel(at, 0, 50, false);
    CHECK(pages.page() == 4);
    clock.advance(141ms);
    hands.wheel(at, 0, 50, false);
    CHECK(pages.page() == 5);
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

TEST_CASE_FIXTURE(Fixture, "a double tap fits the column of text under it, and the next one leads back")
{
    hasWords = true;
    words.column = HandsOnWords::ColumnOnPage{.page = 3, .column = {.left = 5000, .right = 9000, .line = 4000}};
    tap({.x = 380, .y = 320});
    tap({.x = 380, .y = 320});
    // The page is 400 wide, so its column has 160 of the 552 that it fills.
    CHECK(pages.view().zoom == doctest::Approx(3.45));
    const SheetPlace line = pages.placeOf(3, {.left = 5000, .top = 4000, .right = 9000, .bottom = 4000});
    CHECK(line.left == doctest::Approx(24));
    CHECK(line.width == doctest::Approx(552));
    CHECK(line.top == doctest::Approx(400));
    CHECK(pages.settles());
    time += 1s;
    tap({.x = 300, .y = 400});
    tap({.x = 300, .y = 400});
    CHECK(pages.view().zoom == 1);
}

TEST_CASE_FIXTURE(Fixture, "a double tap zooms to 250 % where a column would not grow, and beside all words")
{
    hasWords = true;
    words.column = HandsOnWords::ColumnOnPage{.page = 3, .column = {.left = 0, .right = 10'000, .line = 4000}};
    pages.setFit(PageFit::Width);
    tap({.x = 300, .y = 320});
    tap({.x = 300, .y = 320});
    CHECK(pages.view().zoom == 2.5);
    pages.endZoom();
    words.column.reset();
    time += 1s;
    tap({.x = 300, .y = 320});
    tap({.x = 300, .y = 320});
    CHECK(pages.view().zoom == 2.5);
}

TEST_CASE_FIXTURE(Fixture, "the app scrolls the strip under a finger, and the hands move it under a mouse and the wheel")
{
    pages.setLayout(PageLayout::Scroll);
    const double top = pages.scroll().top;
    drag({.x = 300, .y = 700}, {.x = 300, .y = 200}, 20);
    drag({.x = 500, .y = 400}, {.x = 100, .y = 400}, 4);
    CHECK(pages.scroll().top == top);
    drag({.x = 300, .y = 700}, {.x = 300, .y = 200}, 20, true);
    CHECK(pages.scroll().top > top + 400);
    CHECK(pages.hasTurned());
    const ReaderPages::ScrollPlace before = pages.scroll();
    hands.wheel({.x = 300, .y = 400}, 0, 100, false);
    CHECK(pages.scroll().top == before.top + 100);
    CHECK(pages.scroll().orders == before.orders + 1);
}

TEST_CASE_FIXTURE(Fixture, "on text a tap at an edge turns, and every other one counts at once")
{
    isText = true;
    tap({.x = 590, .y = 400});
    CHECK(pages.page() == 4);
    tap({.x = 70, .y = 400});
    CHECK(pages.page() == 3);
    CHECK(taps == 0);
    tap({.x = 300, .y = 400});
    CHECK(taps == 1);
    time += 100ms;
    tap({.x = 300, .y = 400});
    CHECK(taps == 2);
    CHECK(pages.view().zoom == 1);
    tap({.x = 590, .y = 400}, true);
    CHECK(taps == 3);
    pages.jumpTo(7);
    tap({.x = 590, .y = 400});
    CHECK(taps == 4);
    hands.down(1, {.x = 70, .y = 400}, false);
    clock.advance(500ms);
    hands.up(1, {.x = 70, .y = 400}, time);
    CHECK(taps == 5);
    CHECK(pages.page() == 7);
    clock.advance(1s);
    CHECK(taps == 5);
}

TEST_CASE_FIXTURE(Fixture, "a tap at the edge of text turns where an enlarged page behind it would move")
{
    pages.zoomBy(2, {.x = 300, .y = 400});
    isText = true;
    tap({.x = 590, .y = 400});
    CHECK(pages.page() == 4);
    pages.setRightToLeft(true);
    tap({.x = 590, .y = 400});
    CHECK(pages.page() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a swipe turns text when the finger leaves it, and nothing else moves the page behind it")
{
    pages.zoomBy(2, {.x = 300, .y = 400});
    isText = true;
    const auto before = pages.standing();
    hands.down(1, {.x = 500, .y = 400}, false);
    hands.moved(1, {.x = 300, .y = 410}, 10ms);
    CHECK(pages.swipe() == 0);
    SUBCASE("the app scrolls with the finger") { hands.cancelled(1); }
    SUBCASE("with a second finger")
    {
        hands.down(2, {.x = 100, .y = 400}, false);
        hands.moved(2, {.x = 20, .y = 400}, 20ms);
        hands.up(2, {.x = 20, .y = 400}, 30ms);
        hands.moved(1, {.x = 100, .y = 400}, 40ms);
        hands.up(1, {.x = 100, .y = 400}, 50ms);
    }
    SUBCASE("to the left")
    {
        hands.up(1, {.x = 200, .y = 410}, 20ms);
        CHECK(pages.page() == 4);
        return;
    }
    drag({.x = 300, .y = 600}, {.x = 310, .y = 200}, 5);
    drag({.x = 500, .y = 400}, {.x = 100, .y = 400}, 5, true);
    hands.wheel({.x = 300, .y = 400}, 0, 100, false, 1s);
    hands.wheel({.x = 300, .y = 400}, 0, -100, true, 2s);
    CHECK(pages.page() == 3);
    CHECK(pages.standing().view == before.view);
    CHECK(taps == 0);
}

TEST_CASE_FIXTURE(Fixture, "a tap at the edge of pages that scroll is one for the controls")
{
    pages.setLayout(PageLayout::Scroll);
    tap({.x = 590, .y = 400});
    clock.advance(300ms);
    CHECK(taps == 1);
    CHECK(pages.page() == 3);
}
