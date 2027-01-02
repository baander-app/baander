#include "baander/client/library/reader_pages.h"

#include <doctest/doctest.h>

#include <random>
#include <string>

using namespace baander::client;

namespace {

constexpr StageSize kWide{.width = 1200, .height = 800};
constexpr StageSize kNarrow{.width = 600, .height = 800};

std::vector<Spread> spreads(int pageCount, bool shifted, const std::vector<PageSize> &sizes = {})
{
    return pageSpreads({.pageCount = pageCount, .pageSizes = sizes, .twoPages = true, .shifted = shifted});
}

/** An issue whose pages are twice as high as wide, open on a stage. */
ReaderPages opened(const StageSize &stage, int pageCount = 7, int page = 1)
{
    ReaderPages pages(pageCount, std::vector<PageSize>(static_cast<std::size_t>(pageCount), {.width = 400, .height = 800}), page);
    pages.resize(stage);
    return pages;
}

/** The point of the stage in the middle. */
constexpr StagePoint middleOf(const StageSize &stage) { return {.x = stage.width / 2, .y = stage.height / 2}; }

} // namespace

TEST_CASE("the cover stands alone, and with the shift the pairs begin with it")
{
    CHECK(spreads(7, false) == std::vector<Spread>{{1}, {2, 3}, {4, 5}, {6, 7}});
    CHECK(spreads(7, true) == std::vector<Spread>{{1, 2}, {3, 4}, {5, 6}, {7}});
    CHECK(spreads(1, true) == std::vector<Spread>{{1}});
    CHECK(pageSpreads({.pageCount = 3, .pageSizes = {}, .twoPages = false, .shifted = false}) == std::vector<Spread>{{1}, {2}, {3}});
}

TEST_CASE("a wide page always stands alone")
{
    const PageSize upright{.width = 595, .height = 842};
    const PageSize wide{.width = 1190, .height = 842};
    CHECK(spreads(7, false, {upright, upright, upright, wide, upright, upright, upright}) == std::vector<Spread>{{1}, {2, 3}, {4}, {5, 6}, {7}});
    CHECK(spreads(4, true, {upright, upright, wide, upright}) == std::vector<Spread>{{1, 2}, {3}, {4}});
}

TEST_CASE("the shown pages have a name")
{
    CHECK(spreadNumbers({1}) == "1");
    CHECK(spreadNumbers({2, 3}) == "2–3");
    CHECK(spreadName({1}, 64) == "Page 1 of 64");
    CHECK(spreadName({2, 3}, 64) == "Pages 2 and 3 of 64");
}

TEST_CASE("the page that the reader stands at outlasts another size of the stage")
{
    ReaderPages pages = opened(kWide, 7, 4);
    pages.turn(1);
    CHECK(pages.around().shown == Spread{6, 7});
    pages.resize(kNarrow);
    CHECK(pages.around().shown == Spread{6});
    CHECK(pages.around().before == Spread{5});
    pages.press(ReaderKey::Left);
    pages.resize(kWide);
    CHECK(pages.around().shown == Spread{4, 5});
    CHECK(pages.around().after == Spread{6, 7});
}

TEST_CASE("an issue opens at a page that it has")
{
    CHECK(opened(kNarrow, 7, 40).page() == 7);
    CHECK(ReaderPages(7, {}, std::nullopt).page() == 1);
    CHECK_FALSE(opened(kNarrow, 7, 4).hasTurned());
}

TEST_CASE("the page to remember is the first one shown, and the last one as soon as it is in view")
{
    ReaderPages pages = opened(kWide);
    pages.turn(1);
    CHECK(pages.readPage() == 2);
    pages.press(ReaderKey::End);
    CHECK(pages.around().shown == Spread{6, 7});
    CHECK(pages.readPage() == 7);
}

TEST_CASE("nothing turns at the ends of an issue")
{
    ReaderPages pages = opened(kNarrow, 2);
    pages.turn(-1);
    CHECK(pages.page() == 1);
    CHECK_FALSE(pages.hasTurned());
    pages.turn(1);
    pages.turn(1);
    CHECK(pages.page() == 2);
}

TEST_CASE("a page fits the stage, or its width")
{
    ReaderPages pages = opened(kNarrow);
    SheetPlace place = pages.place({1}, 0);
    CHECK(place.width == doctest::Approx(400));
    CHECK(place.left == doctest::Approx(100));
    CHECK_FALSE(pages.room().any());
    pages.setFit(PageFit::Width);
    place = pages.place({1}, 0);
    CHECK(place.width == doctest::Approx(600));
    CHECK(place.height == doctest::Approx(1200));
    CHECK(pages.room().down);
}

TEST_CASE("a key moves within a page that is larger than the stage, and turns at its edge")
{
    ReaderPages pages = opened(kNarrow);
    pages.setFit(PageFit::Width);
    pages.press(ReaderKey::Down);
    CHECK(pages.place({1}, 0).top == doctest::Approx(-200));
    CHECK(pages.page() == 1);
    pages.press(ReaderKey::PageDown);
    CHECK(pages.place({1}, 0).top == doctest::Approx(-400));
    pages.press(ReaderKey::PageDown);
    CHECK(pages.page() == 2);
    CHECK(pages.place({2}, 0).top == doctest::Approx(0));
    // Back at the end of the page before, where the reading went on from.
    pages.press(ReaderKey::Up);
    CHECK(pages.page() == 1);
    CHECK(pages.place({1}, 0).top == doctest::Approx(-400));
}

TEST_CASE("Page Down goes to the next column of a page that is also too wide, before it turns")
{
    ReaderPages pages = opened(kNarrow);
    // 1000 points wide and 2000 high.
    pages.zoomBy(2.5, {});
    pages.press(ReaderKey::PageDown);
    pages.press(ReaderKey::PageDown);
    CHECK_FALSE(pages.room().down);
    CHECK(pages.room().right);
    pages.press(ReaderKey::PageDown);
    CHECK(pages.page() == 1);
    CHECK_FALSE(pages.room().right);
    CHECK(pages.view().down == 0);
    pages.press(ReaderKey::PageUp);
    CHECK_FALSE(pages.room().left);
    CHECK(pages.view().down == 1);
}

TEST_CASE("the arrows to the sides turn a page that is not too wide")
{
    ReaderPages pages = opened(kNarrow);
    pages.press(ReaderKey::Right);
    CHECK(pages.page() == 2);
    pages.zoomBy(2.5, middleOf(kNarrow));
    pages.press(ReaderKey::Right);
    CHECK(pages.page() == 2);
    pages.press(ReaderKey::Right);
    CHECK_FALSE(pages.room().right);
    pages.press(ReaderKey::Right);
    CHECK(pages.page() == 3);
    pages.press(ReaderKey::Left);
    CHECK(pages.page() == 2);
    CHECK_FALSE(pages.room().right);
}

TEST_CASE("the zoom goes in steps, stays within its limits and keeps the point under the pointer")
{
    ReaderPages pages = opened(kNarrow);
    pages.press(ReaderKey::ZoomIn);
    CHECK(pages.view().zoom == doctest::Approx(1.25));
    pages.press(ReaderKey::ZoomOut);
    pages.press(ReaderKey::ZoomOut);
    CHECK(pages.view().zoom == doctest::Approx(1));
    for (int i = 0; i < 20; ++i) pages.press(ReaderKey::ZoomIn);
    CHECK(pages.view().zoom == doctest::Approx(4));
    pages.press(ReaderKey::ZoomReset);
    CHECK(pages.view().zoom == 1);

    const StagePoint at{.x = 200, .y = 300};
    const SheetPlace before = pages.place({1}, 0);
    pages.zoomBy(3, at);
    const SheetPlace after = pages.place({1}, 0);
    CHECK((at.x - after.left) / after.width == doctest::Approx((at.x - before.left) / before.width));
    CHECK((at.y - after.top) / after.height == doctest::Approx((at.y - before.top) / before.height));

    pages.zoomInOrOut(at);
    CHECK(pages.view().zoom == 1);
    pages.zoomInOrOut(at);
    CHECK(pages.view().zoom == doctest::Approx(2.5));
}

TEST_CASE("the zoom stays when the page turns, and another fit takes it back")
{
    ReaderPages pages = opened(kNarrow);
    pages.zoomBy(2, {});
    pages.turn(1);
    CHECK(pages.view().zoom == 2);
    CHECK(pages.view().down == 0);
    pages.setFit(PageFit::Width);
    CHECK(pages.view().zoom == 1);
}

TEST_CASE("a swipe turns after a fifth of the width, or at once when it is quick")
{
    ReaderPages pages = opened(kNarrow, 7, 3);
    const auto swiped = [&pages](double distance, double speed) {
        pages.swipeBy(distance);
        pages.releaseSwipe(speed);
        CHECK(pages.swipe() == 0);
        return pages.page();
    };
    CHECK(swiped(-100, 0) == 3);
    CHECK(swiped(-130, 0) == 4);
    CHECK(swiped(-20, -0.5) == 5);
    // It came back quickly.
    CHECK(swiped(-300, 0.5) == 5);
    CHECK(swiped(130, 0) == 4);
}

TEST_CASE("a page without a neighbour does not follow a swipe")
{
    ReaderPages pages = opened(kNarrow, 2);
    pages.swipeBy(80);
    CHECK(pages.swipe() == 0);
    pages.swipeBy(-80);
    CHECK(pages.swipe() == -80);
}

TEST_CASE("the way back after a jump leads to the page before the jump, and is gone after its use")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    CHECK(pages.returnPage() == 0);
    pages.jumpTo(60);
    CHECK(pages.page() == 60);
    CHECK(pages.returnPage() == 12);
    pages.goBack();
    CHECK(pages.page() == 12);
    CHECK(pages.returnPage() == 0);
    pages.goBack();
    CHECK(pages.page() == 12);
}

TEST_CASE("the way back after a jump shows the page as large as it was and at the same place, whatever a find has enlarged")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    SUBCASE("a whole page")
    {
        pages.goToFind(20);
        pages.showFind(20, {1000, 4000, 1400, 4050}, {.left = 800, .right = 3000, .line = 4025, .lineHeight = 50});
        CHECK(pages.view().zoom > 2);
        pages.goBack();
        CHECK(pages.page() == 12);
        CHECK(pages.view() == PageView());
    }
    SUBCASE("a part of an enlarged one")
    {
        pages.zoomBy(3, {.x = 250, .y = 300});
        const PageView before = pages.view();
        pages.jumpTo(60);
        pages.endZoom();
        pages.goBack();
        CHECK(pages.page() == 12);
        CHECK(pages.view() == before);
    }
    SUBCASE("a part of a strip")
    {
        pages.setLayout(PageLayout::Scroll);
        pages.scrolledTo({.x = 0, .y = pages.scroll().top + 300});
        const double top = pages.scroll().top;
        const int page = pages.page();
        pages.jumpTo(60);
        const int orders = pages.scroll().orders;
        SUBCASE("on the same stage")
        {
            pages.goBack();
            CHECK(pages.scroll().top == doctest::Approx(top));
            CHECK(pages.scroll().orders > orders);
        }
        SUBCASE("on a wider one")
        {
            const PageBox before = [&] {
                ReaderPages same = pages;
                same.goBack();
                return same.sightOf(page);
            }();
            pages.resize({.width = 700, .height = 800});
            pages.goBack();
            CHECK(std::abs(pages.sightOf(page).top - before.top) < 40);
        }
        SUBCASE("in pages that turn by now")
        {
            pages.setLayout(PageLayout::One);
            pages.goBack();
            CHECK(pages.view() == PageView());
        }
        CHECK(pages.page() == page);
    }
}

TEST_CASE("the column of a find fills the width where the lines of a whole page are too low to be read")
{
    // A page is 400 by 800 on the stage, and a line of a hundredth 8 high.
    ReaderPages pages = opened(kNarrow, 12, 3);
    pages.jumpTo(6);
    const PageBox find{7000, 4000, 7600, 4100};
    const TextColumn column{.left = 5200, .right = 9200, .line = 4050, .lineHeight = 100};
    SUBCASE("in pages that turn") {}
    SUBCASE("in a strip, where pages are 600 wide")
    {
        pages.setLayout(PageLayout::Scroll);
        pages.resize({.width = 300, .height = 800});
    }
    pages.showFind(6, find, column);
    const double width = pages.stage().width;
    const SheetPlace fitted = pages.placeOf(6, {column.left, 4000, column.right, 4100});
    CHECK(fitted.left == doctest::Approx(width * 0.04));
    CHECK(fitted.width == doctest::Approx(width * 0.92));
    CHECK(fitted.top + fitted.height / 2 == doctest::Approx(400));
    CHECK(pages.isLook());
    CHECK_FALSE(pages.hasTurned());
    // The next one on such a page has the width of its own column, whatever is enlarged by then.
    pages.showFind(6, {1000, 2000, 1400, 2100}, {.left = 800, .right = 4600, .line = 2050, .lineHeight = 100});
    CHECK(pages.placeOf(6, {800, 2000, 4600, 2100}).width == doctest::Approx(width * 0.92));
}

TEST_CASE("a find whose lines can be read only comes into sight")
{
    ReaderPages pages = opened(kNarrow, 12, 6);
    const TextColumn column{.left = 5200, .right = 9200, .line = 4050, .lineHeight = 120};
    pages.showFind(6, {7000, 4000, 7600, 4120}, column);
    CHECK(pages.view().zoom == 1);
    // Also on a page that somebody has enlarged, which keeps its size.
    pages.zoomBy(3, {.x = 300, .y = 100});
    pages.showFind(6, {7000, 9000, 7600, 9120}, column);
    CHECK(pages.view().zoom == 3);
    const SheetPlace place = pages.placeOf(6, {7000, 9000, 7600, 9120});
    CHECK(place.top > 0);
    CHECK(place.top + place.height < 800);
}

TEST_CASE("the way back after a jump leads through several jumps, the last one first")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    pages.jumpTo(60);
    pages.press(ReaderKey::End);
    pages.press(ReaderKey::Home);
    for (const int page : {100, 60, 12}) {
        CHECK(pages.returnPage() == page);
        pages.goBack();
        CHECK(pages.page() == page);
    }
    CHECK(pages.returnPage() == 0);
}

TEST_CASE("the way back after a jump is not there for a turn, and stays when the member turns after a jump")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    pages.turn(1);
    pages.press(ReaderKey::Right);
    CHECK(pages.returnPage() == 0);
    pages.jumpTo(60);
    pages.turn(-1);
    pages.swipeBy(-400);
    pages.releaseSwipe(0);
    CHECK(pages.returnPage() == 14);
}

TEST_CASE("the way back after a jump is not needed for a page that is in sight already")
{
    ReaderPages pages = opened(kWide, 100, 40);
    CHECK(pages.around().shown == Spread{40, 41});
    pages.jumpTo(41);
    CHECK(pages.page() == 41);
    CHECK(pages.around().shown == Spread{40, 41});
    CHECK(pages.returnPage() == 0);
}

TEST_CASE("the way back after a jump leads from the last page back when a mark lies past the end")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    pages.jumpTo(120);
    CHECK(pages.page() == 100);
    CHECK(pages.returnPage() == 12);
}

TEST_CASE("the place that is remembered is a page that the member turned to, not one that a link or a jump opened")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    CHECK_FALSE(pages.hasTurned());
    pages.turn(1);
    CHECK(pages.hasTurned());
    pages.jumpTo(60);
    CHECK_FALSE(pages.hasTurned());
    pages.turn(1);
    CHECK(pages.hasTurned());
    // At the end there is nothing to turn to.
    pages.press(ReaderKey::End);
    pages.turn(1);
    CHECK_FALSE(pages.hasTurned());
}

TEST_CASE("the place that is remembered stays at page 12 after a look at the last page")
{
    ReaderPages pages = opened(kNarrow, 100, 11);
    pages.turn(1);
    pages.press(ReaderKey::End);
    CHECK(pages.page() == 100);
    CHECK_FALSE(pages.hasTurned());
    pages.goBack();
    CHECK(pages.page() == 12);
    CHECK(pages.hasTurned());
}

TEST_CASE("the place that is remembered returns with the member who read on elsewhere and goes back")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    pages.jumpTo(60);
    pages.turn(1);
    pages.goBack();
    CHECK(pages.page() == 12);
    CHECK(pages.hasTurned());
}

TEST_CASE("the place that is remembered does not come about by going back alone")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    pages.jumpTo(60);
    pages.goBack();
    CHECK_FALSE(pages.hasTurned());
}

TEST_CASE("the place that is remembered is kept when the other page of the pair is chosen")
{
    ReaderPages pages = opened(kWide, 100, 38);
    pages.turn(1);
    pages.jumpTo(41);
    CHECK(pages.page() == 41);
    CHECK(pages.hasTurned());
}

TEST_CASE("a page that an app opens again counts as turned to, without a way back")
{
    ReaderPages pages = opened(kNarrow, 100, 12);
    pages.turnTo(40);
    CHECK(pages.page() == 40);
    CHECK(pages.hasTurned());
    CHECK(pages.returnPage() == 0);
}

TEST_CASE("the edge of a tap is an eighth of the width that one page has, and at least 48 points")
{
    const auto at = [](const ReaderPages &pages, double x) { return pages.edgeKeyAt({.x = x, .y = 300}); };
    const ReaderPages phone = opened({.width = 380, .height = 800}, 7, 4);
    CHECK(at(phone, 47.9) == ReaderKey::Left);
    CHECK_FALSE(at(phone, 48));
    CHECK_FALSE(at(phone, 332));
    CHECK(at(phone, 332.1) == ReaderKey::Right);
    const ReaderPages single = opened(kNarrow, 7, 4);
    CHECK(at(single, 74) == ReaderKey::Left);
    CHECK_FALSE(at(single, 75));
    // Each of two pages has 700 points.
    const ReaderPages pair = opened({.width = 1400, .height = 800}, 7, 4);
    CHECK(at(pair, 87) == ReaderKey::Left);
    CHECK_FALSE(at(pair, 88));
    CHECK(at(pair, 1313) == ReaderKey::Right);
}

TEST_CASE("a tap at the edge means nothing where no page follows, unless the page itself goes on there")
{
    ReaderPages pages = opened(kNarrow);
    CHECK_FALSE(pages.edgeKeyAt({.x = 10, .y = 300}));
    CHECK(pages.edgeKeyAt({.x = 590, .y = 300}) == ReaderKey::Right);
    pages.setRightToLeft(true);
    CHECK(pages.edgeKeyAt({.x = 10, .y = 300}) == ReaderKey::Left);
    CHECK_FALSE(pages.edgeKeyAt({.x = 590, .y = 300}));
    pages.zoomInOrOut(middleOf(kNarrow));
    CHECK(pages.edgeKeyAt({.x = 590, .y = 300}) == ReaderKey::Right);
}

TEST_CASE("whoever stays at a page reads there, and the way back leads to where they read before")
{
    ReaderPages pages = opened(kNarrow, 7, 2);
    pages.jumpTo(5);
    CHECK_FALSE(pages.hasTurned());
    pages.stay();
    CHECK(pages.hasTurned());
    CHECK(pages.returnPage() == 2);
    pages.goBack();
    CHECK(pages.page() == 2);
    CHECK(pages.hasTurned());
}

TEST_CASE("the pages side by side are two from 880 points on where they have to fit")
{
    CHECK_FALSE(opened({.width = 879, .height = 800}, 7, 4).showsTwoPages());
    CHECK(opened({.width = 880, .height = 800}, 7, 4).showsTwoPages());
}

TEST_CASE("the pages side by side are as many as the member chose, whatever the width")
{
    for (const double width : {879.0, 880.0}) {
        ReaderPages pages = opened({.width = width, .height = 800}, 7, 4);
        pages.setLayout(PageLayout::Two);
        CHECK(pages.showsTwoPages());
        pages.setLayout(PageLayout::One);
        CHECK_FALSE(pages.showsTwoPages());
    }
}

TEST_CASE("the pages side by side keep the page when the choice changes")
{
    ReaderPages pages = opened(kWide, 7, 4);
    pages.jumpTo(5);
    CHECK(pages.around().shown == Spread{4, 5});
    pages.setLayout(PageLayout::One);
    CHECK(pages.around().shown == Spread{5});
}

TEST_CASE("a jump to the right page of an enlarged pair brings that page into view")
{
    ReaderPages pages = opened(kWide, 100, 40);
    pages.zoomBy(3, {});
    pages.jumpTo(41);
    CHECK_FALSE(pages.room().right);
    pages.jumpTo(40);
    CHECK_FALSE(pages.room().left);
}

TEST_CASE("from right to left the next pages stand at the left, and the first page of a pair at the right")
{
    ReaderPages pages = opened(kWide, 7, 2);
    pages.setRightToLeft(true);
    CHECK(pages.around().shown == Spread{2, 3});
    CHECK(pages.around().after == Spread{4, 5});
    CHECK(pages.leftOf({2, 3}, 2) == doctest::Approx(0.5));
    CHECK(pages.leftOf({2, 3}, 3) == 0);
    CHECK(pages.pageAt({.x = 700, .y = 400}) == 2);
    CHECK(pages.pageAt({.x = 500, .y = 400}) == 3);
    CHECK(pages.offsetOf(1) == doctest::Approx(-1216));
    CHECK(pages.offsetOf(-1) == doctest::Approx(1216));
    CHECK(pages.offsetOf(0) == 0);
    // The offset follows the finger, whichever way the pages go.
    pages.swipeBy(80);
    CHECK(pages.offsetOf(0) == doctest::Approx(80));
    CHECK(pages.offsetOf(1) == doctest::Approx(-1136));

    ReaderPages usual = opened(kWide, 7, 2);
    CHECK(usual.leftOf({2, 3}, 2) == 0);
    CHECK(usual.leftOf({2, 3}, 3) == doctest::Approx(0.5));
    CHECK(usual.offsetOf(1) == doctest::Approx(1216));
}

TEST_CASE("from right to left the left arrow and a swipe to the right turn on")
{
    ReaderPages pages = opened(kNarrow, 7, 3);
    pages.setRightToLeft(true);
    pages.press(ReaderKey::Left);
    CHECK(pages.page() == 4);
    CHECK(pages.isForward());
    pages.press(ReaderKey::Right);
    CHECK(pages.page() == 3);
    pages.press(ReaderKey::PageDown);
    CHECK(pages.page() == 4);
    pages.swipeBy(130);
    pages.releaseSwipe(0);
    CHECK(pages.page() == 5);
    pages.swipeBy(-20);
    pages.releaseSwipe(-0.5);
    CHECK(pages.page() == 4);
    pages.press(ReaderKey::Home);
    CHECK(pages.page() == 1);
    // Nothing comes before the first page.
    pages.swipeBy(-80);
    CHECK(pages.swipe() == 0);
    pages.press(ReaderKey::End);
    CHECK(pages.page() == 7);
}

TEST_CASE("from right to left an enlarged page opens at its upper right corner, and Page Down goes through its columns to the left")
{
    ReaderPages pages = opened(kNarrow);
    pages.setRightToLeft(true);
    // 1000 points wide and 2000 high.
    pages.zoomBy(2.5, {});
    pages.turn(1);
    CHECK_FALSE(pages.room().right);
    CHECK_FALSE(pages.room().up);
    pages.press(ReaderKey::PageDown);
    pages.press(ReaderKey::PageDown);
    CHECK_FALSE(pages.room().down);
    pages.press(ReaderKey::PageDown);
    CHECK(pages.page() == 2);
    CHECK_FALSE(pages.room().left);
    CHECK(pages.view().down == 0);
    pages.press(ReaderKey::PageDown);
    pages.press(ReaderKey::PageDown);
    pages.press(ReaderKey::PageDown);
    CHECK(pages.page() == 3);
    CHECK_FALSE(pages.room().right);
    // Back at the end of the page before, which is its lower left corner.
    pages.press(ReaderKey::PageUp);
    CHECK(pages.page() == 2);
    CHECK_FALSE(pages.room().left);
    CHECK_FALSE(pages.room().down);
}

TEST_CASE("another direction moves nothing across the window, and keeps the page in the middle of an enlarged pair")
{
    ReaderPages pages = opened(kWide, 7, 2);
    pages.turn(1);
    CHECK(pages.settles());
    pages.setRightToLeft(true);
    CHECK_FALSE(pages.settles());
    CHECK(pages.page() == 4);
    pages.setRightToLeft(false);

    // The middle of the left page, 4, in the middle of the stage.
    pages.zoomBy(3, {.x = 400, .y = 400});
    pages.move({.x = 200, .y = 0});
    const StagePoint before = pages.onPage(4, middleOf(kWide));
    pages.setRightToLeft(true);
    CHECK(pages.pageAt(middleOf(kWide)) == 4);
    CHECK(pages.onPage(4, middleOf(kWide)).x == doctest::Approx(before.x));

    ReaderPages one = opened(kNarrow, 7, 2);
    one.zoomBy(3, {.x = 200, .y = 300});
    const SheetPlace place = one.place({2}, 0);
    one.setRightToLeft(true);
    CHECK(one.place({2}, 0).left == doctest::Approx(place.left));
    CHECK(one.place({2}, 0).top == doctest::Approx(place.top));
}

TEST_CASE("from right to left everything is the mirror image of an issue from left to right")
{
    const PageSize wide{.width = 1600, .height = 800};
    const PageSize upright{.width = 400, .height = 800};
    const PageSize square{.width = 780, .height = 800};
    const std::vector<PageSize> sizes{upright, upright, square, upright, wide, upright, upright, square, square, upright};
    ReaderPages usual(10, sizes, 1);
    ReaderPages mirrored(10, sizes, 1);
    mirrored.setRightToLeft(true);
    StageSize stage = kNarrow;
    const auto both = [&](auto &&change) {
        change(usual, 1.0);
        change(mirrored, -1.0);
    };
    const auto across = [&stage](double x, double side) { return side > 0 ? x : stage.width - x; };
    both([&](ReaderPages &pages, double) { pages.resize(stage); });

    std::mt19937 random(7);
    const auto below = [&random](unsigned most) { return static_cast<int>(random() % most); };
    for (int step = 0; step < 2000; ++step) {
        const double x = below(static_cast<unsigned>(stage.width));
        const double y = below(static_cast<unsigned>(stage.height));
        const double by = below(600) - 300;
        const int page = below(10) + 1;
        const int kind = below(16);
        both([&](ReaderPages &pages, double side) {
            const bool isUsual = side > 0;
            switch (kind) {
            case 0: return pages.press(isUsual ? ReaderKey::Right : ReaderKey::Left);
            case 1: return pages.press(isUsual ? ReaderKey::Left : ReaderKey::Right);
            case 2: return pages.press(ReaderKey::Down);
            case 3: return pages.press(ReaderKey::Up);
            case 4: return pages.press(ReaderKey::PageDown);
            case 5: return pages.press(ReaderKey::PageUp);
            case 6: return pages.press(ReaderKey::ZoomIn);
            case 7: return pages.press(ReaderKey::ZoomOut);
            case 8: return pages.zoomInOrOut({.x = across(x, side), .y = y});
            case 9: return pages.move({.x = by * side, .y = by});
            case 10:
                pages.swipeBy(by * side);
                return pages.releaseSwipe(0);
            case 11: return pages.turn(by > 0 ? 1 : -1);
            case 12: return pages.jumpTo(page);
            case 13: return pages.resize(stage = step % 2 == 0 ? kNarrow : kWide);
            case 14: return pages.setFit(by > 0 ? PageFit::Width : PageFit::Page);
            default: return pages.shiftPairs();
            }
        });
        INFO("step " << step << ", change " << kind);
        REQUIRE(mirrored.page() == usual.page());
        REQUIRE(mirrored.around().shown == usual.around().shown);
        REQUIRE(mirrored.settles() == usual.settles());
        REQUIRE(mirrored.offsetOf(1) == doctest::Approx(-usual.offsetOf(1)));
        for (const int side : {-1, 0, 1}) {
            const ReaderPages::Around around = usual.around();
            const Spread &spread = side < 0 ? around.before : side > 0 ? around.after : around.shown;
            if (spread.empty()) continue;
            const SheetPlace here = usual.place(spread, side);
            const SheetPlace there = mirrored.place(spread, side);
            REQUIRE(there.left == doctest::Approx(stage.width - here.left - here.width));
            REQUIRE(there.top == doctest::Approx(here.top));
            for (const int one : spread) {
                REQUIRE(mirrored.leftOf(spread, one) == doctest::Approx(1 - usual.leftOf(spread, one) - usual.shareOf(spread, one)));
            }
        }
    }
}

TEST_CASE("the keys have names")
{
    CHECK(readerKeyOf("pageDown") == ReaderKey::PageDown);
    CHECK(readerKeyOf("zoomReset") == ReaderKey::ZoomReset);
    CHECK_FALSE(readerKeyOf("Enter"));
}

TEST_CASE("the way back is forgotten with the fifth turn after a jump")
{
    ReaderPages pages = opened(kNarrow, 40);
    pages.jumpTo(20);
    for (int turn = 1; turn <= 4; ++turn) pages.turn(1);
    CHECK(pages.returnPage() == 1);
    pages.turn(-1);
    CHECK(pages.returnPage() == 0);
    pages.goBack();
    CHECK(pages.page() == 23);

    // Another jump begins the count anew, and so does the way back.
    pages.jumpTo(30);
    for (int turn = 1; turn <= 4; ++turn) pages.turn(1);
    pages.jumpTo(10);
    for (int turn = 1; turn <= 4; ++turn) pages.turn(1);
    CHECK(pages.returnPage() == 34);
    pages.goBack();
    for (int turn = 1; turn <= 4; ++turn) pages.turn(1);
    CHECK(pages.returnPage() == 23);
}

TEST_CASE("all steps through finds are one jump, until somebody reads on")
{
    ReaderPages pages = opened(kNarrow, 40, 5);
    CHECK_FALSE(pages.isStepping());
    pages.goToFind(9);
    pages.goToFind(20);
    pages.goToFind(31);
    CHECK(pages.isStepping());
    CHECK(pages.returnPage() == 5);
    pages.turn(1);
    CHECK_FALSE(pages.isStepping());
    pages.goToFind(36);
    CHECK(pages.returnPage() == 32);
    pages.goBack();
    CHECK_FALSE(pages.isStepping());
    CHECK(pages.returnPage() == 5);
}

TEST_CASE("a find on the shown page leaves no way back, and the one after it does")
{
    ReaderPages pages = opened(kNarrow, 40, 5);
    pages.goToFind(5);
    CHECK(pages.isStepping());
    CHECK(pages.returnPage() == 0);
    pages.goToFind(9);
    CHECK(pages.returnPage() == 5);
}

TEST_CASE("whoever stayed at a find only looks at the next one, and the way back replaces the place of the stay")
{
    ReaderPages pages = opened(kNarrow, 40, 5);
    pages.goToFind(9);
    pages.stay();
    CHECK(pages.hasTurned());
    pages.goToFind(20);
    CHECK_FALSE(pages.hasTurned());
    pages.goBack();
    CHECK(pages.page() == 5);
    CHECK(pages.hasTurned());
}

namespace {

/** Ten pages that are 600 wide and 1200 high in the strip of the narrow stage, with 8 points between them. */
ReaderPages scrolling(int page = 1)
{
    ReaderPages pages = opened(kNarrow, 10, page);
    pages.setLayout(PageLayout::Scroll);
    return pages;
}

} // namespace

TEST_CASE("pages that scroll open at the top of their page, also when the stage gets its size later")
{
    CHECK(scrolling(4).scroll().top == 3 * 1208);
    ReaderPages pages(10, std::vector<PageSize>(10, {.width = 400, .height = 800}), 4);
    pages.setLayout(PageLayout::Scroll);
    CHECK(pages.around().shown == Spread{4});
    pages.resize(kNarrow);
    CHECK(pages.page() == 4);
    CHECK(pages.scroll().top == 3 * 1208);
    CHECK_FALSE(pages.hasTurned());
    CHECK_FALSE(pages.showsTwoPages());
}

TEST_CASE("the page in the middle of the stage is the one that somebody reads, with its neighbours in sight")
{
    ReaderPages pages = scrolling();
    const int orders = pages.scroll().orders;
    pages.scrolledTo({.x = 0, .y = 807});
    CHECK(pages.page() == 1);
    CHECK(pages.around().shown == Spread{1, 2});
    pages.scrolledTo({.x = 0, .y = 809});
    CHECK(pages.page() == 2);
    CHECK(pages.around().shown == Spread{1, 2});
    CHECK(pages.hasTurned());
    CHECK(pages.isForward());
    // The stage has moved by itself, so it has nothing to follow.
    CHECK(pages.scroll().orders == orders);
    pages.scrolledTo({.x = 0, .y = 1208});
    CHECK(pages.around().shown == Spread{2});
    CHECK(pages.around().before == Spread{1});
    CHECK(pages.around().after == Spread{3});
}

TEST_CASE("a strip of low pages shows up to three")
{
    ReaderPages pages(10, std::vector<PageSize>(10, {.width = 800, .height = 400}), 5);
    pages.resize(kNarrow);
    pages.setLayout(PageLayout::Scroll);
    pages.scrolledTo({.x = 0, .y = 4 * 308 - 250});
    CHECK(pages.around().shown == Spread{4, 5, 6});
    CHECK(pages.pageAt({.x = 300, .y = 100}) == 4);
    CHECK(pages.placeOf(5, {.left = 0, .top = 0, .right = 10'000, .bottom = 10'000}).top == doctest::Approx(250));
}

TEST_CASE("pages that scroll are read once the end of the last one was in sight")
{
    ReaderPages pages = scrolling(9);
    pages.scrolledTo({.x = 0, .y = 9 * 1208});
    CHECK(pages.page() == 10);
    CHECK_FALSE(pages.isAtEnd());
    CHECK(pages.readPage() == 9);
    CHECK(pages.around().after == Spread{10});
    pages.scrolledTo({.x = 0, .y = 9 * 1208 + 400});
    CHECK(pages.isAtEnd());
    CHECK(pages.readPage() == 10);
    CHECK(pages.around().after.empty());
}

TEST_CASE("keys and turns go on in the strip by shares of the stage, and the stage follows")
{
    ReaderPages pages = scrolling();
    pages.press(ReaderKey::Down);
    CHECK(pages.scroll().top == 200);
    pages.press(ReaderKey::PageDown);
    CHECK(pages.scroll().top == 880);
    pages.turn(1);
    CHECK(pages.scroll().top == 1560);
    const int orders = pages.scroll().orders;
    pages.press(ReaderKey::Right);
    CHECK(pages.scroll().top == 2240);
    CHECK(pages.scroll().orders == orders + 1);
    CHECK(pages.settles());
    pages.press(ReaderKey::Left);
    pages.press(ReaderKey::PageUp);
    pages.press(ReaderKey::Up);
    CHECK(pages.scroll().top == doctest::Approx(680));
    pages.press(ReaderKey::End);
    CHECK(pages.page() == 10);
    pages.press(ReaderKey::Home);
    CHECK(pages.scroll().top == 0);
    CHECK(pages.returnPage() == 10);
    pages.press(ReaderKey::Up);
    CHECK(pages.scroll().top == 0);
}

TEST_CASE("the way back of pages that scroll is forgotten after five heights of the stage")
{
    ReaderPages pages = scrolling(2);
    pages.jumpTo(5);
    CHECK(pages.scroll().top == 4 * 1208);
    for (int height = 1; height <= 4; ++height) pages.scrolledTo({.x = 0, .y = 4 * 1208 + height * 800.0});
    // Back and forth over the same text is no reading on.
    for (int step = 0; step < 10; ++step) pages.scrolledTo({.x = 0, .y = 4 * 1208 + 3200 - step % 2 * 700.0});
    CHECK(pages.returnPage() == 2);
    pages.scrolledTo({.x = 0, .y = 4 * 1208 + 4000});
    CHECK(pages.returnPage() == 0);
}

TEST_CASE("a step to a find of pages that scroll ends with a height of the stage, and not before")
{
    ReaderPages pages = scrolling(2);
    pages.goToFind(5);
    pages.scrolledTo({.x = 0, .y = 4 * 1208 + 300});
    CHECK(pages.isStepping());
    pages.scrolledTo({.x = 0, .y = 4 * 1208 + 800});
    CHECK_FALSE(pages.isStepping());
}

TEST_CASE("pages that scroll grow around the fingers, and keep the gaps between them")
{
    ReaderPages pages = scrolling(3);
    pages.scrolledTo({.x = 0, .y = 2 * 1208 + 100});
    const StagePoint at{.x = 200, .y = 300};
    const StagePoint before = pages.onPage(3, at);
    pages.zoomBy(2, at);
    CHECK(pages.view().zoom == 2);
    CHECK(pages.strip().tops[1] == 2408);
    CHECK(pages.onPage(3, at).x == doctest::Approx(before.x));
    CHECK(pages.onPage(3, at).y == doctest::Approx(before.y));
    CHECK(pages.room().right);
    // A key moves sideways while there is room.
    pages.press(ReaderKey::Right);
    CHECK(pages.scroll().left == 350);
    pages.press(ReaderKey::ZoomReset);
    CHECK(pages.view().zoom == 1);
    CHECK(pages.scroll().left == 0);
    CHECK_FALSE(pages.room().right);
}

TEST_CASE("what stood at the upper edge stays there when the strip gets another width")
{
    ReaderPages pages = scrolling(3);
    pages.scrolledTo({.x = 0, .y = 2 * 1208 + 600});
    const double top = pages.onPage(3, {}).y;
    pages.resize({.width = 400, .height = 700});
    CHECK(pages.page() == 3);
    CHECK(pages.onPage(3, {}).y == doctest::Approx(top));
}

TEST_CASE("the choice between turning and scrolling keeps the page and ends the zoom")
{
    ReaderPages pages = opened(kNarrow, 10, 6);
    pages.zoomBy(2, middleOf(kNarrow));
    pages.setLayout(PageLayout::Scroll);
    CHECK(pages.view().zoom == 1);
    CHECK(pages.scroll().top == 5 * 1208);
    pages.scrolledTo({.x = 0, .y = 7 * 1208});
    pages.setLayout(PageLayout::One);
    CHECK(pages.around().shown == Spread{8});
    CHECK_FALSE(pages.room().any());
}

TEST_CASE("a place on a page that scrolls is brought into sight, clear of the bars")
{
    ReaderPages pages = scrolling(3);
    pages.reveal(3, {.left = 1000, .top = 9000, .right = 3000, .bottom = 9200});
    const SheetPlace place = pages.placeOf(3, {.left = 1000, .top = 9000, .right = 3000, .bottom = 9200});
    CHECK(place.top + place.height == doctest::Approx(736));
    CHECK_FALSE(pages.hasTurned());
    const int orders = pages.scroll().orders;
    pages.reveal(3, {.left = 1000, .top = 9000, .right = 3000, .bottom = 9200});
    CHECK(pages.scroll().orders == orders);
}

TEST_CASE("an end of the zoom leads back to the size that was chosen")
{
    ReaderPages pages = opened(kNarrow);
    pages.setFit(PageFit::Width);
    pages.zoomBy(2, middleOf(kNarrow));
    pages.endZoom();
    CHECK(pages.view().zoom == 1);
    CHECK(pages.place({1}, 0).width == 600);
    CHECK(pages.settles());
}

TEST_CASE("Home, End and the number of the shown page lead to its beginning in a strip")
{
    ReaderPages pages = scrolling(10);
    pages.scrolledTo({.x = 0, .y = 9 * 1208 + 300});
    pages.press(ReaderKey::End);
    CHECK(pages.scroll().top == 9 * 1208);
    pages.press(ReaderKey::Home);
    pages.scrolledTo({.x = 0, .y = 300});
    const int orders = pages.scroll().orders;
    pages.press(ReaderKey::Home);
    CHECK(pages.scroll().top == 0);
    CHECK(pages.scroll().orders == orders + 1);
    CHECK(pages.returnPage() == 10);
    pages.scrolledTo({.x = 0, .y = 4 * 1208 + 200});
    pages.jumpTo(5);
    CHECK(pages.scroll().top == 4 * 1208);
}

TEST_CASE("the heights that somebody has read on are counted from where a zoom, another size or a find has led")
{
    ReaderPages pages = scrolling(3);
    pages.goToFind(6);
    pages.scrolledTo({.x = 0, .y = 5 * 1208 + 700});
    SUBCASE("a zoom") { pages.zoomBy(1.5, middleOf(kNarrow)); }
    SUBCASE("another size") { pages.resize({.width = 500, .height = 800}); }
    SUBCASE("a place that was brought into sight") { pages.reveal(6, {.left = 0, .top = 100, .right = 1000, .bottom = 300}); }
    const double top = pages.scroll().top;
    CHECK(pages.isStepping());
    pages.scrolledTo({.x = 0, .y = top + 790});
    CHECK(pages.isStepping());
    pages.scrolledTo({.x = 0, .y = top + 800});
    CHECK_FALSE(pages.isStepping());
}

TEST_CASE("a small scroll at a find is a place, and the next find is a look again")
{
    ReaderPages pages = scrolling(2);
    pages.goToFind(5);
    CHECK(pages.isLook());
    pages.scrolledTo({.x = 0, .y = 4 * 1208 + 100});
    CHECK(pages.hasTurned());
    pages.goToFind(8);
    CHECK_FALSE(pages.hasTurned());
    CHECK(pages.isLook());
    pages.goBack();
    CHECK(pages.page() == 2);
    CHECK(pages.hasTurned());
}

TEST_CASE("the way back to a page that was only looked at is no place, also after somebody has read elsewhere")
{
    ReaderPages pages = opened(kNarrow, 40, 5);
    pages.press(ReaderKey::End);
    pages.jumpTo(20);
    pages.turn(1);
    pages.goBack();
    CHECK(pages.page() == 40);
    CHECK_FALSE(pages.hasTurned());
    CHECK(pages.isLook());
    pages.goBack();
    CHECK(pages.page() == 5);
    CHECK(pages.hasTurned());
    CHECK_FALSE(pages.isLook());
}
