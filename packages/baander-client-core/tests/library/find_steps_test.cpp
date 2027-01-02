#include "baander/client/library/find_steps.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("the first step leads to what is in sight or behind it, and the next ones go on from there")
{
    CHECK(findAfter({.count = 5, .chosen = {}, .nextInSight = 2}, 1) == 2);
    CHECK(findAfter({.count = 5, .chosen = {}, .nextInSight = 2}, -1) == 1);
    CHECK(findAfter({.count = 5, .chosen = 2, .nextInSight = 0}, 1) == 3);
    CHECK(findAfter({.count = 5, .chosen = 2, .nextInSight = 4}, -1) == 1);
}

TEST_CASE("the steps go round at the ends")
{
    CHECK(findAfter({.count = 5, .chosen = 4, .nextInSight = 0}, 1) == 0);
    CHECK(findAfter({.count = 5, .chosen = 0, .nextInSight = 0}, -1) == 4);
    CHECK(findAfter({.count = 1, .chosen = 0, .nextInSight = 0}, 1) == 0);
    // All finds lie before what is in sight.
    CHECK(findAfter({.count = 5, .chosen = {}, .nextInSight = 5}, 1) == 0);
    CHECK(findAfter({.count = 5, .chosen = {}, .nextInSight = 5}, -1) == 4);
    CHECK_FALSE(findAfter({}, 1));
}

TEST_CASE("the strip says where somebody is and which ways are open")
{
    CHECK(findStrip({}, "0 pages").isNull());
    CHECK(findStrip({.count = 3, .chosen = 2, .nextInSight = 0}, "3 of 3 pages") == *Json::parse(R"({"text": "3 of 3 pages", "hasPrevious": true, "hasNext": true})"));
}
