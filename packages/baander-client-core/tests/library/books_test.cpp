#include "baander/client/library/books.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json described(const char *members)
{
    Json book = merged(*Json::parse(R"({"publicId": "fyr", "title": "Fyrmesteren", "authors": ["Ghita Nørby", "Ove Sprogøe"], "series": "Havnen",
        "seriesNumber": "2.5", "year": 2019, "publisher": "Strandforlaget", "state": "readable", "loved": false,
        "reading": {"progress": null, "readAt": null}})"), *Json::parse(members));
    describeBook(book);
    return book;
}

} // namespace

TEST_CASE("a book says who wrote it, where it belongs and how far the member is")
{
    const Json book = described(R"({"reading": {"progress": 0.3412, "readAt": null}})");
    CHECK(book["fullName"] == Json("Fyrmesteren by Ghita Nørby, Ove Sprogøe"));
    CHECK(book["seriesText"] == Json("Havnen, book 2.5"));
    CHECK(book["numberText"] == Json("Book 2.5"));
    CHECK(book["progressText"] == Json("34\u00a0% read"));
    CHECK(book["factsText"] == Json("2019 · Strandforlaget · 34\u00a0% read"));
    CHECK(book["openText"] == Json("Continue"));
    CHECK(book["fileName"] == Json("Ghita Nørby - Fyrmesteren.epub"));
    CHECK(book["readMarks"] == *Json::parse(R"([{"label": "Mark as read", "read": true}, {"label": "Mark as not started", "read": false}])"));
}

TEST_CASE("a book that was not begun or is read has no progress")
{
    const Json fresh = described(R"({"authors": [], "series": null, "seriesNumber": null})");
    CHECK(fresh["fullName"] == Json("Fyrmesteren"));
    CHECK(fresh["seriesText"] == Json(""));
    CHECK(fresh["openText"] == Json("Read"));
    CHECK(fresh["stateText"] == Json(""));
    CHECK(fresh["readMarks"].size() == 1);
    CHECK(fresh["fileName"] == Json("Fyrmesteren.epub"));

    const Json read = described(R"({"reading": {"progress": null, "readAt": "2026-12-31T12:00:00Z"}})");
    CHECK(read["isRead"] == Json(true));
    CHECK(read["stateText"] == Json("Read"));
    CHECK(read["openText"] == Json("Read again"));
    CHECK(read["readMarks"].at(0)["label"] == Json("Mark as unread"));

    const Json again = described(R"({"reading": {"progress": 0.25, "readAt": "2026-12-01T12:00:00Z"}})");
    CHECK(again["isRead"] == Json(true));
    CHECK(again["openText"] == Json("Continue"));
    CHECK(again["stateText"] == Json("25\u00a0% read"));
    CHECK(again["readMarks"].size() == 2);
    CHECK(again["readMarks"].at(1)["label"] == Json("Mark as unread"));
}

TEST_CASE("a book that cannot be opened says why and offers nothing")
{
    const Json book = described(R"({"state": "protected"})");
    CHECK(book["problemText"] == Json("Protected against copying"));
    CHECK(book["isReadable"] == Json(false));
    CHECK(book["readMarks"].empty());
    // A state that a later server knows.
    CHECK(described(R"({"state": "buried"})")["problemText"] == Json("This book cannot be opened."));
}

TEST_CASE("the contents have shares and levels, and know where the member stopped")
{
    const Json book = described(R"({"sections": [{"length": 100, "linear": true}, {"length": 300, "linear": true}],
        "chapters": [{"title": "En", "depth": 0, "place": {"section": 1, "character": 0}}, {"title": "To", "depth": 6, "place": {"section": 2, "character": 0}},
                     {"title": "Noter", "depth": 0, "place": null}],
        "reading": {"progress": 0.5, "readAt": null, "place": {"section": 2, "character": 100}}})");
    CHECK(book["chapters"].at(1)["shareText"] == Json("25\u00a0%"));
    CHECK(book["chapters"].at(1)["level"] == Json(3));
    CHECK(book["chapters"].at(1)["current"] == Json(true));
    CHECK(book["chapters"].at(0)["current"] == Json(false));
    CHECK(book["chapters"].at(2)["shareText"] == Json(""));
    CHECK(book["sharesText"] == Json("Begins at"));
}

TEST_CASE("what stands before the text has no share, and without any nothing says what they mean")
{
    const auto starts = [](int length) {
        return described((R"({"sections": [{"length": )" + std::to_string(length) + R"(, "linear": true}, {"length": 1000, "linear": true}],
            "chapters": [{"title": "Omslag", "depth": 0, "place": {"section": 1, "character": 0}}, {"title": "Titel", "depth": 0, "place": {"section": 2, "character": 0}}]})").c_str());
    };
    const Json cover = starts(4);
    CHECK(cover["chapters"].at(0)["shareText"] == Json(""));
    CHECK(cover["chapters"].at(1)["shareText"] == Json(""));
    CHECK(cover["sharesText"] == Json(""));
    const Json foreword = starts(11);
    CHECK(foreword["chapters"].at(0)["shareText"] == Json(""));
    CHECK(foreword["chapters"].at(1)["shareText"] == Json("1\u00a0%"));
    CHECK(foreword["sharesText"] == Json("Begins at"));
}

TEST_CASE("the files of an administrator say what is in them, and one alone cannot leave")
{
    const Json book = described(R"({"files": [{"publicId": "f1", "path": "a.epub", "size": 1048576, "state": "readable", "characterCount": 412873, "available": true},
        {"publicId": "f2", "path": "b.epub", "size": 512, "state": "damaged", "characterCount": 0, "available": true},
        {"publicId": "f3", "path": "c.epub", "size": 512, "state": "readable", "characterCount": 5, "available": false}]})");
    CHECK(book["files"].at(0)["factsText"] == Json("1.0 MB · 412,873 characters"));
    CHECK(book["files"].at(1)["factsText"] == Json("512 B · Damaged file"));
    CHECK(book["files"].at(2)["factsText"] == Json("512 B · Not available"));
    CHECK(book["files"].at(0)["separable"] == Json(true));
    CHECK(book["filesTitle"] == Json("Files"));
    CHECK(described(R"({"files": [{"publicId": "f1", "size": 1, "state": "readable"}]})")["files"].at(0)["separable"] == Json(false));
}

TEST_CASE("a corrected book needs a title, and a number needs a series")
{
    const Json stored = described("{}");
    const Json form = bookForm(stored, *Json::parse(R"({"title": " ", "authors": "Ghita Nørby\n\n Dirch Passer ", "series": ""})"));
    CHECK(form["problems"] == *Json::parse(R"({"title": "A book needs a title.", "seriesNumber": "A number needs a series."})"));
    CHECK(form["changes"]["authors"] == Json::array({"Ghita Nørby", "Dirch Passer"}));

    const auto changes = bookChanges(stored, *Json::parse(R"({"series": "", "seriesNumber": ""})"));
    REQUIRE(changes);
    CHECK(*changes == *Json::parse(R"({"series": null})"));
}

TEST_CASE("a list of books without rows says why")
{
    const Json none = *Json::parse(R"({"rows": [], "loading": false, "failure": null})");
    CHECK(noBooksText(none, {}) == "No books yet. They appear here after a library scan.");
    CHECK(noBooksText(none, *Json::parse(R"({"loved": true})")) == "You have no favorite books yet.");
    CHECK(noBooksText(none, *Json::parse(R"({"series": "Havnen"})")) == "No book in your libraries belongs to this series.");
    CHECK(noBooksText(*Json::parse(R"({"rows": [], "loading": true, "failure": null})"), {}).empty());
}

TEST_CASE("a find marks the phrase that somebody typed, or else all of its words")
{
    const Json words = *Json::parse("[[0, 3], [7, 9], [20, 23], [24, 28], [30, 32], [33, 36], [37, 44]]");
    // A comma with its space does not part the words.
    CHECK(soughtParts(words, "the lamp of the harbour") == *Json::parse("[[20, 44]]"));
    CHECK(soughtParts(words, "the lamp of the harbour master") == *Json::parse("[[0, 3], [7, 9], [20, 44]]"));
    CHECK(soughtParts(*Json::parse("[[4, 8], [9, 13]]"), "lamp") == *Json::parse("[[4, 8], [9, 13]]"));
    // The server has the words in quotation marks as one.
    CHECK(soughtParts(*Json::parse("[[10, 30], [32, 52]]"), "“the lamp of the harbour”") == *Json::parse("[[10, 30], [32, 52]]"));
}
