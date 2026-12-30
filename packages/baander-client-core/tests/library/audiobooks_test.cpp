#include "baander/client/library/audiobooks.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text)
{
    const auto parsed = Json::parse(text);
    REQUIRE(parsed);
    return *parsed;
}

/** Ten hours in three chapters, with these members beside or instead of its own. */
Json book(const char *more = "{}")
{
    Json book = json(R"({"publicId": "keeper", "title": "The Keeper", "subtitle": null, "authors": ["Ada Winter", "Tom Reed"], "narrators": ["Ida Holm"],
        "series": "Tides", "seriesPlace": "2.5", "year": 2019, "publisher": "Harbour Press", "description": null, "durationMs": 36000000,
        "chapters": [{"title": "Arrival", "startMs": 0}, {"title": null, "startMs": 5400000}, {"title": "Fog", "startMs": 18000000}],
        "listening": {"position": null, "finishedAt": null, "speed": null, "updatedAt": null}})");
    const Json given = json(more);
    for (const auto &[name, value] : given.members()) book.set(name, value);
    return book;
}

Json described(const char *more = "{}")
{
    Json one = book(more);
    describeAudiobook(one);
    return one;
}

constexpr const char *kStarted = R"({"listening": {"position": {"file": "a", "offsetMs": 0, "timeMs": 17820000}, "finishedAt": null}})";
constexpr const char *kFinished = R"({"listening": {"position": null, "finishedAt": "2026-12-29T10:00:00Z"}})";

} // namespace

TEST_CASE("a length is told in hours and minutes")
{
    CHECK(hoursText(34'920'000) == "9 h 42 min");
    CHECK(hoursText(32'400'000) == "9 h");
    CHECK(hoursText(2'520'000) == "42 min");
    CHECK(hoursText(3'599'000) == "1 h");
    CHECK(hoursText(1'000) == "1 min");
    CHECK(hoursText(0) == "1 min");
}

TEST_CASE("a book says who made it, where it belongs and what of it is left")
{
    const Json fresh = described();
    CHECK(fresh["fullName"] == Json("The Keeper by Ada Winter, Tom Reed"));
    CHECK(fresh["authorsText"] == Json("Ada Winter, Tom Reed"));
    CHECK(fresh["narratorsText"] == Json("Ida Holm"));
    CHECK(fresh["placeText"] == Json("Book 2.5"));
    CHECK(fresh["seriesText"] == Json("Tides, book 2.5"));
    CHECK(fresh["lengthText"] == Json("10 h"));
    CHECK(fresh["progressText"] == Json("10 h"));
    CHECK(fresh["factsText"] == Json("10 h · 2019 · Harbour Press"));
    CHECK(fresh["playText"] == Json("Play"));
    CHECK(fresh["chapterIndex"].isNull());

    const Json started = described(kStarted);
    CHECK(started["isStarted"] == Json(true));
    CHECK(started["progressText"] == Json("5 h 3 min left"));
    CHECK(started["factsText"] == Json("10 h · 2019 · Harbour Press · 5 h 3 min left"));
    CHECK(started["playText"] == Json("Continue"));
    CHECK(started["chapterIndex"] == Json(1));

    const Json finished = described(kFinished);
    CHECK(finished["isFinished"] == Json(true));
    CHECK(finished["progressText"] == Json("Finished"));
    CHECK(finished["playText"] == Json("Play"));

    const Json plain = described(R"({"authors": [], "narrators": [], "series": null, "seriesPlace": null, "year": null, "publisher": null})");
    CHECK(plain["fullName"] == Json("The Keeper"));
    CHECK(plain["placeText"] == Json(""));
    CHECK(plain["seriesText"] == Json(""));
    CHECK(plain["factsText"] == Json("10 h"));
    CHECK(described(R"({"seriesPlace": null})")["seriesText"] == Json("Tides"));
}

TEST_CASE("a book offers the marks that change something")
{
    CHECK(described()["marks"] == json(R"([{"label": "Mark as finished", "finished": true}])"));
    CHECK(described(kStarted)["marks"] == json(R"([{"label": "Mark as finished", "finished": true}, {"label": "Mark as not started", "finished": false}])"));
    CHECK(described(kFinished)["marks"] == json(R"([{"label": "Mark as not finished", "finished": false}])"));
}

TEST_CASE("chapters have a number, a name and the time they begin at")
{
    const Json book = described();
    CHECK(book["chapters"].at(0)["name"] == Json("Arrival"));
    CHECK(book["chapters"].at(0)["startText"] == Json("0:00"));
    CHECK(book["chapters"].at(1)["number"] == Json(2));
    CHECK(book["chapters"].at(1)["name"] == Json("Chapter 2"));
    CHECK(book["chapters"].at(1)["start"] == Json(5400));
    CHECK(book["chapters"].at(1)["startText"] == Json("1:30:00"));

    // The first chapter need not begin with the file, and a book may have none.
    const char *early = R"({"chapters": [{"title": "One", "startMs": 9000}], "listening": {"position": {"timeMs": 10}, "finishedAt": null}})";
    CHECK(described(early)["chapterIndex"] == Json(0));
    CHECK(described(R"({"chapters": [], "listening": {"position": {"timeMs": 10}, "finishedAt": null}})")["chapterIndex"].isNull());
}

TEST_CASE("an administrator reads what plays of each file")
{
    const Json book = described(R"({"files": [
        {"publicId": "a", "path": "Ada Winter/The Keeper/01.mp3", "size": 1048576, "durationMs": 3600000, "condition": "readable", "available": true},
        {"publicId": "b", "path": "02.mp3", "size": 1048576, "durationMs": 0, "condition": "damaged", "available": true},
        {"publicId": "c", "path": "x/03.mp3", "size": 1048576, "durationMs": 0, "condition": "unsupported", "available": true},
        {"publicId": "d", "path": "x/04.mp3", "size": 1048576, "durationMs": 3600000, "condition": "readable", "available": false}]})");
    CHECK(book["filesText"] == Json("4 files"));
    CHECK(book["files"].at(0)["name"] == Json("01.mp3"));
    CHECK(book["files"].at(0)["factsText"] == Json("1 h · 1.0 MB · Ada Winter/The Keeper"));
    CHECK(book["files"].at(1)["factsText"] == Json("Damaged · 1.0 MB"));
    CHECK(book["files"].at(2)["factsText"] == Json("No audio that can be played · 1.0 MB · x"));
    CHECK(book["files"].at(3)["factsText"] == Json("Not available · 1.0 MB · x"));
    // A member hears only where the files lie.
    CHECK(described(R"({"files": [{"publicId": "a", "startMs": 0, "durationMs": 36000000}]})")["filesText"].isNull());
}

TEST_CASE("authors and series count their books, and a review says its reason")
{
    Json group = json(R"({"name": "Tides", "bookCount": 1, "coverUrl": null, "authors": ["Ada Winter"]})");
    describeAudiobookGroup(group);
    CHECK(group["booksText"] == Json("1 book"));
    CHECK(group["authorsText"] == Json("Ada Winter"));

    const auto review = [](const char *reason) {
        Json one = Json::object({{"audiobook", book()}, {"path", "a.mp3"}, {"reason", reason}});
        describeAudiobookReview(one);
        return one;
    };
    CHECK(review("damaged")["reasonText"] == Json("File is damaged. Replace it and scan again"));
    CHECK(review("damaged")["lacksAuthor"] == Json(false));
    CHECK(review("unsupported")["reasonText"] == Json("File holds no audio that can be played"));
    CHECK(review("no_author")["reasonText"] == Json("Nothing names the author"));
    CHECK(review("no_author")["lacksAuthor"] == Json(true));
}

TEST_CASE("the form sends the fields that differ from what is stored")
{
    const Json untouched = audiobookForm(book(), Json::object());
    CHECK(untouched["fields"]["authors"] == Json("Ada Winter\nTom Reed"));
    CHECK(untouched["fields"]["year"] == Json("2019"));
    CHECK(untouched["fields"]["subtitle"] == Json(""));
    CHECK(untouched["ready"] == Json(false));

    const auto changes = [](const char *entered) {
        const Json form = audiobookForm(book(), json(entered));
        CHECK(form["ready"] == Json(true));
        return form["changes"];
    };
    CHECK(changes(R"({"title": " The Keeper of Hollow Point ", "narrators": "Ida Holm\n\n Per Lind \n", "year": "2020"})")
          == json(R"({"title": "The Keeper of Hollow Point", "narrators": ["Ida Holm", "Per Lind"], "year": 2020})"));
    CHECK(changes(R"({"authors": " ", "year": "", "publisher": ""})") == json(R"({"authors": [], "year": null, "publisher": null})"));
    // A book that leaves its series has no place in it either, which the server knows.
    CHECK(changes(R"({"series": "", "seriesPlace": ""})") == json(R"({"series": null})"));
    CHECK(changes(R"({"seriesPlace": ""})") == json(R"({"seriesPlace": null})"));
    // What a person types stays as it is.
    CHECK(audiobookForm(book(), json(R"({"authors": "Ada Winter\n"})"))["fields"]["authors"] == Json("Ada Winter\n"));
    CHECK(audiobookForm(book(), json(R"({"authors": "Ada Winter\nTom Reed\n"})"))["ready"] == Json(false));
}

TEST_CASE("the form says what is wrong with a field")
{
    const auto problem = [](const char *entered, const char *field) {
        const Json form = audiobookForm(book(), json(entered));
        CHECK(form["ready"] == Json(false));
        CHECK_FALSE(audiobookChanges(book(), json(entered)));
        return form["problems"][field].string();
    };
    CHECK(problem(R"({"title": " "})", "title") == "A book needs a title.");
    CHECK(problem(R"({"series": ""})", "seriesPlace") == "A place needs a series.");
    for (const char *year : {R"({"year": "19"})", R"({"year": "0987"})", R"({"year": "20190"})", R"({"year": "MMXX"})"}) {
        CHECK(problem(year, "year") == "Write the year in four digits.");
    }
    CHECK(audiobookChanges(book(), json(R"({"title": "Fog"})")) == json(R"({"title": "Fog"})"));
}

TEST_CASE("a split tells how much goes and stays, and leaves both books something")
{
    const Json files = json(R"([{"publicId": "a", "durationMs": 3600000}, {"publicId": "b", "durationMs": 1800000}, {"publicId": "c", "durationMs": 60000}])");
    CHECK(audiobookSplit(files, json("[]")) == json(R"({"leavingText": "", "stayingText": "3 files", "ready": false})"));
    CHECK(audiobookSplit(files, json(R"(["a", "b"])")) == json(R"({"leavingText": "2 files, 1 h 30 min", "stayingText": "1 file", "ready": true})"));
    CHECK(audiobookSplit(files, json(R"(["a", "b", "c"])"))["ready"] == Json(false));
}
