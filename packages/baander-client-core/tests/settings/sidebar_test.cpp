#include "baander/client/settings/sidebar.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <string>
#include <vector>

using namespace baander::client;

TEST_CASE("a sidebar without sections is the default one of its medium")
{
    CHECK(defaultSidebar("music").at(1)["items"].at(0)["config"]["route"] == Json("/music/albums"));
    CHECK(defaultSidebar("ebooks") == *Json::parse(R"([
        {"id": "ebooks-quick-jump", "label": "Quick Jump", "type": "navigation", "items": [
            {"id": "ebooks-home", "type": "page_link", "label": "Home", "icon": "home", "config": {"route": "/reading"}}]},
        {"id": "ebooks-library", "label": "Library", "type": "navigation", "items": [
            {"id": "ebooks-publications", "type": "page_link", "label": "All Titles", "icon": "layout-grid", "config": {"route": "/reading/publications"}},
            {"id": "ebooks-books", "type": "page_link", "label": "Books", "icon": "book", "config": {"route": "/reading/books"}},
            {"id": "ebooks-bookmarks", "type": "page_link", "label": "Bookmarks", "icon": "bookmark", "config": {"route": "/reading/bookmarks"}}]},
        {"id": "ebooks-yours", "label": "Yours", "type": "navigation", "items": [
            {"id": "ebooks-parties", "type": "page_link", "label": "Party rooms", "icon": "users", "config": {"route": "/party/rooms"}},
            {"id": "ebooks-downloads", "type": "page_link", "label": "Downloads", "icon": "download", "config": {"route": "/downloads"}}]}])"));
    const Json audiobooks = defaultSidebar("audiobooks").at(1);
    CHECK(audiobooks == *Json::parse(R"({"id": "audiobooks-library", "label": "Library", "type": "navigation", "items": [
        {"id": "audiobooks-books", "type": "page_link", "label": "All Audiobooks", "icon": "layout-grid", "config": {"route": "/audiobooks/books"}},
        {"id": "audiobooks-authors", "type": "page_link", "label": "Authors", "icon": "user-round", "config": {"route": "/audiobooks/authors"}},
        {"id": "audiobooks-series", "type": "page_link", "label": "Series", "icon": "layers", "config": {"route": "/audiobooks/series"}}]})"));
    CHECK(defaultSidebar("podcasts").at(1)["items"] == *Json::parse(R"([
        {"id": "podcasts-shows", "type": "page_link", "label": "All Shows", "icon": "layout-grid", "config": {"route": "/podcasts/shows"}}])"));
    CHECK(defaultSidebar("tv").at(1)["items"].at(0)["config"]["route"] == Json("/tv/shows"));
    CHECK(defaultSidebar("radio") == defaultSidebar("music"));

    CHECK(sidebarOf(Json(), "tv") == defaultSidebar("tv"));
    CHECK(sidebarOf(Json::object({{"sections", Json::array()}}), "tv") == defaultSidebar("tv"));
    const Json own = Json::array({Json::object({{"id", "mine"}})});
    CHECK(sidebarOf(Json::object({{"sections", own}}), "tv") == own);
}

TEST_CASE("every medium ends with the member's own places")
{
    for (const char *medium : {"music", "movies", "tv", "podcasts", "audiobooks", "concerts", "ebooks"}) {
        const Json sections = defaultSidebar(medium);
        const Json &last = sections.at(sections.size() - 1);
        CHECK(last["id"] == Json(std::string(medium) + "-yours"));
        CHECK(last["items"].size() == 2);
    }
}

TEST_CASE("no two entries of a medium have the same icon")
{
    for (const char *medium : {"music", "movies", "tv", "podcasts", "audiobooks", "concerts", "ebooks"}) {
        const Json sections = defaultSidebar(medium);
        std::vector<std::string> icons;
        for (const Json &section : sections.items()) {
            for (const Json &item : section["items"].items()) icons.push_back(item["icon"].string());
        }
        std::ranges::sort(icons);
        CHECK_MESSAGE(std::ranges::adjacent_find(icons) == icons.end(), medium);
    }
}

TEST_CASE("a guest gets the invitations in the place of the rooms")
{
    const Json sections = defaultSidebar("movies");
    CHECK(shownSidebar(sections, false, Json()) == sections);

    const Json shown = shownSidebar(sections, true, Json());
    const Json &yours = shown.at(shown.size() - 1);
    CHECK(yours["items"].at(0)["label"] == Json("Party invitations"));
    CHECK(yours["items"].at(0)["config"]["route"] == Json("/party/invitations"));
    CHECK(yours["items"].at(1) == sections.at(sections.size() - 1)["items"].at(1));
    CHECK(shown.at(0) == sections.at(0));
}

TEST_CASE("the TV libraries stand before the member's own places")
{
    const Json libraries = *Json::parse(R"([{"publicId": "a/b", "name": "Anime"}])");
    const Json shown = shownSidebar(defaultSidebar("tv"), false, libraries);
    REQUIRE(shown.size() == 4);
    CHECK(shown.at(2) == *Json::parse(R"({"id": "tv-member-libraries", "label": "TV libraries", "type": "navigation", "items": [
        {"id": "a/b", "type": "page_link", "label": "Anime", "icon": "folder", "config": {"route": "/tv/shows?library=a%2Fb", "library": "a/b"}}]})"));
    CHECK(shown.at(3)["id"] == Json("tv-yours"));

    // A saved sidebar has the sections that its account gave it.
    const Json own = Json::array({Json::object({{"id", "mine"}, {"items", Json::array()}})});
    CHECK(shownSidebar(own, false, libraries).at(1)["id"] == Json("tv-member-libraries"));
}

TEST_CASE("the pinned links are the settings, and the administration for those who may enter it")
{
    CHECK(pinnedLinks(false) == *Json::parse(R"([{"key": "settings", "label": "Settings", "icon": "settings", "route": "/settings"}])"));
    CHECK(pinnedLinks(true).size() == 2);
    CHECK(pinnedLinks(true).at(1) == *Json::parse(R"({"key": "admin", "label": "Admin", "icon": "admin", "route": "/admin"})"));
}

TEST_CASE("podcasts are offered beside a library of them")
{
    const auto library = [](const char *type) { return Json::object({{"type", type}}); };
    CHECK(offeredMediaTypes(Json::array({library("music"), library("publication")})) == Json::array({"music", "movies", "tv", "ebooks"}));
    CHECK(offeredMediaTypes(Json::array({library("podcast"), library("podcast")})) == Json::array({"music", "movies", "tv", "podcasts"}));
}

TEST_CASE("audiobooks are offered beside a library of them only")
{
    const auto library = [](const char *type) { return Json::object({{"type", type}}); };
    CHECK(offeredMediaTypes(Json::array({library("publication"), library("audiobook"), library("podcast")}))
          == Json::array({"music", "movies", "tv", "podcasts", "audiobooks", "ebooks"}));
    CHECK(offeredMediaTypes(Json::array({library("music")})) == Json::array({"music", "movies", "tv"}));
}

TEST_CASE("Reading is offered beside a library of magazines and newspapers only")
{
    const auto library = [](const char *type) { return Json::object({{"type", type}}); };
    CHECK(offeredMediaTypes(Json::array({library("publication"), library("podcast")})) == Json::array({"music", "movies", "tv", "podcasts", "ebooks"}));
    CHECK(offeredMediaTypes(Json::array({library("music")})) == Json::array({"music", "movies", "tv"}));
    CHECK(filledMediaTypes(Json::array({library("publication")})) == Json::array({"ebooks"}));
    CHECK(offeredMediaTypes(Json::array({library("book")})) == Json::array({"music", "movies", "tv", "ebooks"}));
    CHECK(filledMediaTypes(Json::array({library("book"), library("publication")})) == Json::array({"ebooks"}));
}

TEST_CASE("the filled media types are the offered ones with a library")
{
    const auto library = [](const char *type) { return Json::object({{"type", type}}); };
    CHECK(filledMediaTypes(Json::array({library("music"), library("audiobook")})) == Json::array({"music", "audiobooks"}));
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

TEST_CASE("what there is to read follows the libraries, and is issues without any")
{
    const auto library = [](const char *type) { return Json::object({{"type", type}}); };
    const auto kinds = [](bool issues, bool books) { return Json::object({{"issues", issues}, {"books", books}}); };
    CHECK(readingKinds({}) == kinds(true, false));
    CHECK(readingKinds(Json::array({library("publication")})) == kinds(true, false));
    CHECK(readingKinds(Json::array({library("book")})) == kinds(false, true));
    CHECK(readingKinds(Json::array({library("book"), library("publication")})) == kinds(true, true));
}

TEST_CASE("an open issue belongs to the list of all titles, and every other page stands for itself")
{
    CHECK(sidebarPlace("/reading/issues/winter") == "/reading/publications/winter");
    for (const char *path : {"/reading", "/reading/publications/harbour", "/reading/books/fyr/read", "/reading/issues", "/music/albums"}) CHECK(sidebarPlace(path) == path);
}
