#include "baander/client/settings/appearance.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("the theme follows the system until a light mood or another choice says otherwise")
{
    CHECK(followsSystemTheme(std::nullopt, ""));
    CHECK(followsSystemTheme(std::nullopt, "dark"));
    CHECK_FALSE(followsSystemTheme(std::nullopt, "warm"));
    CHECK(followsSystemTheme(true, "warm"));
    CHECK_FALSE(followsSystemTheme(false, "dark"));
}

TEST_CASE("the shown mood is the account's, or the one that suits the system")
{
    CHECK(shownMood(false, "warm", false) == "warm");
    CHECK(shownMood(false, "dark", true) == "dark");
    CHECK(shownMood(false, "", true) == "dark");
    CHECK(shownMood(true, "warm", false) == "dark");
    CHECK(shownMood(true, "warm", true) == "warm");
    CHECK(shownMood(true, "dark", true) == "balanced");
    CHECK(shownMood(true, "", true) == "balanced");
    CHECK(shownMood(true, "", false) == "dark");
}
