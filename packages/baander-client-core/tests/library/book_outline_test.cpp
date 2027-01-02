#include "baander/client/library/book_outline.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

/** 100 characters and 1900, a note of 500 that only a link leads to, and 2000. */
Json book(const char *language = "da")
{
    return *Json::parse(R"({"language": ")" + std::string(language) + R"(", "sections": [
        {"length": 100, "linear": true, "size": null}, {"length": 1900, "linear": true, "size": null},
        {"length": 500, "linear": false, "size": null}, {"length": 2000, "linear": true, "size": null}],
        "chapters": [
        {"title": "Nordvejen", "depth": 0, "place": {"section": 2, "character": 0}},
        {"title": "Huset", "depth": 1, "place": {"section": 2, "character": 0}},
        {"title": "Del to", "depth": 0, "place": null},
        {"title": "Broen", "depth": 0, "place": {"section": 4, "character": 1000}},
        {"title": "Havnen", "depth": 0, "place": {"section": 4, "character": 0}}]})");
}

} // namespace

TEST_CASE("a share counts what one reads through")
{
    const BookOutline outline(book());
    CHECK(outline.shareOf({1, 0}) == doctest::Approx(0));
    CHECK(outline.shareOf({2, 900}) == doctest::Approx(0.25));
    // A place in a note is one between the sections around it, however far it reaches.
    CHECK(outline.shareOf({3, 400}) == doctest::Approx(0.5));
    CHECK(outline.shareOf({4, 2000}) == doctest::Approx(1));
    CHECK(outline.shareOf({4, 9000}) == doctest::Approx(1));
    CHECK(BookOutline().shareOf({1, 5}) == doctest::Approx(0));
}

TEST_CASE("the slider finds the place under a share, and never a note")
{
    const BookOutline outline(book());
    CHECK(outline.placeAt(0) == BookPlace{1, 0});
    CHECK(outline.placeAt(0.25) == BookPlace{2, 900});
    CHECK(outline.placeAt(0.5) == BookPlace{4, 0});
    CHECK(outline.placeAt(1) == BookPlace{4, 1999});
    CHECK(outline.placeAt(7) == BookPlace{4, 1999});
}

TEST_CASE("a place lies in the innermost chapter, whatever the order of the contents")
{
    const BookOutline outline(book());
    CHECK_FALSE(outline.chapterAt({1, 50}));
    CHECK(outline.chapterTitle({2, 0}) == "Huset");
    CHECK(outline.chapterTitle({4, 999}) == "Havnen");
    CHECK(outline.chapterTitle({4, 1000}) == "Broen");
    CHECK(outline.nameOf({1, 50}) == "1\u00a0%");
    CHECK(outline.nameOf({4, 1000}) == "Broen, 75\u00a0%");
}

TEST_CASE("only the end of a book is all of it")
{
    CHECK(percentText(0.29) == "29\u00a0%");
    CHECK(percentText(0.9999) == "99\u00a0%");
    CHECK(percentText(1) == "100\u00a0%");
}

TEST_CASE("the time that is left ends with the next chapter")
{
    const BookOutline outline(book());
    // 1900 letters, then 1400.
    CHECK(outline.timeLeftText(1, {2, 0}) == "1 minute left in this chapter");
    CHECK(outline.timeLeftText(1, {2, 501}) == "Less than a minute left in this chapter");
    CHECK(outline.timeLeftText(1, {2, 1900}).empty());
    CHECK(outline.timeLeftText(std::nullopt, {1, 0}).empty());
    // The one before it in the text, although the contents have it last.
    CHECK(outline.timeLeftText(4, {4, 0}) == "Less than a minute left in this chapter");
    CHECK(BookOutline(book("ja-JP")).timeLeftText(1, {2, 0}) == "4 minutes left in this chapter");
    CHECK(BookOutline(book("zh_Hant")).timeLeftText(4, {4, 0}) == "2 minutes left in this chapter");
    CHECK(BookOutline(book("kok")).timeLeftText(1, {2, 0}) == "1 minute left in this chapter");
}

TEST_CASE("a book of pictures alone has no words and no minutes")
{
    Json json = book();
    CHECK(BookOutline(json).hasWords());
    json.set("sections", *Json::parse(R"([{"length": 1, "linear": true, "size": null}, {"length": 4, "linear": true, "size": null}])"));
    json.set("chapters", *Json::parse(R"([{"title": "Vinter", "depth": 0, "place": {"section": 1, "character": 0}}])"));
    CHECK_FALSE(BookOutline(json).hasWords());
    CHECK(BookOutline(json).timeLeftText(0, {1, 0}).empty());
    json.member("sections").append(*Json::parse(R"({"length": 5, "linear": true, "size": null})"));
    CHECK(BookOutline(json).hasWords());
}

TEST_CASE("a book is read once all of its text has been in sight, which ends at its back matter")
{
    Json json = book();
    SUBCASE("on its last page")
    {
        CHECK_FALSE(BookOutline(json).isReadAt({4, 1999}));
        CHECK(BookOutline(json).isReadAt({4, 2000}));
        // A note has an end of its own.
        CHECK_FALSE(BookOutline(json).isReadAt({3, 500}));
        CHECK_FALSE(BookOutline().isReadAt({1, 0}));
    }
    SUBCASE("on the page before empty documents")
    {
        json.member("sections").append(*Json::parse(R"({"length": 0, "linear": true, "size": null})"));
        CHECK(BookOutline(json).isReadAt({4, 2000}));
    }
    SUBCASE("in front of its back matter")
    {
        json.set("backMatter", toJson(BookPlace{4, 1500}));
        CHECK_FALSE(BookOutline(json).isReadAt({4, 1499}));
        CHECK(BookOutline(json).isReadAt({4, 1500}));
    }
    SUBCASE("at the end of the section before its back matter")
    {
        json.member("sections").append(*Json::parse(R"({"length": 300, "linear": true, "size": null})"));
        json.set("backMatter", toJson(BookPlace{5, 0}));
        CHECK_FALSE(BookOutline(json).isReadAt({4, 1999}));
        CHECK(BookOutline(json).isReadAt({4, 2000}));
        // A section that only a link leads to can stand between them.
        json.set("backMatter", toJson(BookPlace{4, 0}));
        CHECK_FALSE(BookOutline(json).isReadAt({2, 1899}));
        CHECK(BookOutline(json).isReadAt({2, 1900}));
        CHECK_FALSE(BookOutline(json).isReadAt({3, 500}));
    }
    SUBCASE("on its last page when only a link leads to the back matter")
    {
        json.set("backMatter", toJson(BookPlace{3, 0}));
        CHECK_FALSE(BookOutline(json).isReadAt({4, 1999}));
        CHECK(BookOutline(json).isReadAt({4, 2000}));
    }
}

TEST_CASE("a place to read is one before the end of the book and outside of its notes")
{
    Json json = book();
    json.set("backMatter", toJson(BookPlace{4, 1500}));
    const BookOutline outline(json);
    CHECK(outline.isPlaceToRead({2, 0}, {2, 800}));
    CHECK_FALSE(outline.isPlaceToRead({4, 1400}, {4, 1900}));
    CHECK_FALSE(outline.isPlaceToRead({3, 0}, {3, 400}));
}

TEST_CASE("a book whose every page is laid out leaves nothing to choose about its text")
{
    Json pages = *Json::parse(R"({"sections": [{"length": 1, "linear": true, "size": [600, 800]}, {"length": 9, "linear": false, "size": null}]})");
    CHECK(BookOutline(pages).isFixed());
    CHECK_FALSE(BookOutline(book()).isFixed());
    CHECK_FALSE(BookOutline().isFixed());
}
