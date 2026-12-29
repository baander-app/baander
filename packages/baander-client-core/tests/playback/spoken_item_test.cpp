#include "baander/client/playback/spoken_item.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

namespace {

using Place = SpokenItem::Place;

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

TEST_CASE("an item is read from the server's answer")
{
    CHECK(spokenItemPath("book-1") == "/api/spoken-items/book-1");
    const auto item = spokenItemFrom(*Json::parse(R"({"data": {"publicId": "book-1", "title": "The Lighthouse Keeper", "byline": "Ada Winter",
        "coverUrl": "/api/images/cover-1/file", "duration": 1530.75,
        "files": [{"publicId": "part-1", "start": 0, "duration": 600.25}, {"publicId": "part-2", "start": 600.25, "duration": 930.5}],
        "chapters": [{"title": "The Storm", "start": 0, "end": 700}, {"title": null, "start": 700, "end": 1530.75}]}})"));
    CHECK(item == SpokenItem{
        .publicId = "book-1", .title = "The Lighthouse Keeper", .byline = "Ada Winter", .coverUrl = "/api/images/cover-1/file", .duration = 1530.75,
        .files = {{.publicId = "part-1", .start = 0, .duration = 600.25}, {.publicId = "part-2", .start = 600.25, .duration = 930.5}},
        .chapters = {{.title = "The Storm", .start = 0, .end = 700}, {.title = {}, .start = 700, .end = 1530.75}}});

    CHECK_FALSE(spokenItemFrom(Json()));
    CHECK_FALSE(spokenItemFrom(*Json::parse(R"({"data": {"publicId": "book-1", "title": "Empty", "files": [], "chapters": []}})")));
}
