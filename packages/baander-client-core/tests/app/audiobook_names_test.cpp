#include "baander/client/app/audiobook_names.h"

#include "names_fixture.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

constexpr const char *kBook = R"({"publicId": "keeper", "title": "The Keeper", "authors": ["Ellen Winther"], "narrators": [], "series": "Tides", "seriesPlace": "2",
    "durationMs": 36000000, "libraryPublicId": "shelf", "listening": {"position": {"file": "a", "offsetMs": 0, "timeMs": 17820000}, "finishedAt": null}})";

std::string list(const char *row)
{
    return std::string("[") + row + "]";
}

struct Fixture : test::NamesFixture
{
    Fixture() : NamesFixture(addAudiobookNames) {}
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "books, authors and series come with their words and follow the server")
{
    const auto started = watch("audiobooks.continueListening");
    answer("GET /api/user/continue-listening?limit=50&page=1", list(kBook));
    CHECK(started->row(0)["progressText"] == Json("5 h 3 min left"));
    const auto added = watch("audiobooks.books", R"({"q": "", "sort": "added_desc", "limit": 12})");
    answer("GET /api/audiobooks?limit=12&page=1&sort=added_desc", list(kBook));
    CHECK(added->row(0)["authorsText"] == Json("Ellen Winther"));
    const auto authors = watch("audiobooks.authors", R"({"q": "wint"})");
    answer("GET /api/audiobooks/authors?limit=50&page=1&q=wint", R"([{"name": "Ellen Winther", "bookCount": 2, "coverUrl": null, "authors": []}])");
    CHECK(authors->row(0)["booksText"] == Json("2 books"));
    const auto series = watch("audiobooks.series", R"({"limit": 12})");
    answer("GET /api/audiobooks/series?limit=12&page=1", "[]");
    const auto book = watch("audiobooks.book", R"({"audiobookId": "keeper"})");
    answer("GET /api/audiobooks/keeper", kBook);
    CHECK(book->value()["value"]["fullName"] == Json("The Keeper by Ellen Winther"));

    // A place that is saved changes the books, and neither the authors nor the series.
    SUBCASE("a position")
    {
        change("activity");
        pass(1s);
        CHECK(asking().size() == 3);
    }
    SUBCASE("a scan")
    {
        change("catalog");
        pass(1s);
        CHECK(asking().size() == 5);
    }
}

TEST_CASE_FIXTURE(Fixture, "the server puts the books of an author and of a series into their order")
{
    const auto byAuthor = watch("audiobooks.books", R"({"author": "Ellen Winther"})");
    CHECK(asking() == std::vector<std::string>{"GET /api/audiobooks?author=Ellen%20Winther&limit=50&page=1&sort=author_asc"});
    const auto ofSeries = watch("audiobooks.books", R"({"series": "Tides"})");
    CHECK(asking().back() == "GET /api/audiobooks?limit=50&page=1&series=Tides");
}

TEST_CASE_FIXTURE(Fixture, "the choice of the other book of a join leaves out the book itself")
{
    const auto others = watch("audiobooks.books", R"({"library": "shelf", "except": "keeper", "limit": 20})");
    answer("GET /api/audiobooks?library=shelf&limit=20&page=1", R"([{"publicId": "keeper", "title": "The Keeper"}, {"publicId": "fog", "title": "Fog"}])");
    CHECK(others->value()["rows"].size() == 1);
    CHECK(others->row(0)["publicId"] == Json("fog"));
}

TEST_CASE_FIXTURE(Fixture, "a book that is gone says so")
{
    const auto book = watch("audiobooks.book", R"({"audiobookId": "keeper"})");
    answer("GET /api/audiobooks/keeper", R"({"message": "Not found"})", 404);
    CHECK(book->value()["failure"]["message"] == Json("This audiobook is no longer in your libraries."));
    CHECK(book->value()["failure"]["status"] == Json(404));
}

TEST_CASE_FIXTURE(Fixture, "a finished mark is saved and what shows the book is read again")
{
    const auto started = watch("audiobooks.continueListening");
    answer("GET /api/user/continue-listening?limit=50&page=1", list(kBook));
    call("audiobooks.setFinished", R"({"audiobookId": "keeper", "finished": true})");
    CHECK(asked("PUT /api/audiobooks/keeper/finished").json() == *Json::parse(R"({"finished": true})"));
    answer("PUT /api/audiobooks/keeper/finished", R"({"position": null, "finishedAt": "2026-12-29T12:00:00Z"})");
    REQUIRE(answers.back());
    answer("GET /api/user/continue-listening?limit=50&page=1", "[]");
    CHECK(started->value()["rows"].empty());

    call("audiobooks.setFinished", R"({"audiobookId": "keeper", "finished": true})");
    asked("PUT /api/audiobooks/keeper/finished").answer(500, Json::object());
    CHECK(answers.back().error().message == "Could not mark the audiobook as finished. Try again.");
    call("audiobooks.setFinished", R"({"audiobookId": "keeper", "finished": false})");
    asked("PUT /api/audiobooks/keeper/finished").answer(500, Json::object());
    CHECK(answers.back().error().message == "Could not remove the mark. Try again.");
}

TEST_CASE_FIXTURE(Fixture, "an administrator corrects, joins and splits books")
{
    const auto review = watch("audiobooks.review");
    const std::string reviews = "GET /api/admin/audiobooks/review?limit=50&page=1";
    answer(reviews, (R"([{"audiobook": )" + std::string(kBook) + R"(, "filePublicId": null, "path": "x", "reason": "no_author"}])"));
    CHECK(review->row(0)["reasonText"] == Json("Nothing names the author"));

    const auto sends = [&](const char *name, const char *given, const char *request, const char *body) {
        CAPTURE(name);
        call(name, given);
        CHECK(asked(request).json() == *Json::parse(body));
        answer(request, R"({"publicId": "new", "title": "The Keeper"})");
        REQUIRE(answers.back());
        CHECK(answers.back()->value["publicId"] == Json("new"));
        answer(reviews, "[]");
    };
    sends("audiobooks.correct", R"({"audiobookId": "keeper", "book": {"title": "The Keeper"}, "fields": {"title": "Fog"}})", "PATCH /api/admin/audiobooks/keeper", R"({"title": "Fog"})");
    sends("audiobooks.leaveWithoutAuthor", R"({"audiobookId": "keeper"})", "PATCH /api/admin/audiobooks/keeper", R"({"authors": []})");
    sends("audiobooks.join", R"({"audiobookId": "keeper", "audiobook": "fog"})", "POST /api/admin/audiobooks/keeper/join", R"({"audiobook": "fog"})");
    sends("audiobooks.split", R"({"audiobookId": "keeper", "files": ["a", "b"]})", "POST /api/admin/audiobooks/keeper/split", R"({"files": ["a", "b"]})");

    call("audiobooks.correct", R"({"audiobookId": "keeper", "book": {"title": "The Keeper"}, "fields": {"title": ""}})");
    CHECK(answers.back().error().message == "A book needs a title.");
    call("audiobooks.join", R"({"audiobookId": "keeper", "audiobook": "fog"})");
    answer("POST /api/admin/audiobooks/keeper/join", R"({"message": "Both books belong into one library."})", 422);
    CHECK(answers.back().error().message == "Both books belong into one library.");
}

TEST_CASE_FIXTURE(Fixture, "a book with another cover is read again")
{
    const auto book = watch("audiobooks.administered", R"({"audiobookId": "keeper"})");
    answer("GET /api/admin/audiobooks/keeper", kBook);
    call("audiobooks.setCover", R"({"audiobookId": "keeper"})", "picture", "image/png");
    CHECK(asked("POST /api/admin/audiobooks/keeper/cover").request.body.find("name=\"cover\"") != std::string::npos);
    answer("POST /api/admin/audiobooks/keeper/cover", kBook);
    REQUIRE(answers.back());
    pass(1s);
    CHECK(asking() == std::vector<std::string>{"GET /api/admin/audiobooks/keeper"});

    call("audiobooks.setCover", R"({"audiobookId": "keeper"})", "picture", "image/gif");
    CHECK(answers.back().error().message == "Only JPEG, PNG and WebP images are supported.");
}

TEST_CASE_FIXTURE(Fixture, "a search finds books, authors and series")
{
    const auto found = watch("search.audiobooks", R"({"q": " tides ", "books": 5})");
    answer("GET /api/audiobooks?limit=5&q=tides", list(kBook));
    CHECK(found->value()["loading"] == Json(true));
    answer("GET /api/audiobooks/authors?limit=12&q=tides", "[]");
    answer("GET /api/audiobooks/series?limit=12&q=tides", R"([{"name": "Tides", "bookCount": 3, "coverUrl": null, "authors": ["Ellen Winther"]}])");
    CHECK(found->value()["loading"] == Json(false));
    CHECK(found->value()["value"]["books"].at(0)["fullName"] == Json("The Keeper by Ellen Winther"));
    CHECK(found->value()["value"]["series"].at(0)["booksText"] == Json("3 books"));
    CHECK(found->value()["total"] == Json(2));

    const auto nothing = watch("search.audiobooks", R"({"q": " "})");
    CHECK(asking().empty());
    CHECK(nothing->value()["value"]["books"].empty());
}
