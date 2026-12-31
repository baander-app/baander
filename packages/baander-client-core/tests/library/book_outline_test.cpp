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

TEST_CASE("a book whose every page is laid out leaves nothing to choose about its text")
{
    Json pages = *Json::parse(R"({"sections": [{"length": 1, "linear": true, "size": [600, 800]}, {"length": 9, "linear": false, "size": null}]})");
    CHECK(BookOutline(pages).isFixed());
    CHECK_FALSE(BookOutline(book()).isFixed());
    CHECK_FALSE(BookOutline().isFixed());
}
