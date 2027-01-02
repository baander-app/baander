#include "baander/client/library/pointer_way.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

constexpr StageSize kArea{.width = 1200, .height = 800};

} // namespace

TEST_CASE("a pointer asks for the controls after 40 points within a second")
{
    PointerWay way;
    CHECK_FALSE(way.move({.x = 600, .y = 400}, kArea, milliseconds(0)));
    CHECK_FALSE(way.move({.x = 620, .y = 400}, kArea, milliseconds(100)));
    CHECK(way.move({.x = 600, .y = 400}, kArea, milliseconds(200)));
    // The way begins anew.
    CHECK_FALSE(way.move({.x = 630, .y = 400}, kArea, milliseconds(300)));
}

TEST_CASE("a hand that rests on the mouse does not ask for them")
{
    PointerWay way;
    for (int step = 0; step < 40; ++step) CHECK_FALSE(way.move({.x = 600.0 + step % 2 * 9, .y = 400}, kArea, milliseconds(step * 300)));
}

TEST_CASE("near the upper and the lower edge any movement does, but not a pointer that stands still")
{
    PointerWay way;
    CHECK_FALSE(way.move({.x = 600, .y = 90}, kArea, milliseconds(0)));
    CHECK_FALSE(way.move({.x = 600, .y = 90}, kArea, milliseconds(50)));
    CHECK(way.move({.x = 600, .y = 91}, kArea, milliseconds(100)));
    way.leave();
    CHECK_FALSE(way.move({.x = 600, .y = 790}, kArea, milliseconds(200)));
    CHECK(way.move({.x = 601, .y = 790}, kArea, milliseconds(300)));
}

TEST_CASE("a pointer is near a corner within 96 points of it, and near the nearer one of two")
{
    const std::vector<PageCorner> corners{{.page = 22, .at = {.x = 100, .y = 48}}, {.page = 23, .at = {.x = 1100, .y = 48}}};
    CHECK(cornerNear({.x = 1100, .y = 138}, corners) == 23);
    CHECK_FALSE(cornerNear({.x = 1100, .y = 158}, corners));
    CHECK(cornerNear({.x = 1010, .y = 48}, corners) == 23);
    CHECK_FALSE(cornerNear({.x = 1020, .y = 128}, corners));
    CHECK(cornerNear({.x = 180, .y = 90}, corners) == 22);
    CHECK_FALSE(cornerNear({.x = 600, .y = 48}, corners));
    CHECK_FALSE(cornerNear({.x = 600, .y = 48}, {}));
    CHECK(cornerNear({.x = 70, .y = 0}, {{.page = 1, .at = {}}, {.page = 2, .at = {.x = 100, .y = 0}}}) == 2);
}

TEST_CASE("the button for the turn belongs to the outer eighth of its side")
{
    CHECK(sideNear({.x = 149, .y = 400}, kArea) == PageSide::Left);
    CHECK_FALSE(sideNear({.x = 150, .y = 400}, kArea));
    CHECK_FALSE(sideNear({.x = 1050, .y = 400}, kArea));
    CHECK(sideNear({.x = 1051, .y = 400}, kArea) == PageSide::Right);
}
