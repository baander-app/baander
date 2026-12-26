#include "baander/client/settings/sidebar.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("a sidebar without sections is the default one of its medium")
{
    CHECK(defaultSidebar("music").at(1)["items"].at(0)["config"]["route"] == Json("/music/albums"));
    CHECK(defaultSidebar("ebooks") == *Json::parse(R"([{"id": "ebooks-quick-jump", "label": "Quick Jump", "type": "navigation", "items": [
        {"id": "ebooks-home", "type": "page_link", "label": "Home", "icon": "home", "config": {"route": "/ebooks"}}]}])"));
    CHECK(defaultSidebar("tv").at(1)["items"].at(0)["config"]["route"] == Json("/tv/shows"));
    CHECK(defaultSidebar("radio") == defaultSidebar("music"));

    CHECK(sidebarOf(Json(), "tv") == defaultSidebar("tv"));
    CHECK(sidebarOf(Json::object({{"sections", Json::array()}}), "tv") == defaultSidebar("tv"));
    const Json own = Json::array({Json::object({{"id", "mine"}})});
    CHECK(sidebarOf(Json::object({{"sections", own}}), "tv") == own);
}

TEST_CASE("podcasts are offered beside a library of them")
{
    const auto library = [](const char *type) { return Json::object({{"type", type}}); };
    CHECK(offeredMediaTypes(Json::array({library("music"), library("audiobook")})) == Json::array({"music", "movies", "tv"}));
    CHECK(offeredMediaTypes(Json::array({library("podcast"), library("podcast")})) == Json::array({"music", "movies", "tv", "podcasts"}));
}

TEST_CASE("the filled media types are the offered ones with a library")
{
    const auto library = [](const char *type) { return Json::object({{"type", type}}); };
    CHECK(filledMediaTypes(Json::array({library("music"), library("audiobook")})) == Json::array({"music"}));
    CHECK(filledMediaTypes(Json::array({library("podcast"), library("tv_show"), library("movie"), library("tv_show")}))
          == Json::array({"movies", "tv", "podcasts"}));
    CHECK(filledMediaTypes(Json::array()) == Json::array());
}

TEST_CASE("a new item is a link or opens a tab of the panel")
{
    const Json sections = defaultSidebar("tv");
    const auto linked = withSidebarItem(sections, "tv-library", Json::object({{"label", " Comedy "}, {"route", "/tv/comedy "}, {"icon", "tag"}}), "a1");
    REQUIRE(linked);
    CHECK(linked->at(1)["items"].at(1) == *Json::parse(R"({"id": "page_link-custom-a1", "type": "page_link", "label": "Comedy", "icon": "tag", "config": {"route": "/tv/comedy"}})"));
    CHECK(linked->at(0) == sections.at(0));

    const auto opened = withSidebarItem(sections, "", Json::object({{"label", "Queue"}, {"type", "panel_action"}}), "a2");
    REQUIRE(opened);
    CHECK(opened->at(0)["items"].at(2)["config"] == Json::object({{"tab", "queue"}}));
}

TEST_CASE("a new item without a label, a route or a place is refused")
{
    const Json sections = defaultSidebar("tv");
    CHECK(withSidebarItem(sections, "", Json::object({{"label", " "}}), "a").error().message == "Enter a label for the new sidebar item.");
    CHECK(withSidebarItem(sections, "", Json::object({{"label", "Comedy"}, {"route", ""}}), "a").error().message == "Enter a route for the new sidebar item.");
    const Json item = Json::object({{"label", "Comedy"}, {"route", "/tv/comedy"}});
    CHECK(withSidebarItem(sections, "gone", item, "a").error().message == "The sidebar has no section to add the item to.");
    CHECK(withSidebarItem(Json::array(), "", item, "a").error().message == "The sidebar has no section to add the item to.");
}
