#include "baander/client/live/families.h"

#include <doctest/doctest.h>

using namespace baander::client;

using Names = std::vector<std::string>;

TEST_CASE("A family reaches the families that depend on it, in the protocol's order")
{
    CHECK(withDependents({"playlists"}) == Names{"playlists"});
    CHECK(withDependents({"activity"}) == Names{"activity", "recommendations"});
    CHECK(withDependents({"marks"}) == Names{"marks"});
    CHECK(withDependents({"admin-alerts"}) == Names{"notifications", "admin-alerts"});
    CHECK(withDependents({"catalog"}) == Names{"catalog", "activity", "marks", "playlists", "libraries", "lyrics", "recommendations"});
    // Through the libraries to what depends on the catalog, although the two depend on each other.
    CHECK(withDependents({"admin-users"})
          == Names{"catalog", "activity", "marks", "playlists", "libraries", "account", "lyrics", "recommendations", "admin-users"});
    CHECK(withDependents({"account"}) == withDependents({"admin-users"}));
    CHECK(withDependents({"libraries"}) == withDependents({"catalog"}));
    CHECK(withDependents({"notifications"}) == withDependents({"admin-alerts"}));
    CHECK(withDependents({"radio", "devices", "radio"}) == Names{"devices", "radio"});
    CHECK(withDependents({}).empty());
}

TEST_CASE("A name outside the protocol is no family")
{
    CHECK(isLiveFamily("deployment-definitions"));
    CHECK_FALSE(isLiveFamily("albums"));
    CHECK_FALSE(isLiveFamily(""));
    CHECK(withDependents({"albums"}).empty());
}
