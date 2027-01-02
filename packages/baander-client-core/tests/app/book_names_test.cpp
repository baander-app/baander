#include "app/book_fixture.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Fixture = test::BookFixture;

constexpr const char *kFyr = R"({"publicId": "fyr", "title": "Fyrmesteren", "authors": ["Ghita Nørby"], "state": "readable", "loved": false,
    "reading": {"progress": 0.34, "readAt": null}})";
constexpr const char *kMark = R"({"publicId": "h1", "kind": "highlight", "section": 3, "start": 1204, "end": 1251, "text": "Fyret blinkede", "color": "yellow", "note": "Ove",
    "chapter": "Anden aften", "progress": 0.3425})";

std::string list(const char *row) { return "[" + std::string(row) + "]"; }

} // namespace

TEST_CASE_FIXTURE(Fixture, "the lists of books come with their words and follow the member and the catalog")
{
    const auto books = watch("books.books", R"({"q": "", "sort": "added_desc", "limit": 24, "except": "havn"})");
    answer("GET /api/books?limit=24&page=1&sort=added_desc", "[" + std::string(kFyr) + R"(, {"publicId": "havn", "title": "Havnen"}])");
    CHECK(books->value()["rows"].size() == 1);
    CHECK(books->row(0)["progressText"] == Json("34\u00a0% read"));
    CHECK(books->value()["value"]["message"] == Json(""));

    const auto begun = watch("books.continueReading");
    answer("GET /api/user/continue-reading/books?limit=50&page=1", "[]");
    const auto authors = watch("books.authors", R"({"limit": 12})");
    answer("GET /api/books/authors?limit=12&page=1", R"([{"name": "Ghita Nørby", "bookCount": 4, "authors": []}])");
    CHECK(authors->row(0)["booksText"] == Json("4 books"));
    const auto series = watch("books.series", R"({"q": "xyz"})");
    answer("GET /api/books/series?limit=50&page=1&q=xyz", "[]");
    CHECK(series->value()["value"]["message"] == Json("No series have this name."));

    change("activity");
    pass(1s);
    CHECK(asking().size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "a book that is loved or marked as read shows it")
{
    const auto book = watch("books.book", R"({"bookId": "fyr"})");
    answer("GET /api/books/fyr", kFyr);
    CHECK(book->value()["value"]["favorite"] == Json(false));
    call("favorites.set", R"({"kind": "book", "publicId": "fyr", "favorite": true})");
    answer("PUT /api/user/books/loved/fyr", R"({"bookPublicId": "fyr", "favorited": true})");
    CHECK(book->value()["value"]["favorite"] == Json(true));

    call("books.setRead", R"({"bookId": "fyr", "read": true})");
    CHECK(asked("PUT /api/books/fyr/read").json() == json(R"({"read": true})"));
    answer("PUT /api/books/fyr/read", R"({"progress": null, "readAt": "2026-12-31T12:00:00Z"})");
    CHECK_FALSE(asking().empty());

    call("books.setRead", R"({"bookId": "fyr", "read": false})");
    asked("PUT /api/books/fyr/read").answer(500);
    CHECK(answers.back().error().message == "Could not mark the book as unread. Try again.");
}

TEST_CASE_FIXTURE(Fixture, "a book that is gone says so")
{
    const auto book = watch("books.book", R"({"bookId": "fyr"})");
    answer("GET /api/books/fyr", R"({"message": "Not found"})", 404);
    CHECK(book->value()["failure"]["message"] == Json("This book is no longer in your libraries."));
}

TEST_CASE_FIXTURE(Fixture, "a search inside of the books has their best finds, and says when there are more")
{
    const auto found = watch("books.search", R"({"q": " fyret "})");
    asked("GET /api/books/search?limit=20&page=1&q=fyret").answer(200, json(R"({"data": [{"book": )" + std::string(kFyr) + R"(, "passageCount": 17, "finds": [
        {"section": 3, "words": [[1210, 1218]], "chapter": "Anden aften", "progress": 0.3427, "line": [{"text": "Fyret", "match": true}]}]}], "meta": {"total": 1, "last_page": 1}})"));
    clock.settle();
    CHECK(found->value()["value"]["message"] == Json("1 book"));
    CHECK(found->row(0)["book"]["fullName"] == Json("Fyrmesteren by Ghita Nørby"));
    CHECK(found->row(0)["finds"].at(0)["title"] == Json("Anden aften, 34\u00a0%"));
    CHECK(found->row(0)["allText"] == Json("All finds in this book"));

    const auto nothing = watch("books.search", R"({"q": "  "})");
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "words that stand everywhere are answered with advice, and with nothing to try again")
{
    const auto found = watch("books.search", R"({"q": "og"})");
    answer("GET /api/books/search?limit=20&page=1&q=og",
           R"({"message": "These words stand in too many places. Add a rarer one.", "details": {"reason": "words_too_common"}})", 422);
    CHECK(found->value()["failure"].isNull());
    CHECK(found->value()["rows"].empty());
    CHECK(found->value()["value"]["message"] == Json("These words stand in too many places. Add a rarer one."));

    const auto slow = watch("books.search", R"({"q": "og er"})");
    answer("GET /api/books/search?limit=20&page=1&q=og%20er", R"({"message": "The database took too long to answer.", "details": {"reason": "query_time_limit"}})", 503);
    CHECK(slow->value()["failure"].isNull());
    CHECK(slow->value()["value"]["message"] == Json("This search takes too long. Add a rarer word."));
}

TEST_CASE_FIXTURE(Fixture, "the general search finds books, authors and series by name")
{
    const auto found = watch("search.books", R"({"q": "fyr"})");
    answer("GET /api/books?limit=12&q=fyr", "[]");
    answer("GET /api/books/authors?limit=12&q=fyr", "[]");
    CHECK(found->value()["loading"] == Json(true));
    answer("GET /api/books/series?limit=12&q=fyr", "[]");
    CHECK(found->value()["value"]["message"] == Json("No books for “fyr”."));
}

TEST_CASE_FIXTURE(Fixture, "a mark leaves the list of all marks at once, and comes back as it was")
{
    const auto all = watch("books.allMarks", R"({"q": " fyr "})");
    const std::string request = "GET /api/user/book-marks?limit=50&page=1&q=fyr";
    answer(request, list((R"({"book": )" + std::string(kFyr) + ", " + std::string(kMark).substr(1)).c_str()));
    CHECK(all->row(0)["bookName"] == Json("Fyrmesteren by Ghita Nørby"));
    CHECK(all->row(0)["label"] == Json("Fyrmesteren by Ghita Nørby, Yellow highlight, Anden aften, 34\u00a0%, Fyret blinkede, Ove"));
    CHECK(all->row(0)["place"] == json(R"({"section": 3, "character": 1204})"));

    CHECK(all->value()["total"] == Json(1));

    call("books.removeMark", R"({"bookId": "fyr", "markId": "h1"})");
    CHECK(all->value()["rows"].empty());
    CHECK(all->value()["total"] == Json(0));

    SUBCASE("removed")
    {
        asked("DELETE /api/books/marks/h1").answer(204);
        clock.settle();
        CHECK(answers.back()->value["message"] == Json("The highlight in Anden aften, 34\u00a0% was removed"));
        call("books.restoreMarks", answers.back()->value["restore"].dump().c_str());
        CHECK(asked("POST /api/books/fyr/highlights").json() == json(R"({"section": 3, "start": 1204, "end": 1251, "color": "yellow", "note": "Ove"})"));
    }
    SUBCASE("refused")
    {
        asked("DELETE /api/books/marks/h1").answer(500);
        clock.settle();
        CHECK(answers.back().error().message == "The highlight in Anden aften, 34\u00a0% could not be removed. Try again.");
        CHECK(all->value()["rows"].size() == 1);
        CHECK(all->value()["total"] == Json(1));
    }
}

TEST_CASE_FIXTURE(Fixture, "a mark in the list of all is changed and removed by its key, although the marks of its book are not loaded")
{
    constexpr const char *kBookmark = R"({"publicId": "b1", "kind": "bookmark", "section": 3, "start": 1204, "end": null, "text": null, "color": null, "note": null,
        "chapter": "Anden aften", "progress": 0.3425})";
    const auto all = watch("books.allMarks", "{}");
    std::string id;
    SUBCASE("a bookmark") { id = "b1"; }
    SUBCASE("a highlight") { id = "h1"; }
    answer("GET /api/user/book-marks?limit=50&page=1",
           list((R"({"book": )" + std::string(kFyr) + ", " + std::string(id == "b1" ? kBookmark : kMark).substr(1)).c_str()));
    // A mark that was made a moment ago has no id yet, so an app has an empty one to send.
    const Json which = Json::object({{"bookId", "fyr"}, {"key", all->row(0)["key"]}, {"markId", ""}});

    call("books.changeMark", merged(which, Json::object({{"note", "Ove Sprogøe"}})).dump().c_str());
    CHECK(asked("PUT /api/books/marks/" + id).json() == json(R"({"note": "Ove Sprogøe"})"));
    answer("PUT /api/books/marks/" + id, id == "b1" ? kBookmark : kMark);

    call("books.removeMark", which.dump().c_str());
    CHECK(all->value()["rows"].empty());
    asked("DELETE /api/books/marks/" + id).answer(204);
    clock.settle();
    CHECK(answers.back());
    CHECK(all->value()["rows"].empty());
}

TEST_CASE_FIXTURE(Fixture, "a bookmark without a note is known by the words that stand there, in both lists")
{
    const auto bookmark = [](const char *id, const char *words, const char *note) {
        return R"({"publicId": ")" + std::string(id) + R"(", "kind": "bookmark", "section": 3, "start": )" + id + R"(, "end": null, "text": null, "color": null,
            "words": )" + words + R"(, "note": )" + note + R"(, "chapter": "Anden aften", "progress": 0.3425})";
    };
    const std::string marks = bookmark("10", R"("Bådene lå tæt…")", "null") + ", " + bookmark("20", R"("Ingen så det…")", R"("Spørg Ove")") + ", " + bookmark("30", "null", "null");
    const auto check = [](const Json &rows) {
        CHECK(rows.at(0)["words"] == Json("Bådene lå tæt…"));
        CHECK(rows.at(0)["label"].string().ends_with("Anden aften, 34\u00a0%, Bådene lå tæt…"));
        // The note says it better.
        CHECK(rows.at(1)["words"] == Json(""));
        CHECK(rows.at(1)["label"].string().ends_with("Anden aften, 34\u00a0%, Spørg Ove"));
        CHECK(rows.at(2)["words"] == Json(""));
        CHECK(rows.at(2)["label"].string().ends_with("Anden aften, 34\u00a0%"));
    };
    const auto shown = watch("books.marks", R"({"bookId": "fyr"})");
    answer(kMarks, list(marks.c_str()));
    check(shown->value()["rows"]);

    const auto all = watch("books.allMarks", "{}");
    std::string listed;
    for (const Json &mark : json("[" + marks + "]").items()) {
        listed += (listed.empty() ? "" : ", ") + Json(mark).set("book", json(R"({"publicId": "fyr", "title": "Fyrmesteren", "language": "da"})")).dump();
    }
    answer("GET /api/user/book-marks?limit=50&page=1", list(listed.c_str()));
    check(all->value()["rows"]);
    CHECK(all->row(0)["language"] == Json("da"));

    // Without its note the words are back, before the server has answered.
    call("books.changeMark", R"({"bookId": "fyr", "key": "20", "note": ""})");
    CHECK(shown->value()["rows"].at(1)["words"] == Json("Ingen så det…"));
}

TEST_CASE_FIXTURE(Fixture, "a note is saved for a bookmark and a highlight alike")
{
    const auto shown = watch("books.marks", R"({"bookId": "fyr"})");
    answer(kMarks, list(R"({"publicId": "b1", "kind": "bookmark", "section": 2, "start": 300, "note": null, "chapter": null, "progress": 0.1})"));
    CHECK(shown->row(0)["title"] == Json("10\u00a0%"));
    CHECK(shown->row(0)["noteText"] == Json("Add a note"));
    const std::string key = shown->row(0)["key"].string();
    call("books.changeMark", (R"({"bookId": "fyr", "key": ")" + key + R"(", "note": " Læs igen "})").c_str());
    CHECK(shown->row(0)["note"] == Json("Læs igen"));
    CHECK(asked("PUT /api/books/marks/b1").json() == json(R"({"note": "Læs igen"})"));
    asked("PUT /api/books/marks/b1").answer(500);
    clock.settle();
    CHECK(answers.back().error().message == "The note could not be saved. Try again.");
    CHECK(shown->row(0)["note"] == Json(""));

    call("books.changeMark", (R"({"bookId": "fyr", "key": "b1", "note": ")" + std::string(2001, 'a') + R"("})").c_str());
    CHECK(answers.back().error().message == "A note has at most 2,000 characters.");
}

TEST_CASE_FIXTURE(Fixture, "corrections are sent as the server takes them")
{
    call("books.correct", (R"({"bookId": "fyr", "book": )" + std::string(kFyr) + R"(, "fields": {"title": "Fyrmesteren igen", "authors": "Ghita Nørby\nOve Sprogøe"}})").c_str());
    CHECK(asked("PATCH /api/admin/books/fyr").json() == json(R"({"title": "Fyrmesteren igen", "authors": ["Ghita Nørby", "Ove Sprogøe"]})"));
    asked("PATCH /api/admin/books/fyr").answer(500);
    CHECK(answers.back().error().message == "The correction could not be saved. Try again.");
    call("books.join", R"({"bookId": "fyr", "book": "havn"})");
    CHECK(asked("POST /api/admin/books/fyr/join").json() == json(R"({"book": "havn"})"));
    call("books.separate", R"({"bookId": "fyr", "file": "f1"})");
    CHECK(asked("POST /api/admin/books/fyr/separate").json() == json(R"({"file": "f1"})"));
    call("books.keepApart", R"({"bookId": "fyr", "title": "Fyrmesteren"})");
    call("books.leaveWithoutAuthor", R"({"bookId": "havn"})");
    CHECK(asked("PATCH /api/admin/books/havn").json() == json(R"({"authors": []})"));
    call("books.correct", (R"({"bookId": "fyr", "book": )" + std::string(kFyr) + R"(, "fields": {"title": " "}})").c_str());
    CHECK(answers.back().error().message == "A book needs a title.");
}
