#include "baander/client/playback/spoken_item.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <chrono>
#include <string>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Place = SpokenItem::Place;
using Span = SpokenItem::Span;

/** Forty files of a quarter of an hour and one eighth of a second, which has an exact binary form. */
SpokenItem longBook()
{
    SpokenItem book{.publicId = "book", .title = "The Lighthouse Keeper", .byline = {}, .coverUrl = {}, .files = {}, .chapters = {}};
    for (int part = 0; part < 40; ++part) {
        book.files.push_back({.publicId = "part-" + std::to_string(part + 1), .start = book.duration, .duration = 900.125});
        book.duration += 900.125;
    }
    return book;
}

} // namespace

TEST_CASE("a time in a book lies in one of its files")
{
    const SpokenItem book = longBook();
    CHECK(book.placeAt(0) == Place{.file = 0, .offset = 0});
    CHECK(book.placeAt(16 * 900.125 + 720) == Place{.file = 16, .offset = 720});
    for (std::size_t file = 0; file < book.files.size(); ++file) {
        // The end of a file is the beginning of the next one.
        const double start = book.files[file].start;
        CHECK(book.placeAt(start) == Place{.file = file, .offset = 0});
        CHECK(book.placeAt(start + 900) == Place{.file = file, .offset = 900});
        CHECK(book.timeAt(book.placeAt(start + 12.5)) == start + 12.5);
    }
}

TEST_CASE("a time outside a book is its beginning or its end")
{
    const SpokenItem book = longBook();
    CHECK(book.placeAt(-3) == Place{.file = 0, .offset = 0});
    CHECK(book.placeAt(book.duration) == Place{.file = 39, .offset = 900.125});
    CHECK(book.placeAt(book.duration + 60) == Place{.file = 39, .offset = 900.125});
}

TEST_CASE("every time in a book lies in one of its chapters")
{
    SpokenItem book = longBook();
    // The first chapter begins after a dedication, and between two others nothing is named.
    book.chapters = {{.title = "The Storm", .start = 20, .end = 700}, {.title = {}, .start = 710, .end = 1500}, {.title = "Calm", .start = 1500, .end = 1600}};
    CHECK(book.chapterAt(0) == Span{.index = 0, .name = "The Storm", .start = 0, .end = 710});
    CHECK(book.chapterAt(705).index == 0);
    CHECK(book.chapterAt(710) == Span{.index = 1, .name = "Chapter 2", .start = 710, .end = 1500});
    CHECK(book.chapterAt(book.duration) == Span{.index = 2, .name = "Calm", .start = 1500, .end = book.duration});
    CHECK(book.chapterAt(-1).index == 0);

    book.chapters.clear();
    CHECK(book.chapterAt(1000) == Span{.index = 0, .name = {}, .start = 0, .end = book.duration});
    CHECK(book.previousChapter(1000) == 0);
    CHECK_FALSE(book.nextChapter(1000));
}

TEST_CASE("the way back restarts a chapter that has played for more than three seconds")
{
    SpokenItem book = longBook();
    book.chapters = {{.title = "One", .start = 0, .end = 100}, {.title = "Two", .start = 100, .end = 200}, {.title = "Three", .start = 200, .end = 300}};
    CHECK(book.previousChapter(203.5) == 200);
    CHECK(book.previousChapter(203) == 100);
    CHECK(book.previousChapter(1) == 0);
    CHECK(book.nextChapter(0) == 100);
    CHECK(book.nextChapter(199.9) == 200);
    CHECK_FALSE(book.nextChapter(200));
}

TEST_CASE("play goes back further after a longer pause")
{
    CHECK(timeAfterPause(100, 59s) == 100);
    CHECK(timeAfterPause(100, 1min) == 97);
    CHECK(timeAfterPause(100, 1h) == 90);
    CHECK(timeAfterPause(100, 24h) == 80);
    CHECK(timeAfterPause(5, 24h) == 0);
    // The clock of this device may be behind the one of the device that reported.
    CHECK(timeAfterPause(100, -5min) == 100);
}

TEST_CASE("speeds have steps of a twentieth")
{
    CHECK(speechSpeed(1.26) == 1.25);
    CHECK(speechSpeed(0.95 + 0.05) == 1);
    CHECK(speechSpeed(0.1) == 0.5);
    CHECK(speechSpeed(7) == 3);
}

TEST_CASE("an item is read from the server's answer")
{
    CHECK(spokenItemPath("book-1") == "/api/spoken-items/book-1");
    const auto item = spokenItemFrom(*Json::parse(R"({"data": {"publicId": "book-1", "title": "The Lighthouse Keeper", "byline": "Ellen Winther",
        "coverUrl": "/api/images/cover-1/file", "duration": 1530.75,
        "files": [{"publicId": "part-1", "start": 0, "duration": 600.25}, {"publicId": "part-2", "start": 600.25, "duration": 930.5}],
        "chapters": [{"title": "The Storm", "start": 0, "end": 700}, {"title": null, "start": 700, "end": 1530.75}]}})"));
    CHECK(item == SpokenItem{
        .publicId = "book-1", .title = "The Lighthouse Keeper", .byline = "Ellen Winther", .coverUrl = "/api/images/cover-1/file", .duration = 1530.75,
        .files = {{.publicId = "part-1", .start = 0, .duration = 600.25}, {.publicId = "part-2", .start = 600.25, .duration = 930.5}},
        .chapters = {{.title = "The Storm", .start = 0, .end = 700}, {.title = {}, .start = 700, .end = 1530.75}}});

    CHECK_FALSE(spokenItemFrom(Json()));
    CHECK_FALSE(spokenItemFrom(*Json::parse(R"({"data": {"publicId": "book-1", "title": "Empty", "files": [], "chapters": []}})")));
}
