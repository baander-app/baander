#include "app/book_fixture.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Fixture = test::BookFixture;

constexpr const char *kBookmark = R"({"publicId": "b1", "kind": "bookmark", "section": 2, "start": 300, "end": null, "text": null, "color": null, "note": null,
    "chapter": "Nordvejen", "progress": 0.325})";
constexpr const char *kHighlight = R"({"publicId": "h1", "kind": "highlight", "section": 2, "start": 220, "end": 230, "text": "Det blæste", "color": "yellow", "note": null,
    "chapter": "Nordvejen", "progress": 0.305})";

} // namespace

TEST_CASE_FIXTURE(Fixture, "a book waits for the server and the engine, and opens where the member stopped")
{
    const auto reader = load();
    CHECK(reader->value()["status"] == Json("preparing"));
    CHECK(reader->value()["book"]["fullName"] == Json("Fyrmesteren by Ghita Nørby"));
    CHECK(reader->value()["book"]["sections"].isNull());
    hear(R"({"type": "ready"})");
    CHECK(commands().empty());
    giveFiles();

    const Json open = command("open");
    CHECK(open["files"] == Json("baander-book://view/fyr/5f0c/"));
    CHECK(open["at"] == json(R"({"section": 2, "character": 200})"));
    CHECK(open["sections"].at(2) == json(R"({"number": 3, "length": 1000, "linear": true, "fixedSize": {"width": 600, "height": 800}, "side": "left"})"));
    CHECK(open["chapters"].at(1) == json(R"({"title": "Broen", "place": {"section": 2, "character": 1000}})"));
    CHECK(open["look"]["size"] == Json(18));
}

TEST_CASE_FIXTURE(Fixture, "a book opens at its beginning, or at the place of a search")
{
    SUBCASE("without a place")
    {
        place = "null";
        const auto reader = open();
        CHECK(opened["at"] == Json("start"));
    }
    SUBCASE("a place that is asked for")
    {
        const auto reader = open(R"({"bookId": "fyr", "place": {"section": 1, "character": 40}, "q": "storm"})");
        CHECK(opened["at"] == json(R"({"section": 1, "character": 40})"));
        answer("GET /api/books/fyr/search?limit=100&page=1&q=storm", "[]");
    }
}

TEST_CASE_FIXTURE(Fixture, "a book opens in the size of text that the device has")
{
    const auto reader = open(R"({"bookId": "fyr", "systemTextSize": 151.5})");
    CHECK(opened["look"]["size"] == Json(27));
    CHECK(reader->value()["view"]["size"] == Json(150));
}

TEST_CASE_FIXTURE(Fixture, "another size of text on the device reaches the open book, until the account has chosen one")
{
    const auto reader = open(R"({"bookId": "fyr", "systemTextSize": 100})");
    CHECK(reader->value()["view"]["size"] == Json(100));
    act("books.setSystemTextSize", R"({"size": 130})");
    CHECK(reader->value()["view"]["size"] == Json(125));
    CHECK(command("look")["look"]["size"] == Json(22.5));

    act("books.setView", R"({"size": 110})");
    commands();
    act("books.setSystemTextSize", R"({"size": 200})");
    CHECK(reader->value()["view"]["size"] == Json(110));
    CHECK(commands().empty());
}

TEST_CASE_FIXTURE(Fixture, "a book that cannot be read says why, and no file is asked for")
{
    state = "protected";
    const auto reader = load();
    CHECK(reader->value()["status"] == Json("unreadable"));
    CHECK(reader->value()["message"] == Json("Protected against copying"));
    CHECK(reader->value()["mayRetry"] == Json(false));
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "a failure is tried again where it happened")
{
    SUBCASE("of the book")
    {
        const auto reader = watch("books.reader", R"({"bookId": "fyr"})");
        asked("GET /api/books/fyr").answer(500);
        CHECK(reader->value()["status"] == Json("failed"));
        CHECK(reader->value()["message"] == Json("The book could not be loaded."));
        (*reader->commands)(WatchCommand::Retry);
        answer("GET /api/books/fyr", book());
        CHECK(reader->value()["status"] == Json("preparing"));
    }
    SUBCASE("of its files")
    {
        const auto reader = load();
        asked(kFiles).answer(502);
        CHECK(reader->value()["status"] == Json("failed"));
        CHECK(reader->value()["message"] == Json("The book could not be prepared for reading."));
        CHECK(reader->value()["mayRetry"] == Json(true));
        (*reader->commands)(WatchCommand::Retry);
        CHECK(reader->value()["status"] == Json("preparing"));
        giveFiles();
        CHECK(reader->value()["status"] == Json("reading"));
    }
    SUBCASE("a book that is gone")
    {
        const auto reader = watch("books.reader", R"({"bookId": "fyr"})");
        asked("GET /api/books/fyr").answer(404);
        CHECK(reader->value()["message"] == Json("This book is not in your libraries."));
        CHECK(reader->value()["mayRetry"] == Json(false));
    }
}

TEST_CASE_FIXTURE(Fixture, "a text that has changed since is read again before a place is used")
{
    const auto reader = load();
    hear(R"({"type": "ready"})");
    revision = "77aa";
    giveFiles();
    CHECK(commands().empty());
    place = R"({"section": 1, "character": 7})";
    answer("GET /api/books/fyr", book());
    const Json open = command("open");
    CHECK(open["files"].string().ends_with("/fyr/77aa/"));
    CHECK(open["at"] == json(place));
}

TEST_CASE_FIXTURE(Fixture, "the bar names the chapter, the share that is read and the time that is left")
{
    const auto reader = open();
    CHECK(reader->value()["offersSearch"] == Json(true));
    CHECK(reader->value()["chapterText"] == Json("Nordvejen"));
    // Up to the last word in sight, also in the name of the place.
    CHECK(reader->value()["shareText"] == Json("42\u00a0%"));
    CHECK(reader->value()["placeText"] == Json("Nordvejen, 42\u00a0%"));
    CHECK(reader->value()["shownText"] == Json("Nordvejen, 42\u00a0%"));
    CHECK(reader->value()["timeLeftText"] == Json("Less than a minute left in this chapter"));
    CHECK(reader->value()["share"] == Json(0.425));
    CHECK(act("books.nameShare", R"({"share": 0.75})").value["text"] == Json("Broen, 75\u00a0%"));
    see("turn", 1, 0, 400);
    CHECK(reader->value()["chapterText"] == Json(""));
    CHECK(reader->value()["shownText"] == Json("10\u00a0%"));
    CHECK(reader->value()["leftTurn"]["possible"] == Json(false));
    CHECK(reader->value()["rightTurn"]["label"] == Json("Next page"));
}

TEST_CASE_FIXTURE(Fixture, "a place is reported after a turn, with the end of what is in sight")
{
    const auto reader = open();
    CHECK_FALSE(reports());
    see("turn", 2, 700, 1200);
    REQUIRE(reports());
    Json body = position();
    CHECK(body.take("observedAt").isString());
    CHECK(body == json(R"({"section": 2, "character": 700, "end": {"section": 2, "character": 1200}, "revision": "5f0c"})"));
}

TEST_CASE_FIXTURE(Fixture, "a book whose text changes while it is open is loaded again, at the place of the member in the new text")
{
    constexpr const char *kOutdated = R"({"message": "The text of this book has changed. Open the book again.", "details": {"reason": "book_changed"}})";
    const auto reader = open(R"({"bookId": "fyr", "address": "baander-book://view/", "place": {"section": 3, "character": 5}, "q": "fyr"})");
    answer("GET /api/books/fyr/search?limit=100&page=1&q=fyr", "[]");
    revision = "77aa";
    place = R"({"section": 1, "character": 7})";

    SUBCASE("told by a place")
    {
        see("turn", 2, 700, 1200);
        REQUIRE(reports());
        answer("PUT /api/books/fyr/position", kOutdated, 409);
    }
    SUBCASE("told by a highlight")
    {
        select(710, 720);
        call("books.highlight", R"({"color": "green"})");
        CHECK(asked("POST /api/books/fyr/highlights").json()["revision"] == Json("5f0c"));
        answer("POST /api/books/fyr/highlights", kOutdated, 409);
        CHECK(answers.back().error().message == "This book has changed, so it was loaded again. Try once more.");
    }
    SUBCASE("told by a bookmark")
    {
        call("books.switchBookmark", "{}");
        CHECK(asked("PUT /api/books/fyr/bookmarks/2/200").json() == json(R"({"revision": "5f0c"})"));
        answer("PUT /api/books/fyr/bookmarks/2/200", kOutdated, 409);
        CHECK(answers.back().error().message == "This book has changed, so it was loaded again. Try once more.");
    }
    CHECK(reader->value()["notice"]["text"] == Json("This book has changed, so it was loaded again."));
    commands();
    answer("GET /api/books/fyr", book());
    giveFiles("second");
    const Json again = command("open");
    CHECK(again["files"].string().ends_with("/fyr/77aa/"));
    // Not at the place of the link, which was counted in the text before.
    CHECK(again["at"] == json(place));
    // The words are searched in the new text as well.
    answer("GET /api/books/fyr/search?limit=100&page=1&q=fyr", "[]");
    see("open", 1, 7, 300);
    see("turn", 1, 300, 600);
    REQUIRE(reports());
    CHECK(position()["revision"] == Json("77aa"));
}

TEST_CASE_FIXTURE(Fixture, "the words of a search stay with a book that has changed, also when its files answer first")
{
    const auto reader = open();
    const auto search = watch("books.readerSearch");
    call("books.find", R"({"q": "fyr"})");
    answer("GET /api/books/fyr/search?limit=100&page=1&q=fyr", "[]");
    revision = "77aa";
    see("turn", 2, 700, 900);
    REQUIRE(reports());
    answer("PUT /api/books/fyr/position", R"({"message": "Changed", "details": {"reason": "book_changed"}})", 409);
    giveFiles("second");
    answer("GET /api/books/fyr", book());
    CHECK(search->value()["words"] == Json("fyr"));
    answer("GET /api/books/fyr/search?limit=100&page=1&q=fyr", "[]");
}

TEST_CASE_FIXTURE(Fixture, "what the engine still says of the text before is not taken for the new one")
{
    const auto reader = open();
    revision = "77aa";
    place = R"({"section": 1, "character": 7})";
    see("turn", 2, 700, 900);
    REQUIRE(reports());
    answer("PUT /api/books/fyr/position", R"({"message": "Changed", "details": {"reason": "book_changed"}})", 409);

    // The book is there, but its files are not yet.
    see("turn", 2, 900, 1200);
    select(910, 920);
    answer("GET /api/books/fyr", book());
    see("turn", 2, 1200, 1500);
    giveFiles("second");
    // The engine has not been given the new text yet.
    hear(R"({"type": "section", "section": 2, "state": "shown"})");
    see("turn", 2, 1200, 1500);
    CHECK_FALSE(reports());
    CHECK(command("open")["at"] == json(place));
    // It has, but this was said before.
    see("scroll", 2, 1500, 1700);
    CHECK_FALSE(reports());
    CHECK(reader->value()["selection"].isNull());

    see("open", 1, 7, 300);
    see("turn", 1, 300, 600);
    REQUIRE(reports());
    CHECK(position()["character"] == Json(300));
}

TEST_CASE_FIXTURE(Fixture, "a look at the text before is no reading while the changed one is on its way")
{
    const auto reader = open();
    revision = "77aa";
    see("turn", 2, 700, 900);
    REQUIRE(reports());
    see("jump", 3, 0, 400);
    answer("PUT /api/books/fyr/position", R"({"message": "Changed", "details": {"reason": "book_changed"}})", 409);
    clock.advance(1min);
    CHECK_FALSE(reports());
}

TEST_CASE_FIXTURE(Fixture, "whoever moves on before the first page is there is followed all the same")
{
    const auto reader = load();
    giveFiles();
    hear(R"({"type": "ready"})");
    REQUIRE_FALSE(command("open").isNull());
    // The jump or the scrolling takes the place of the opening, so the engine never says that it has opened.
    hear(R"({"type": "section", "section": 2, "state": "loading"})");
    SUBCASE("with a jump")
    {
        see("jump", 3, 0, 400);
        see("turn", 3, 400, 800);
    }
    SUBCASE("by scrolling") { see("scroll", 3, 400, 800); }
    REQUIRE(reports());
    CHECK(position()["character"] == Json(400));
}

TEST_CASE_FIXTURE(Fixture, "a book that has changed can fail to load again, and is tried once more")
{
    const auto reader = open();
    revision = "77aa";
    see("turn", 2, 700, 900);
    REQUIRE(reports());
    answer("PUT /api/books/fyr/position", R"({"message": "Changed", "details": {"reason": "book_changed"}})", 409);

    SUBCASE("without its files")
    {
        answer("GET /api/books/fyr", book());
        answer(kFiles, R"({"message": "Out of order"})", 502);
        CHECK(reader->value()["status"] == Json("failed"));
        CHECK(reader->value()["mayRetry"] == Json(true));
        (*reader->commands)(WatchCommand::Retry);
        giveFiles("second");
    }
    SUBCASE("without the book, whose files are there")
    {
        giveFiles("second");
        answer("GET /api/books/fyr", R"({"message": "Out of order"})", 500);
        CHECK(reader->value()["status"] == Json("failed"));
        (*reader->commands)(WatchCommand::Retry);
        answer("GET /api/books/fyr", book());
    }
    CHECK(reader->value()["status"] == Json("reading"));
    CHECK(command("open")["files"].string().ends_with("/fyr/77aa/"));
}

TEST_CASE_FIXTURE(Fixture, "a jump is a look, and counts from the next turn")
{
    const auto reader = open();
    see("jump", 3, 0, 1000);
    CHECK_FALSE(reports());
    CHECK(reader->value()["turned"] == Json(false));
    see("scroll", 3, 100, 1000);
    CHECK(reports());
    CHECK(reader->value()["turned"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "a place that a jump or a search led to is reported after a look of twenty seconds")
{
    SUBCASE("after a jump")
    {
        const auto reader = open();
        see("jump", 3, 0, 400);
        clock.advance(15s);
        // Another width of the pages is no other place.
        see("layout", 3, 0, 300);
        clock.advance(4s);
        CHECK(reader->value()["turned"] == Json(false));
        CHECK_FALSE(std::ranges::contains(asking(), std::string("PUT /api/books/fyr/position")));
        clock.advance(1s);
        CHECK(reader->value()["turned"] == Json(true));
        REQUIRE(reports());
        CHECK(position()["section"] == Json(3));
        CHECK(position()["end"]["character"] == Json(300));
        CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
    }
    SUBCASE("where a search opened the book")
    {
        const auto reader = load(R"({"bookId": "fyr", "place": {"section": 2, "character": 900}})");
        giveFiles();
        hear(R"({"type": "ready"})");
        REQUIRE_FALSE(command("open").isNull());
        see("open", 2, 900, 1400);
        clock.advance(20s);
        REQUIRE(reports());
        CHECK(position()["character"] == Json(900));
    }
}

TEST_CASE_FIXTURE(Fixture, "a look is no reading while nobody sees the pages, nor where the book would count as read")
{
    SUBCASE("while the app is out of sight")
    {
        const auto reader = open();
        see("jump", 3, 0, 400);
        clock.advance(15s);
        (*reader->commands)(WatchCommand::Hide);
        clock.advance(1min);
        CHECK_FALSE(reports());
        (*reader->commands)(WatchCommand::Show);
        clock.advance(5s);
        CHECK(reports());
    }
    SUBCASE("while a panel lies over them")
    {
        const auto reader = open();
        act("books.cover", R"({"covered": true})");
        see("jump", 3, 0, 400);
        clock.advance(1min);
        CHECK_FALSE(reports());
        act("books.cover", R"({"covered": false})");
        clock.advance(20s);
        CHECK(reports());
    }
    SUBCASE("on the last page")
    {
        const auto reader = open();
        see("jump", 3, 600, 1000);
        clock.advance(1min);
        CHECK_FALSE(reports());
        CHECK(reader->value()["turned"] == Json(false));
    }
    SUBCASE("at the back matter")
    {
        backMatter = R"({"section": 3, "character": 300})";
        const auto reader = open();
        see("jump", 3, 0, 400);
        clock.advance(1min);
        CHECK_FALSE(reports());
    }
    SUBCASE("on the last page of the text in front of the back matter")
    {
        backMatter = R"({"section": 3, "character": 300})";
        const auto reader = open();
        see("jump", 3, 0, 300);
        clock.advance(1min);
        CHECK_FALSE(reports());
    }
    SUBCASE("on the last page that a view shows again which had to begin anew")
    {
        const auto reader = open();
        see("jump", 3, 600, 1000);
        hear(R"({"type": "ready"})");
        commands();
        see("open", 3, 600, 1000);
        clock.advance(1min);
        CHECK_FALSE(reports());
    }
}

TEST_CASE_FIXTURE(Fixture, "the way back makes the place before the jump that of the member again")
{
    const auto reader = open();
    SUBCASE("after they have read elsewhere")
    {
        see("turn", 2, 700, 1100);
        see("jump", 3, 0, 400);
        see("turn", 3, 400, 800);
        REQUIRE(reports());
        answer("PUT /api/books/fyr/position", "{}");
        act("books.goBack");
        see("jump", 2, 700, 1100);
        REQUIRE(reports());
        CHECK(position()["character"] == Json(700));
    }
    SUBCASE("and reports nothing where nothing was reported")
    {
        see("jump", 3, 0, 400);
        act("books.goBack");
        see("jump", 2, 200, 700);
        clock.advance(1min);
        CHECK_FALSE(reports());
    }
}

TEST_CASE_FIXTURE(Fixture, "a bookmark and the way back stand at the word that the engine holds on to")
{
    const auto reader = open();
    // The panel beside the pages has made them narrower.
    see("layout", 2, 400, 950, 900);
    call("books.switchBookmark", "{}");
    answer("PUT /api/books/fyr/bookmarks/2/900", R"({"publicId": "b3", "kind": "bookmark", "section": 2, "start": 900, "chapter": "Nordvejen", "progress": 0.475})");
    see("layout", 2, 800, 1300, 900);
    CHECK(reader->value()["bookmark"]["set"] == Json(true));

    see("jump", 3, 0, 400);
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 57\u00a0%"));
    act("books.goBack");
    CHECK(command("go")["to"] == json(R"({"section": 2, "character": 900})"));
}

TEST_CASE_FIXTURE(Fixture, "after a jump its target names the chapter, also where that begins on the second page, and so does the way back to it")
{
    const auto reader = open();
    const auto contents = watch("books.contents");
    see("jump", 2, 700, 1300, 1000);
    CHECK(reader->value()["chapterText"] == Json("Broen"));
    CHECK(reader->value()["placeText"] == Json("Broen, 57\u00a0%"));
    CHECK(contents->value()["current"] == Json(1));
    see("jump", 3, 0, 400);
    CHECK(reader->value()["returnLabel"] == Json("Back to Broen, 57\u00a0%"));
    see("jump", 2, 700, 1300, 1000);
    see("turn", 2, 100, 700);
    see("turn", 2, 700, 1300);
    CHECK(reader->value()["chapterText"] == Json("Nordvejen"));
}

TEST_CASE_FIXTURE(Fixture, "a book of pictures alone has no search, no minutes, and nothing to highlight")
{
    isOfPictures = true;
    const auto reader = load();
    CHECK(reader->value()["offersSearch"] == Json(false));
    giveFiles();
    hear(R"({"type": "ready"})");
    command("open");
    see("open", 2, 0, 1);
    CHECK(reader->value()["chapterText"] == Json("Nordvejen"));
    CHECK(reader->value()["timeLeftText"] == Json(""));
    marks = "[]";
    const auto list = watch("books.marks", R"({"bookId": "fyr", "keys": true})");
    CHECK(list->value()["value"]["message"] == Json("No bookmarks yet. While you read, press the ribbon in the upper bar or the key B."));
}

TEST_CASE_FIXTURE(Fixture, "another size of the text is no reading")
{
    const auto reader = open();
    act("books.press", R"({"key": "zoomIn"})");
    CHECK(command("look")["look"]["size"] == Json(19.8));
    see("layout", 2, 180, 600);
    CHECK_FALSE(reports());
    CHECK(reader->value()["viewHeadings"]["size"] == Json("Text size, 110\u00a0%"));
}

TEST_CASE_FIXTURE(Fixture, "a book of one page is read when it opens there, but not when a search leads to it")
{
    place = "null";
    SUBCASE("opened")
    {
        const auto reader = open();
        see("open", 3, 0, 1000);
        CHECK(reports());
    }
    SUBCASE("looked at")
    {
        const auto reader = open(R"({"bookId": "fyr", "place": {"section": 3, "character": 0}})");
        see("open", 3, 0, 1000);
        CHECK_FALSE(reports());
    }
}

TEST_CASE_FIXTURE(Fixture, "each jump leaves a way back, which is no jump itself")
{
    const auto reader = open();
    CHECK(reader->value()["returnLabel"] == Json(""));
    act("books.goTo", R"({"place": {"section": 1, "character": 0}})");
    CHECK(command("go")["to"] == json(R"({"section": 1, "character": 0})"));
    see("jump", 1, 0, 500);
    see("turn", 1, 500, 1000);
    // The engine jumps by itself for the keys Home and End.
    see("jump", 3, 0, 1000);
    // The share is the one that the lower bar showed there.
    CHECK(reader->value()["returnLabel"] == Json("Back to 25\u00a0%"));

    act("books.goBack");
    CHECK(command("go")["to"] == json(R"({"section": 1, "character": 500})"));
    see("jump", 1, 500, 1000);
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
    act("books.goBack");
    see("jump", 2, 200, 700);
    CHECK(reader->value()["returnLabel"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "a key on the slider passes the pages in sight")
{
    const auto reader = open();
    act("books.goTo", R"({"by": 0.01})");
    CHECK(command("go")["to"]["share"].number() == doctest::Approx(0.425));
    act("books.goTo", R"({"by": 0.2})");
    CHECK(command("go")["to"]["share"].number() == doctest::Approx(0.5));
    act("books.goTo", R"({"by": -0.5})");
    CHECK(command("go")["to"]["share"].number() == doctest::Approx(0));
}

TEST_CASE_FIXTURE(Fixture, "in a book from right to left the next page stands at the left")
{
    rightToLeft = "true";
    const auto reader = open();
    CHECK(reader->value()["leftTurn"] == json(R"({"step": 1, "label": "Next page", "possible": true})"));
    hear(R"({"type": "tap", "zone": "left", "hand": "finger"})");
    CHECK(command("turn")["by"] == Json(1));
}

TEST_CASE_FIXTURE(Fixture, "a tap turns at the edges, and shows the controls in the middle and while the text scrolls")
{
    const auto reader = open();
    hear(R"({"type": "tap", "zone": "left", "hand": "finger"})");
    CHECK(command("turn")["by"] == Json(-1));
    hear(R"({"type": "tap", "zone": "middle", "hand": "finger"})");
    CHECK(reader->value()["taps"] == Json(1));
    act("books.setView", R"({"pages": "scroll"})");
    commands();
    hear(R"({"type": "tap", "zone": "right", "hand": "finger"})");
    CHECK(command("turn").isNull());
    CHECK(reader->value()["taps"] == Json(2));
    hear(R"({"type": "tap", "zone": "middle", "hand": "mouse"})");
    CHECK(reader->value()["taps"] == Json(2));

    // At an edge where nothing follows it is one like any other.
    act("books.setView", R"({"pages": "one"})");
    see("turn", 3, 600, 1000);
    commands();
    hear(R"({"type": "tap", "zone": "right", "hand": "finger"})");
    CHECK(command("turn").isNull());
    CHECK(reader->value()["taps"] == Json(3));
}

TEST_CASE_FIXTURE(Fixture, "one press sets a bookmark at the first words, and the next takes those of the page away")
{
    marks = "[" + std::string(kBookmark) + "]";
    const auto reader = open();
    CHECK(reader->value()["bookmark"] == json(R"({"page": 0, "set": true, "label": "Remove the bookmark"})"));
    CHECK(reader->value()["pages"].at(0)["bookmarked"] == Json(true));
    CHECK(reader->value()["pages"].at(0)["text"] == Json("Det blæste."));
    CHECK(reader->value()["shownText"].string().ends_with(", bookmarked"));

    // Another size of the text shows another first word, whose bookmark would stand beside it.
    see("layout", 2, 280, 600);
    call("books.switchBookmark", "{}");
    CHECK(reader->value()["bookmark"]["set"] == Json(false));
    asked("DELETE /api/books/marks/b1").answer(204);
    clock.settle();
    CHECK(answers.back()->value["message"] == Json("The bookmark in Nordvejen, 32\u00a0% was removed"));
    const Json before = answers.back()->value["restore"];

    call("books.restoreMarks", before.dump().c_str());
    answer("PUT /api/books/fyr/bookmarks/2/300", kBookmark, 200);
    CHECK(answers.back()->value["message"] == Json("The bookmark in Nordvejen, 32\u00a0% is back"));
    CHECK(reader->value()["bookmark"]["set"] == Json(true));

    see("turn", 2, 600, 1100);
    CHECK(reader->value()["bookmark"]["label"] == Json("Bookmark this page"));
    call("books.switchBookmark", "{}");
    CHECK(reader->value()["bookmark"]["set"] == Json(true));
    answer("PUT /api/books/fyr/bookmarks/2/600", R"({"publicId": "b2", "kind": "bookmark", "section": 2, "start": 600, "chapter": "Nordvejen", "progress": 0.4})");
    CHECK(answers.back()->value["message"] == Json("The page is bookmarked"));
    CHECK(answers.back()->value["mark"]["title"] == Json("Nordvejen, 40\u00a0%"));
}

TEST_CASE_FIXTURE(Fixture, "a bookmark that is taken back before the server has it is removed once it has an id")
{
    const auto reader = open();
    call("books.switchBookmark", "{}");
    call("books.switchBookmark", "{}");
    CHECK(reader->value()["bookmark"]["set"] == Json(false));
    CHECK(asking() == std::vector<std::string>{"PUT /api/books/fyr/bookmarks/2/200"});
    // A third press waits for the removal: the server could otherwise take the new one away.
    call("books.switchBookmark", "{}");
    answer("PUT /api/books/fyr/bookmarks/2/200", R"({"publicId": "b9", "kind": "bookmark", "section": 2, "start": 200, "chapter": "Nordvejen", "progress": 0.3})");
    CHECK(asking() == std::vector<std::string>{"DELETE /api/books/marks/b9"});
    asked("DELETE /api/books/marks/b9").answer(204);
    CHECK(asking() == std::vector<std::string>{"PUT /api/books/fyr/bookmarks/2/200"});
    CHECK(reader->value()["bookmark"]["set"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "selected words become a highlight, which the engine draws at once and keeps under one name")
{
    const auto reader = open();
    select(220, 230, "Det blæste", R"("settled": false, "asked": false)");
    CHECK(reader->value()["selection"]["moving"] == Json(true));
    select(220, 230);
    CHECK(reader->value()["selection"]["kind"] == Json("words"));
    CHECK(reader->value()["selection"]["title"] == Json("Nordvejen, 30\u00a0%"));
    CHECK(act("books.selectedText").value["text"] == Json("Det blæste"));
    commands();

    call("books.highlight", R"({"color": "green"})");
    const std::vector<Json> told = commands();
    CHECK(told.front() == json(R"({"type": "select", "passage": null})"));
    const Json drawn = told.back()["marks"].at(0);
    CHECK(drawn["color"] == Json("green"));
    CHECK(reader->value()["selection"].isNull());

    const std::string request = "POST /api/books/fyr/highlights";
    CHECK(asked(request).json() == json(R"({"section": 2, "start": 220, "end": 230, "color": "green", "note": null, "revision": "5f0c"})"));
    asked(request).answer(201, Json::object({{"data", json(kHighlight)}}));
    CHECK(reader->value()["spoken"]["text"] == Json("Highlighted in green"));
    // The same mark, now in the words of the server.
    CHECK(command("marks")["marks"].at(0)["id"] == drawn["id"]);
}

TEST_CASE_FIXTURE(Fixture, "a highlight that is refused selects its words again")
{
    const auto reader = open();
    select(220, 230);
    call("books.highlight", R"({"color": "green"})");
    commands();
    answers.clear();
    asked("POST /api/books/fyr/highlights").answer(409, json(R"({"error": {"message": "A book holds at most 2,000 marks.", "code": "x"}})"));
    CHECK(answers.back().error().message == "A book holds at most 2,000 marks.");
    CHECK(command("select")["passage"] == json(R"({"section": 2, "start": 220, "end": 230})"));
}

TEST_CASE_FIXTURE(Fixture, "a passage that is too long stays selected and says so")
{
    const auto reader = open();
    select(0, 4100, std::string(4001, 'a').c_str());
    CHECK(reader->value()["selection"]["problemText"] == Json("A highlight has at most 4,000 characters. Select less."));
    commands();
    call("books.highlight", R"({"color": "green"})");
    CHECK_FALSE(answers.back());
    CHECK(commands().empty());
}

TEST_CASE_FIXTURE(Fixture, "a pressed highlight opens its bar until something else is pressed, shown or removed")
{
    marks = "[" + std::string(kHighlight) + "]";
    const auto reader = open();
    CHECK(opened["marks"] == json(R"([{"id": "h1", "section": 2, "start": 220, "end": 230, "color": "yellow"}])"));
    const auto press = [&](const char *hand) {
        hear(R"({"type": "mark", "mark": "h1", "box": {"left": 1, "top": 2, "width": 3, "height": 4}, "hand": ")" + std::string(hand) + R"("})");
    };
    press("mouse");
    CHECK(command("choose")["mark"] == Json("h1"));
    CHECK(reader->value()["selection"]["kind"] == Json("highlight"));
    CHECK(reader->value()["selection"]["color"] == Json("yellow"));
    CHECK(reader->value()["selection"]["noteLabel"] == Json("Add a note"));
    CHECK(reader->value()["barAsked"] == Json(0));

    SUBCASE("a press beside it")
    {
        hear(R"({"type": "tap", "zone": "right", "hand": "finger"})");
        CHECK(command("choose")["mark"].isNull());
        CHECK(command("turn").isNull());
    }
    SUBCASE("a turn") { see("turn", 2, 700, 1200); }
    SUBCASE("Escape") { CHECK(act("books.press", R"({"key": "escape"})").value["taken"] == Json(true)); }
    SUBCASE("its removal")
    {
        call("books.removeMark", R"({"bookId": "fyr", "markId": "h1"})");
        CHECK(command("marks")["marks"].empty());
    }
    CHECK(reader->value()["selection"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "Enter asks for the bar once, and Escape goes back step by step")
{
    const auto reader = open();
    CHECK(act("books.press", R"({"key": "escape"})").value["taken"] == Json(false));
    act("books.press", R"({"key": "enter"})");
    CHECK(command("key") == json(R"({"type": "key", "key": "Enter", "shift": false})"));
    hear(R"({"type": "cursor", "word": "Det", "selected": 0})");
    CHECK(reader->value()["wordCursor"] == Json(true));
    CHECK(reader->value()["spoken"]["text"] == Json("Det"));
    act("books.press", R"({"key": "right", "extends": true})");
    CHECK(command("key") == json(R"({"type": "key", "key": "ArrowRight", "shift": true})"));
    select(200, 210);
    hear(R"({"type": "cursor", "word": "blæste", "selected": 2})");
    CHECK(reader->value()["spoken"]["text"] == Json("blæste, 2 words selected"));
    for (int time = 0; time < 2; ++time) select(200, 210, "Det blæste", R"("settled": true, "asked": true)");
    CHECK(reader->value()["barAsked"] == Json(1));

    commands();
    act("books.press", R"({"key": "escape"})");
    CHECK(command("key")["key"] == Json("Escape"));
    hear(R"({"type": "selection", "selected": null})");
    CHECK(reader->value()["wordCursor"] == Json(true));
    act("books.press", R"({"key": "escape"})");
    CHECK(reader->value()["wordCursor"] == Json(false));
    CHECK(act("books.press", R"({"key": "escape"})").value["taken"] == Json(false));
    CHECK(act("books.press", R"({"key": "pageDown", "extends": true})").value["taken"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a note opens beside its number, and leads to its place")
{
    const auto reader = open();
    hear(R"({"type": "note", "from": {"section": 2, "character": 455}, "to": {"section": 3, "character": 80}, "label": "1",
             "content": [[{"text": "Trykt i 1846.", "bold": false, "italic": false, "raised": false}]], "box": {"left": 4, "top": 4, "width": 8, "height": 16}, "hand": "mouse"})");
    CHECK(reader->value()["note"]["title"] == Json("Note 1"));
    CHECK(reader->value()["note"]["paragraphs"].at(0).at(0)["text"] == Json("Trykt i 1846."));
    SUBCASE("closed by a press beside it")
    {
        hear(R"({"type": "tap", "zone": "right", "hand": "finger"})");
        CHECK(command("turn").isNull());
    }
    SUBCASE("closed by Escape") { act("books.press", R"({"key": "escape"})"); }
    SUBCASE("followed")
    {
        act("books.goToNote");
        CHECK(command("go")["to"] == json(R"({"section": 3, "character": 80})"));
    }
    CHECK(reader->value()["note"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "a link jumps inside of the book, and asks before it leaves it")
{
    const auto reader = open();
    const auto press = [&](const char *to) {
        hear(R"({"type": "link", "from": {"section": 2, "character": 455}, "to": )" + std::string(to) + R"(, "label": "x", "box": {}, "hand": "mouse"})");
    };
    press(R"({"section": 3, "element": "t3"})");
    CHECK(command("go")["to"] == json(R"({"section": 3, "element": "t3"})"));
    press(R"({"address": "https://books.baander.app:8443/svovlstikker?side=2"})");
    CHECK(reader->value()["link"]["title"] == Json("Open books.baander.app:8443 in the browser?"));
    CHECK(reader->value()["link"]["address"] == Json("https://books.baander.app:8443/svovlstikker?side=2"));
    act("books.closeLink");
    CHECK(reader->value()["link"].isNull());
    press(R"({"address": "mailto:ghita@baander.app"})");
    CHECK(reader->value()["link"]["title"] == Json("Open ghita@baander.app in the browser?"));
    act("books.closeLink");

    for (const char *address : {R"({"address": "javascript:run"})", R"({"address": "file:///etc/passwd"})", R"({"address": "baander://open"})"}) {
        CAPTURE(address);
        press(address);
        CHECK(reader->value()["link"].isNull());
        CHECK(reader->value()["notice"]["text"] == Json("This link leads to nothing that a browser opens."));
    }
}

TEST_CASE_FIXTURE(Fixture, "a part that fails says so until it is tried again")
{
    const auto reader = open();
    hear(R"({"type": "section", "section": 2, "state": "failed"})");
    CHECK(reader->value()["failedText"] == Json("This part of the book could not be loaded."));
    act("books.retrySections");
    CHECK(reader->value()["failedText"] == Json(""));
    CHECK_FALSE(command("retry").isNull());
}

TEST_CASE_FIXTURE(Fixture, "the finds of a search are drawn, counted and listed with their places")
{
    const auto reader = open();
    const auto search = watch("books.readerSearch");
    CHECK(search->value()["message"] == Json(""));
    act("books.find", R"({"q": " storm "})");
    CHECK(search->value()["loading"] == Json(true));
    asked("GET /api/books/fyr/search?limit=100&page=1&q=storm").answer(200, json(R"({"data": [
        {"section": 2, "words": [[210, 215], [300, 303]], "chapter": "Nordvejen", "progress": 0.3025, "line": [{"text": "storm", "match": true}]},
        {"section": 3, "words": [[5, 10]], "chapter": "Broen", "progress": 0.75, "line": [{"text": "Storm", "match": true}]}],
        "meta": {"total": 2, "last_page": 1}})"));
    clock.settle();
    CHECK(command("finds")["finds"] == json(R"([{"section": 2, "start": 210, "end": 215}, {"section": 2, "start": 300, "end": 303}, {"section": 3, "start": 5, "end": 10}])"));
    CHECK(search->value()["message"] == Json("2 finds"));
    CHECK(search->value()["finds"].at(0)["title"] == Json("Nordvejen, 30\u00a0%"));
    CHECK(search->value()["finds"].at(0)["place"] == json(R"({"section": 2, "character": 210})"));
    CHECK(search->value()["finds"].at(0)["shown"] == Json(true));
    CHECK(search->value()["finds"].at(1)["shown"] == Json(false));
    CHECK(reader->value()["spoken"]["text"] == Json("1 find on these pages"));

    see("jump", 3, 0, 1000);
    clock.settle();
    CHECK(search->value()["finds"].at(1)["shown"] == Json(true));
    act("books.find", R"({"q": ""})");
    CHECK(command("finds")["finds"].empty());
}

TEST_CASE_FIXTURE(Fixture, "the contents follow the chapter in sight")
{
    const auto reader = open();
    const auto contents = watch("books.contents");
    CHECK(contents->value()["current"] == Json(0));
    CHECK(contents->value()["sharesText"] == Json("Begins at"));
    CHECK(contents->value()["rows"].at(1)["shareText"] == Json("50\u00a0%"));
    const std::size_t reports = contents->outcomes.size();
    see("turn", 2, 500, 900);
    clock.settle();
    CHECK(contents->outcomes.size() == reports);
    see("turn", 2, 1000, 1500);
    clock.settle();
    CHECK(contents->value()["current"] == Json(1));
    CHECK(contents->value()["rows"].at(1)["current"] == Json(true));
    CHECK(contents->value()["rows"].at(0)["current"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a view that begins anew shows the pages that were in sight")
{
    const auto reader = open();
    see("turn", 2, 700, 1200);
    hear(R"({"type": "ready"})");
    CHECK(command("open")["at"] == json(R"({"section": 2, "character": 700})"));
}

TEST_CASE_FIXTURE(Fixture, "a file of the open book comes with its type, and any other path is refused without a question to the server")
{
    const auto reader = open();
    call("books.file", R"({"path": "fyr/5f0c/r/3.png"})");
    auto &request = asked("GET /api/books/files/fyr/first/r/3.png");
    request.head(200);
    request.done({.error = HttpError::None, .detail = {}, .body = "picture"});
    CHECK(answers.back()->body == "picture");
    CHECK(answers.back()->bodyType == "image/png");

    for (const char *path : {"fyr/5f0c/../../../user", "fyr/77aa/3.xhtml", "havn/5f0c/3.xhtml", "fyr/5f0c/3.js", "3.xhtml", ""}) {
        CAPTURE(path);
        call("books.file", (R"({"path": ")" + std::string(path) + R"("})").c_str());
        REQUIRE_FALSE(answers.empty());
        CHECK(answers.back().error().status == 404);
        CHECK(asking().empty());
    }
    const Json head = act("books.fileHead", R"({"path": "fyr/5f0c/3.xhtml"})").value;
    CHECK(head["type"] == Json("application/xhtml+xml"));
    CHECK(head["headers"]["Content-Security-Policy"].string().starts_with("default-src 'none';"));
}

TEST_CASE_FIXTURE(Fixture, "the place goes out when the reader closes or goes out of sight")
{
    auto reader = open();
    see("turn", 2, 700, 1200);
    SUBCASE("hidden") { (*reader->commands)(WatchCommand::Hide); }
    SUBCASE("closed") { reader.reset(); }
    CHECK(position()["character"] == Json(700));
}

TEST_CASE_FIXTURE(Fixture, "a place that the server has not heard of survives the end of the app, and the book opens there")
{
    auto reader = open();
    see("turn", 2, 700, 1200);
    Json before;
    SUBCASE("which came before the server had answered")
    {
        (*reader->commands)(WatchCommand::Hide);
        before = position();
    }
    SUBCASE("which came long after the server had gone")
    {
        clock.advance(1s);
        before = position();
        asked("PUT /api/books/fyr/position").fail(HttpError::Unreachable);
        clock.settle();
    }
    CHECK(before["character"] == Json(700));
    // Nothing says goodbye when a system ends an app.
    restart();

    reader = load();
    giveFiles();
    hear(R"({"type": "ready"})");
    CHECK(command("open")["at"] == json(R"({"section": 2, "character": 700})"));
    REQUIRE(reports());
    CHECK(position() == before);
    answer("PUT /api/books/fyr/position", R"({"progress": 0.5, "readAt": null})");

    // The server knows it now, and nothing is left of it here.
    reader.reset();
    restart();
    reader = load();
    giveFiles();
    hear(R"({"type": "ready"})");
    CHECK(command("open")["at"] == json(place));
    CHECK_FALSE(reports());
}

TEST_CASE_FIXTURE(Fixture, "a place that waits here gives way to a later one of the server, and to another text")
{
    auto reader = open();
    see("turn", 2, 700, 1200);
    reader.reset();
    SUBCASE("somebody has read on elsewhere") { updatedAt = '"' + isoTime(clock.loop.wallNow() + 1min) + '"'; }
    SUBCASE("the book has changed") { revision = "77aa"; }
    restart();
    reader = load();
    giveFiles();
    hear(R"({"type": "ready"})");
    CHECK(command("open")["at"] == json(place));
}

TEST_CASE_FIXTURE(Fixture, "a place that waits belongs to its account")
{
    auto reader = open();
    see("turn", 2, 700, 1200);
    reader.reset();
    asked("PUT /api/books/fyr/position").fail(HttpError::Unreachable);
    clock.settle();
    member.become("user_bo");
    member.authenticatedChanged();
    CHECK_FALSE(reports());

    member.become("user_anna");
    member.authenticatedChanged();
    CHECK(reports());
    CHECK(position()["character"] == Json(700));
}

TEST_CASE_FIXTURE(Fixture, "each turn counts for a screen reader, also one whose sentence stays the same")
{
    const auto reader = open();
    const auto count = [&reader] { return reader->value()["shownCount"].integer(); };
    const std::string shown = reader->value()["shownText"].string();
    CHECK(count() == 1);
    see("turn", 2, 701, 701);
    see("turn", 2, 702, 702);
    CHECK(reader->value()["shownText"] == Json(shown));
    CHECK(count() == 3);
    see("jump", 2, 200, 700);
    CHECK(count() == 4);

    // Neither the same words in another layout nor each line of a scroll.
    see("layout", 2, 200, 400);
    see("scroll", 2, 210, 410);
    CHECK(count() == 4);
}

TEST_CASE_FIXTURE(Fixture, "without an open book its operations fail")
{
    call("books.turn", "{}");
    CHECK(answers.back().error().code == "not_possible");
    call("books.switchBookmark", "{}");
    CHECK(answers.back().error().message == "No book is open.");
}

namespace {

/** Three finds in the chapter of section 2, and one in section 3. */
constexpr const char *kFinds = R"([{"section": 2, "words": [[250, 255]], "chapter": "Nordvejen", "progress": 0.31, "line": []},
    {"section": 2, "words": [[900, 905], [910, 915]], "chapter": "Nordvejen", "progress": 0.47, "line": []},
    {"section": 2, "words": [[1500, 1505]], "chapter": "Broen", "progress": 0.62, "line": []},
    {"section": 3, "words": [[20, 25]], "chapter": "Broen", "progress": 0.75, "line": []}])";

struct Searched : Fixture
{
    std::unique_ptr<Watch> openWithFinds()
    {
        auto reader = open();
        call("books.find", R"({"q": "storm"})");
        asked("GET /api/books/fyr/search?limit=100&page=1&q=storm").answer(200, json(R"({"data": )" + std::string(kFinds) + R"(, "meta": {"total": 1204, "last_page": 1}})"));
        clock.settle();
        commands();
        return reader;
    }
    /** The start of each find that the engine marks more strongly. */
    std::vector<std::int64_t> chosen()
    {
        std::vector<std::int64_t> starts;
        for (const Json &find : command("finds")["finds"].items()) {
            if (find["chosen"].boolean()) starts.push_back(find["start"].integer());
        }
        return starts;
    }
    bool step(int by) { return act("books.stepFind", (R"({"step": )" + std::to_string(by) + "}").c_str()).value["stepped"].boolean(); }
};

} // namespace

TEST_CASE_FIXTURE(Searched, "a search leads from find to find, and one way back leads to where it began")
{
    const auto reader = openWithFinds();
    const auto search = watch("books.readerSearch");
    CHECK(reader->value()["findStrip"]["text"] == Json("1,204 finds"));
    // The pages from 200 to 700 have the first one.
    CHECK(step(1));
    CHECK(chosen() == std::vector<std::int64_t>{250});
    see("jump", 2, 200, 700);
    CHECK(reader->value()["returnLabel"] == Json(""));
    CHECK(reader->value()["findStrip"] == json(R"({"text": "1 of 1,204", "hasPrevious": true, "hasNext": true})"));
    CHECK(step(1));
    CHECK(chosen() == std::vector<std::int64_t>{900, 910});
    see("jump", 2, 800, 1200);
    CHECK(step(1));
    see("jump", 2, 1400, 1900);
    CHECK(search->value()["finds"].at(2)["chosen"] == Json(true));
    CHECK(search->value()["finds"].at(1)["chosen"] == Json(false));
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
    act("books.goBack");
    see("jump", 2, 200, 700);
    CHECK(reader->value()["returnLabel"] == Json(""));
    CHECK(reader->value()["findStrip"]["text"] == Json("1,204 finds"));
    CHECK(chosen().empty());
}

TEST_CASE_FIXTURE(Searched, "whoever reads on after a find goes on from what is in sight, and a find of the list is a step")
{
    const auto reader = openWithFinds();
    act("books.goToFind", R"({"index": 2})");
    see("jump", 2, 1400, 1900);
    CHECK(reader->value()["findStrip"]["text"] == Json("3 of 1,204"));
    see("turn", 2, 1900, 2000);
    CHECK(reader->value()["findStrip"]["text"] == Json("1,204 finds"));
    CHECK(step(1));
    see("jump", 3, 0, 500);
    const Json last = reader->value()["findStrip"]["text"];
    CHECK(step(1));
    see("jump", 2, 200, 700);
    CHECK(reader->value()["findStrip"]["text"] == Json("1 of 1,204"));
    CHECK(step(-1));
    see("jump", 3, 0, 500);
    CHECK(reader->value()["findStrip"]["text"] == last);
    // The turn in between was reading, so each of the two has a way back.
    act("books.goBack");
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
}

TEST_CASE_FIXTURE(Searched, "a find is a look, also after a stay at the one before")
{
    const auto reader = openWithFinds();
    step(1);
    step(1);
    see("jump", 2, 800, 1200);
    clock.advance(20s);
    CHECK(reports());
    answer("PUT /api/books/fyr/position", "{}");
    step(1);
    see("jump", 2, 1400, 1900);
    CHECK_FALSE(reports());
    clock.advance(20s);
    CHECK(reports());
}

TEST_CASE_FIXTURE(Searched, "the same words once more lead to the next find, and selected ones are searched in one line")
{
    const auto reader = openWithFinds();
    CHECK(act("books.enterSearch", R"({"q": "storm "})").value["stepped"] == Json(true));
    CHECK(chosen() == std::vector<std::int64_t>{250});
    select(220, 260, "Det  blæste\\nfra nord");
    CHECK(act("books.findSelected").value["words"] == Json("Det blæste fra nord"));
    CHECK(asked("GET /api/books/fyr/search?limit=100&page=1&q=Det%20bl%C3%A6ste%20fra%20nord").isOpen());
    CHECK(reader->value()["selection"].isNull());
    CHECK(command("select")["passage"].isNull());
    CHECK(watch("reader.lastSearches")->value()["words"] == Json::array({"Det blæste fra nord", "storm"}));
}

TEST_CASE_FIXTURE(Fixture, "the way back names the chapter and the share apart, and is forgotten after five turns")
{
    const auto reader = open();
    see("jump", 2, 1200, 1500);
    CHECK(reader->value()["returnStart"] == Json("Back to Nordvejen,"));
    CHECK(reader->value()["returnEnd"] == Json(" 42\u00a0%"));
    for (int turn = 1; turn <= 4; ++turn) see("turn", 2, 1500 + turn * 10, 1510 + turn * 10);
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
    // Another size of the text is no turn.
    see("layout", 2, 1540, 1545);
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
    see("turn", 2, 1550, 1560);
    CHECK(reader->value()["returnLabel"] == Json(""));
    CHECK(reader->value()["returnStart"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "before the first chapter the way back has the share alone")
{
    place = R"({"section": 1, "character": 100})";
    const auto reader = load();
    giveFiles();
    hear(R"({"type": "ready"})");
    command("open");
    see("open", 1, 100, 200);
    see("jump", 2, 1200, 1500);
    CHECK(reader->value()["returnStart"] == Json("Back to 5\u00a0%"));
    CHECK(reader->value()["returnEnd"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "a text that scrolls forgets the way back after five heights of the window")
{
    const auto reader = open();
    see("jump", 2, 1000, 1100);
    // Each line that comes into sight is told.
    for (int line = 1; line <= 49; ++line) see("scroll", 2, 1000 + line * 10, 1100 + line * 10);
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
    see("scroll", 2, 1500, 1600);
    CHECK(reader->value()["returnLabel"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "the end of a book offers the next one of its series that can be read")
{
    backMatter = R"({"section": 3, "character": 900})";
    series = R"("Havnen")";
    const auto reader = open();
    see("turn", 3, 500, 899);
    CHECK(asking() == std::vector<std::string>{});
    CHECK(reader->value()["wayOn"].isNull());
    // The last page of the text, in front of the notes.
    see("turn", 3, 850, 900);
    const char *const request = "GET /api/books?library=shelf&limit=100&series=Havnen&sort=number_asc";
    CHECK(reader->value()["wayOn"].isNull());
    CHECK(reader->value()["wakes"] == Json(1));
    SUBCASE("one follows")
    {
        answer(request, R"([{"publicId": "before", "title": "Strandfogeden", "state": "readable"}, {"publicId": "fyr", "title": "Fyrmesteren", "state": "readable"},
            {"publicId": "broken", "title": "Lodsen", "state": "damaged"}, {"publicId": "ferry", "title": "Færgen", "language": "da", "state": "readable"}])");
        CHECK(reader->value()["wayOn"] == json(R"({"bookId": "ferry", "label": "Next book", "name": "Færgen", "language": "da"})"));
        // It is asked for once, and offered at the end alone.
        see("turn", 3, 500, 899);
        CHECK(reader->value()["wayOn"].isNull());
        see("turn", 3, 850, 900);
        CHECK(reader->value()["wayOn"]["bookId"] == Json("ferry"));
    }
    SUBCASE("none follows")
    {
        answer(request, R"([{"publicId": "ferry", "title": "Færgen", "state": "readable"}, {"publicId": "fyr", "title": "Fyrmesteren", "state": "readable"}])");
        CHECK(reader->value()["wayOn"] == json(R"({"bookId": "", "label": "All books", "name": ""})"));
    }
    SUBCASE("the series is not told")
    {
        asked(request).answer(500);
        CHECK(reader->value()["wayOn"]["label"] == Json("All books"));
    }
}

TEST_CASE_FIXTURE(Fixture, "a book without a series leads to all books, without a question to the server")
{
    const auto reader = open();
    see("turn", 3, 600, 1000);
    CHECK(reader->value()["wayOn"]["label"] == Json("All books"));
    for (const std::string &request : asking()) CHECK_FALSE(request.starts_with("GET /api/books?"));
}

TEST_CASE_FIXTURE(Fixture, "a part that a hand has enlarged leads back to the page before anything else closes")
{
    auto reader = open(R"({"bookId": "fyr", "address": "baander-book://view/", "enlarges": true})");
    CHECK(opened["enlarges"] == Json(true));
    CHECK(reader->value()["enlarged"].isNull());
    hear(R"({"type": "enlarged", "part": "picture"})");
    CHECK(reader->value()["enlarged"] == json(R"({"part": "picture", "label": "Whole page"})"));
    CHECK(reader->value()["spoken"]["text"] == Json("The picture is enlarged"));
    commands();
    SUBCASE("the button") { act("books.shrink"); }
    SUBCASE("Escape") { CHECK(act("books.press", R"({"key": "escape"})").value["taken"] == Json(true)); }
    CHECK(command("key") == json(R"({"type": "key", "key": "Escape", "shift": false})"));
    hear(R"({"type": "enlarged", "part": null})");
    CHECK(reader->value()["enlarged"].isNull());
    act("books.shrink");
    CHECK(commands().empty());
}

TEST_CASE_FIXTURE(Fixture, "an app that has no way out of an enlarged part does not ask for it")
{
    const auto reader = open();
    CHECK(opened["enlarges"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "each of two pages has its own bookmark, and the button in the bar concerns the one that the engine holds on to")
{
    const auto reader = open();
    act("books.resize", R"({"width": 1000, "roomBelow": 0})");
    seePair("jump", 2, 200, 400, 600, 450);
    const auto page = [&](std::size_t index) { return reader->value()["pages"].at(index); };
    CHECK(page(0)["ribbonAtLeft"] == Json(true));
    CHECK(page(1)["ribbonAtLeft"] == Json(false));
    CHECK(page(0)["bookmarkLabel"] == Json("Bookmark the left page"));
    call("books.switchBookmark", "{}");
    CHECK(asked("PUT /api/books/fyr/bookmarks/2/450").isOpen());
    answer("PUT /api/books/fyr/bookmarks/2/450", R"({"publicId": "b9", "kind": "bookmark", "section": 2, "start": 450, "end": null, "text": null, "note": null, "chapter": "Nordvejen", "progress": 0.36})");
    CHECK(page(1)["bookmarked"] == Json(true));
    CHECK(page(1)["bookmarkLabel"] == Json("Remove the bookmark of the right page"));
    CHECK(reader->value()["bookmark"]["set"] == Json(true));
    CHECK(reader->value()["bookmark"]["page"] == Json(1));

    call("books.switchBookmark", R"({"page": 0})");
    CHECK(asked("PUT /api/books/fyr/bookmarks/2/200").isOpen());
    answer("PUT /api/books/fyr/bookmarks/2/200", R"({"publicId": "b8", "kind": "bookmark", "section": 2, "start": 200, "end": null, "text": null, "note": null, "chapter": "Nordvejen", "progress": 0.3})");
    call("books.switchBookmark", R"({"page": 1})");
    CHECK(asking() == std::vector<std::string>{"DELETE /api/books/marks/b9"});
    CHECK(page(0)["bookmarked"] == Json(true));
    CHECK(page(1)["bookmarked"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "the ribbon of a page with a noted bookmark opens that note")
{
    const auto reader = open();
    act("books.resize", R"({"width": 1000, "roomBelow": 0})");
    seePair("jump", 2, 200, 400, 600, 450);
    const auto page = [&](std::size_t index) { return reader->value()["pages"].at(index); };
    call("books.switchBookmark", R"({"page": 0})");
    answer("PUT /api/books/fyr/bookmarks/2/200", R"({"publicId": "b8", "kind": "bookmark", "section": 2, "start": 200, "end": null, "text": null, "note": null, "chapter": "Nordvejen", "progress": 0.3})");
    CHECK(page(0)["noted"].isNull());
    CHECK(page(0)["bookmarkLabel"] == Json("Remove the bookmark of the left page"));
    call("books.changeMark", R"({"bookId": "fyr", "markId": "b8", "note": "Ove"})");
    CHECK(page(0)["bookmarkLabel"] == Json("Edit the note of the left page"));
    CHECK(page(0)["noted"]["markId"] == Json("b8"));
    CHECK(page(0)["noted"]["note"] == Json("Ove"));
    CHECK(page(0)["noted"]["title"] == Json("Nordvejen, 30\u00a0%"));
    CHECK(page(0)["ribbonButton"] == Json(true));
    CHECK(page(1)["ribbonButton"] == Json(true));

    // A page alone leaves its bookmark to the button in the upper bar, until there is a note to open.
    see("jump", 2, 200, 600);
    CHECK(page(0)["bookmarkLabel"] == Json("Edit the note of this page"));
    CHECK(page(0)["ribbonButton"] == Json(true));
    see("turn", 2, 600, 900);
    CHECK(page(0)["ribbonButton"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "the last page of a chapter that stands alone has its ribbon at the outer corner")
{
    const auto reader = open();
    // It is 600 wide at 100.
    act("books.resize", R"({"width": 1400})");
    CHECK(reader->value()["pages"].at(0)["ribbonAtLeft"] == Json(true));
    act("books.resize", R"({"width": 800})");
    CHECK(reader->value()["pages"].at(0)["ribbonAtLeft"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a new bookmark offers its note beside its page, until that is turned")
{
    const auto reader = open();
    call("books.switchBookmark", "{}");
    CHECK(reader->value()["noteOffer"].isNull());
    answer("PUT /api/books/fyr/bookmarks/2/200", R"({"publicId": "b9", "kind": "bookmark", "section": 2, "start": 200, "end": null, "text": null, "note": null, "chapter": "Nordvejen", "progress": 0.3})");
    const Json offer = reader->value()["noteOffer"];
    CHECK(offer["page"] == Json(0));
    CHECK(offer["label"] == Json("Add a note"));
    CHECK(offer["rest"] == Json(8000));
    CHECK(offer["mark"]["title"] == Json("Nordvejen, 30\u00a0%"));
    SUBCASE("a turn") { see("turn", 2, 700, 1200); }
    SUBCASE("the app says that its time is over") { act("books.endNoteOffer"); }
    SUBCASE("the bookmark goes") { call("books.switchBookmark", "{}"); }
    CHECK(reader->value()["noteOffer"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "the words end above the controls of a narrow window")
{
    const auto reader = open();
    commands();
    act("books.resize", R"({"width": 390, "roomBelow": 96})");
    CHECK(command("look")["look"]["roomBelow"] == Json(96));
    act("books.resize", R"({"width": 400, "roomBelow": 96})");
    CHECK(commands().empty());
}

TEST_CASE_FIXTURE(Fixture, "a book is read as printed or in a typeface of the app")
{
    const auto reader = open(R"({"bookId": "fyr", "simpleFont": "Geist", "typefaces": {"serif": "Literata"}})");
    CHECK(reader->value()["viewChoices"]["typeface"].size() == 3);
    CHECK(reader->value()["view"]["typeface"] == Json("printed"));
    act("books.setView", R"({"typeface": "serif"})");
    CHECK(reader->value()["view"]["typeface"] == Json("serif"));
    const Json look = command("look")["look"];
    CHECK(look["simple"] == Json(true));
    CHECK(look["simpleFont"] == Json("Literata, Geist"));
    act("books.setView", R"({"typeface": "printed"})");
    CHECK(command("look")["look"]["simple"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a book that begins with words has no cover to wait for")
{
    const auto reader = load();
    giveFiles();
    hear(R"({"type": "ready"})");
    for (const Json &one : commands()) CHECK(one["type"] != Json("cover"));
}

TEST_CASE_FIXTURE(Fixture, "the small cover stands in for a book that begins with a picture, until it cannot be loaded")
{
    beginning = 1;
    const auto reader = load();
    giveFiles();
    hear(R"({"type": "ready"})");
    CHECK(command("cover")["address"] == Json("baander-book://view/fyr/5f0c/cover"));
    CHECK(act("books.fileHead", R"({"path": "fyr/5f0c/cover"})").value["type"] == Json("image/jpeg"));
    call("books.file", R"({"path": "fyr/5f0c/cover"})");
    auto &request = asked("GET /api/images/c/file?preset=medium");
    SUBCASE("it is there")
    {
        request.head(200);
        request.done({.error = HttpError::None, .detail = {}, .body = "picture"});
        CHECK(answers.back()->body == "picture");
        CHECK(commands().empty());
    }
    SUBCASE("it is not there")
    {
        request.answer(404, json("{}"));
        clock.settle();
        CHECK_FALSE(answers.back());
        const Json cover = command("cover");
        CHECK_FALSE(cover.isNull());
        CHECK(cover["address"].isNull());
    }
}

TEST_CASE_FIXTURE(Fixture, "pictures that fail are tried once under a new address, and a screen reader hears once what became of them")
{
    const auto reader = open();
    const auto spoken = [&reader] { return reader->value()["spoken"]; };
    const std::int64_t before = spoken()["count"].integer();
    hear(R"({"type": "pictures", "loading": 1, "failed": 0})");
    CHECK(spoken()["text"] == Json("Loading the picture…"));
    hear(R"({"type": "pictures", "loading": 0, "failed": 1})");
    CHECK(command("retry").isNull());
    SUBCASE("the server has another address")
    {
        giveFiles("second");
        CHECK_FALSE(command("retry").isNull());
        CHECK(spoken()["count"] == Json(before + 1));
        hear(R"({"type": "pictures", "loading": 1, "failed": 0})");
        hear(R"({"type": "pictures", "loading": 0, "failed": 1})");
        CHECK(spoken()["text"] == Json("The picture could not be loaded."));
        hear(R"({"type": "pictures", "loading": 0, "failed": 1})");
        CHECK(spoken()["count"] == Json(before + 2));
        CHECK(command("retry").isNull());
        CHECK(asking().empty());

        // Others begin anew.
        hear(R"({"type": "pictures", "loading": 0, "failed": 0})");
        hear(R"({"type": "pictures", "loading": 0, "failed": 2})");
        giveFiles("third");
        CHECK_FALSE(command("retry").isNull());
        hear(R"({"type": "pictures", "loading": 0, "failed": 2})");
        CHECK(spoken()["text"] == Json("2 pictures could not be loaded."));
    }
    SUBCASE("the server cannot be reached")
    {
        answer(kFiles, R"({"message": "No."})", 500);
        CHECK(command("retry").isNull());
        CHECK(spoken()["text"] == Json("The picture could not be loaded."));
    }
}

TEST_CASE_FIXTURE(Fixture, "the way back to the first pages names the beginning, and a preface behind them its share")
{
    const auto reader = open();
    see("jump", 1, 0, 1);
    see("jump", 2, 200, 700);
    CHECK(reader->value()["returnLabel"] == Json("Back to the beginning"));
    CHECK(reader->value()["returnStart"] == Json("Back to the beginning"));
    CHECK(reader->value()["returnEnd"] == Json(""));
    see("jump", 1, 100, 400);
    see("jump", 2, 200, 700);
    CHECK(reader->value()["returnLabel"] == Json("Back to 10\u00a0%"));
}

TEST_CASE_FIXTURE(Fixture, "a phrase that was sought is one find, without the same small words beside it")
{
    const auto reader = open();
    const auto search = watch("books.readerSearch");
    act("books.find", R"({"q": "the lamp of the harbour"})");
    asked("GET /api/books/fyr/search?limit=100&page=1&q=the%20lamp%20of%20the%20harbour").answer(200, json(R"({"data": [{"section": 2,
        "words": [[10, 13], [60, 63], [64, 68], [69, 71], [72, 75], [76, 83], [95, 97]], "chapter": "Nordvejen", "progress": 0.3, "line": []}],
        "meta": {"total": 1, "last_page": 1}})"));
    clock.settle();
    CHECK(command("finds")["finds"] == json(R"([{"section": 2, "start": 60, "end": 83}])"));
    CHECK(search->value()["finds"].at(0)["place"] == json(R"({"section": 2, "character": 60})"));
}

TEST_CASE_FIXTURE(Fixture, "the marks of a book leave as one text with their places")
{
    marks = std::string("[") + kHighlight + ", " + kBookmark + "]";
    const auto reader = open();
    CHECK(act("books.marksText").value["text"] == Json("Fyrmesteren\n\nNordvejen, 30\u00a0%\n“Det blæste”\n\nNordvejen, 32\u00a0%, bookmark"));
}

TEST_CASE_FIXTURE(Fixture, "a place of a book that the server did not take is told after three reports in a row")
{
    const auto reader = open();
    see("turn", 2, 700, 1200);
    for (int failure = 1; failure <= 3; ++failure) {
        CHECK(reader->value()["placeProblem"] == Json(""));
        clock.advance(30s);
        asked("PUT /api/books/fyr/position").answer(503);
        clock.settle();
    }
    CHECK(reader->value()["placeProblem"] == Json("Your place could not be saved yet."));
}
TEST_CASE_FIXTURE(Searched, "the way back from finds restores the place that a stay at one of them has replaced")
{
    const auto reader = openWithFinds();
    step(1);
    step(1);
    see("jump", 2, 800, 1200);
    clock.advance(20s);
    CHECK(reports());
    answer("PUT /api/books/fyr/position", "{}");
    step(1);
    see("jump", 2, 1400, 1900);
    act("books.goBack");
    see("jump", 2, 200, 700);
    CHECK(reports());
    CHECK(position()["character"] == Json(200));
}

TEST_CASE_FIXTURE(Fixture, "the way back to pages that were only looked at is a look again, and never calls the book read")
{
    const auto reader = open();
    see("jump", 3, 600, 1000);
    see("jump", 2, 1200, 1500);
    see("turn", 2, 1500, 1900);
    CHECK(reports());
    answer("PUT /api/books/fyr/position", "{}");
    act("books.goBack");
    see("jump", 3, 600, 1000);
    clock.advance(30s);
    CHECK_FALSE(reports());
    act("books.goBack");
    see("jump", 2, 200, 700);
    CHECK(reports());
    CHECK(position()["character"] == Json(200));
}

TEST_CASE_FIXTURE(Fixture, "a look that the way back leads to becomes the place after twenty seconds")
{
    const auto reader = open();
    see("jump", 2, 1200, 1500);
    see("jump", 1, 0, 300);
    act("books.goBack");
    see("jump", 2, 1200, 1500);
    clock.advance(17s);
    CHECK_FALSE(reports());
    clock.advance(1s);
    CHECK(reports());
}

TEST_CASE_FIXTURE(Searched, "other words in a book have a way back of their own")
{
    const auto reader = openWithFinds();
    step(1);
    step(1);
    see("jump", 2, 800, 1200);
    call("books.find", R"({"q": "fyret"})");
    asked("GET /api/books/fyr/search?limit=100&page=1&q=fyret").answer(200, json(R"({"data": )" + std::string(kFinds) + R"(, "meta": {"total": 4, "last_page": 1}})"));
    clock.settle();
    CHECK(reader->value()["findStrip"]["text"] == Json("4 finds"));
    act("books.goToFind", R"({"index": 3})");
    see("jump", 3, 0, 400);
    act("books.goBack");
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
}

TEST_CASE_FIXTURE(Fixture, "the heights that somebody has read on are counted from where another size of the text has led")
{
    const auto reader = open();
    see("jump", 2, 1000, 1100);
    for (int height = 1; height <= 4; ++height) see("scroll", 2, 1000 + height * 100, 1100 + height * 100);
    // The same place in larger type, whose end comes earlier.
    see("layout", 2, 1400, 1440);
    see("scroll", 2, 1430, 1470);
    CHECK(reader->value()["returnLabel"] == Json("Back to Nordvejen, 42\u00a0%"));
    see("scroll", 2, 1440, 1480);
    CHECK(reader->value()["returnLabel"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "the offer of a note does not come back with its page")
{
    const auto reader = open();
    call("books.switchBookmark", "{}");
    answer("PUT /api/books/fyr/bookmarks/2/200", R"({"publicId": "b9", "kind": "bookmark", "section": 2, "start": 200, "end": null, "text": null, "note": null, "chapter": "Nordvejen", "progress": 0.3})");
    hear(R"({"type": "enlarged", "part": "picture"})");
    CHECK(reader->value()["noteOffer"].isNull());
    hear(R"({"type": "enlarged", "part": null})");
    CHECK(reader->value()["noteOffer"]["label"] == Json("Add a note"));
    see("turn", 2, 700, 1200);
    see("turn", 2, 200, 700);
    CHECK(reader->value()["noteOffer"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "what is enlarged is no look at the place")
{
    const auto reader = open();
    see("jump", 2, 1200, 1500);
    clock.advance(10s);
    hear(R"({"type": "enlarged", "part": "picture"})");
    clock.advance(30s);
    CHECK_FALSE(reports());
    hear(R"({"type": "enlarged", "part": null})");
    clock.advance(20s);
    CHECK(reports());
}

TEST_CASE_FIXTURE(Fixture, "a section that only a link leads to is not the end of the book, and a tap still turns there")
{
    isLastLinked = true;
    const auto reader = open();
    see("jump", 3, 0, 1000);
    CHECK(reader->value()["share"] == Json(1));
    CHECK(reader->value()["rightTurn"]["possible"] == Json(true));
    CHECK(reader->value()["leftTurn"]["possible"] == Json(true));
    CHECK(reader->value()["wakes"] == Json(0));
    CHECK(reader->value()["wayOn"].isNull());
    commands();
    hear(R"({"type": "tap", "zone": "right", "hand": "finger"})");
    CHECK(command("turn")["by"] == Json(1));
    CHECK(reader->value()["taps"] == Json(0));
}
