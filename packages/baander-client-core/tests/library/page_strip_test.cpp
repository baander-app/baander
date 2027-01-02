#include "baander/client/library/page_strip.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("the pages of a strip stand 8 points apart, as wide as the stage and 960 points at most")
{
    const std::vector<PageSize> sizes{{.width = 400, .height = 800}, {.width = 800, .height = 400}, {.width = 300, .height = 451}};
    const PageStrip narrow = pageStrip(sizes, 3, 600, 1);
    CHECK(narrow.width == 600);
    CHECK(narrow.tops == std::vector<double>{0, 1208, 1516});
    CHECK(narrow.heightOf(1) == 1200);
    CHECK(narrow.heightOf(2) == 300);
    // In whole points.
    CHECK(narrow.heightOf(3) == 902);
    CHECK(narrow.height == 2418);
    CHECK(pageStrip(sizes, 3, 1400, 1).width == 960);
    CHECK(pageStrip(sizes, 3, 1400, 2).width == 1920);
}

TEST_CASE("a height of the strip has a page, and the gap below a page belongs to it")
{
    const PageStrip strip = pageStrip({{.width = 400, .height = 800}, {.width = 400, .height = 800}}, 2, 600, 1);
    CHECK(strip.pageAt(-10) == 1);
    CHECK(strip.pageAt(1207) == 1);
    CHECK(strip.pageAt(1208) == 2);
    CHECK(strip.pageAt(9000) == 2);
}
