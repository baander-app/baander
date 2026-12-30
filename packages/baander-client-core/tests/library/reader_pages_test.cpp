#include "baander/client/library/reader_pages.h"

#include <doctest/doctest.h>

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

TEST_CASE("the pages side by side are two from 900 points on where they have to fit")
{
    CHECK_FALSE(opened({.width = 899, .height = 800}, 7, 4).showsTwoPages());
    CHECK(opened({.width = 900, .height = 800}, 7, 4).showsTwoPages());
}

TEST_CASE("the pages side by side are as many as the member chose, whatever the width")
{
    for (const double width : {899.0, 900.0}) {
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

TEST_CASE("the keys have names")
{
    CHECK(readerKeyOf("pageDown") == ReaderKey::PageDown);
    CHECK(readerKeyOf("zoomReset") == ReaderKey::ZoomReset);
    CHECK_FALSE(readerKeyOf("Enter"));
}
