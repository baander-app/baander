#include "app/reading_fixture.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture : test::ReadingFixture
{
    /** An issue of 64 upright pages with these finds in this order of the server, open at page 12. */
    std::unique_ptr<Watch> openWithFinds(const char *pages = R"([{"page": 40, "line": []}, {"page": 9, "line": []}, {"page": 21, "line": []}])",
                                         const char *stage = test::kNarrow)
    {
        hasText = "true";
        auto reader = open(64, "12", stage);
        find("harbour", pages);
        return reader;
    }
    void find(const std::string &words, const char *pages)
    {
        call("reading.find", (R"({"q": ")" + words + R"("})").c_str());
        answer("GET /api/reading/issues/winter/search?q=" + words, (R"({"total": 3, "pages": )" + std::string(pages) + "}").c_str());
    }
    bool step(int by) { return call("reading.stepFind", (R"({"step": )" + std::to_string(by) + "}").c_str())->value["stepped"].boolean(); }
    void scrollTo(double top) { call("reading.scrolled", (R"({"left": 0, "top": )" + std::to_string(top) + "}").c_str()); }
    /** The words of a page that has no picture yet are asked for while it is read as text. */
    void giveWords(int page, const char *words, const std::string &query = {})
    {
        answer("GET /api/reading/issues/winter/pages/" + std::to_string(page) + "/words" + query, words);
    }
};

constexpr const char *kScrolls = R"({"issueId": "winter", "scrolls": true})";

/** The pages in the places of the overview, and 0 for an empty one. */
std::vector<int> placesIn(const Json &overview)
{
    std::vector<int> places;
    for (const Json &place : overview["pages"].items()) places.push_back(static_cast<int>(place["page"].integer(-1)));
    return places;
}

Json strip(const char *text)
{
    return Json::object({{"text", text}, {"hasPrevious", true}, {"hasNext", true}});
}

} // namespace

TEST_CASE_FIXTURE(Fixture, "a search leads from page to page with finds, in the order of the issue, and one way back leads to where it began")
{
    const auto reader = openWithFinds();
    CHECK(reader->value()["issue"]["language"] == Json("da"));
    const auto search = watch("reading.readerSearch");
    CHECK(reader->value()["findStrip"] == strip("3 pages"));
    CHECK(step(1));
    CHECK(reader->value()["page"] == Json(21));
    CHECK(reader->value()["findStrip"] == strip("2 of 3 pages"));
    CHECK(search->value()["pages"].at(2)["chosen"] == Json(true));
    CHECK(search->value()["pages"].at(0)["chosen"] == Json(false));
    CHECK(reader->value()["sheets"].at(1)["pages"].at(0)["findsChosen"] == Json(true));
    CHECK(reader->value()["wakes"] == Json(1));
    CHECK(step(1));
    CHECK(reader->value()["findStrip"] == strip("3 of 3 pages"));
    // Behind the last one the first follows, and before the first one the last.
    CHECK(step(1));
    CHECK(reader->value()["findStrip"] == strip("1 of 3 pages"));
    CHECK(step(-1));
    CHECK(reader->value()["findStrip"] == strip("3 of 3 pages"));
    CHECK(reader->value()["returnPage"] == Json(12));

    // Whoever reads on goes from there.
    call("reading.turn", R"({"step": -1})");
    CHECK(reader->value()["findStrip"] == strip("3 pages"));
    CHECK(search->value()["pages"].at(0)["chosen"] == Json(false));
    CHECK(step(-1));
    CHECK(reader->value()["page"] == Json(21));
}

TEST_CASE_FIXTURE(Fixture, "a page in the list of the finds is a step too, and other words begin without a chosen one")
{
    const auto reader = openWithFinds();
    call("reading.goToFind", R"({"page": 9})");
    CHECK(reader->value()["findStrip"] == strip("1 of 3 pages"));
    CHECK(reader->value()["returnPage"] == Json(12));
    find("library", R"([{"page": 9, "line": []}])");
    CHECK(reader->value()["findStrip"] == strip("1 page"));
    call("reading.find", R"({"q": ""})");
    CHECK(reader->value()["findStrip"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "the same words once more lead to the next find, and others are searched and remembered")
{
    const auto reader = openWithFinds();
    const auto last = watch("reader.lastSearches");
    CHECK(call("reading.enterSearch", R"({"q": " harbour "})")->value["stepped"] == Json(true));
    CHECK(reader->value()["page"] == Json(21));
    CHECK(call("reading.enterSearch", R"({"q": "library"})")->value["stepped"] == Json(false));
    CHECK(asked("GET /api/reading/issues/winter/search?q=library").isOpen());
    CHECK(last->value()["words"] == Json::array({"library", "harbour"}));
    call("reader.forgetSearches");
    CHECK(last->value()["words"] == Json::array());
}

TEST_CASE_FIXTURE(Fixture, "the selected words are searched in one line, and their bar closes")
{
    const auto reader = openWithWords();
    hand("down", point(3400, 1100), true);
    hand("move", point(1400, 2300), true);
    hand("up", point(1400, 2300), true);
    CHECK(selectedText() == "library opens again\nGhita");
    CHECK(call("reading.findSelected")->value["words"] == Json("library opens again Ghita"));
    CHECK(reader->value()["selection"].isNull());
    CHECK(asked("GET /api/reading/issues/winter/search?q=library%20opens%20again%20Ghita").isOpen());
}

TEST_CASE_FIXTURE(Fixture, "a find on an enlarged page comes into sight with its words, unless somebody has moved the page by then")
{
    const auto reader = openWithFinds(R"([{"page": 12, "line": []}, {"page": 13, "line": []}])");
    call("reading.zoom", R"({"factor": 4, "x": 0, "y": 800})");
    const auto top = [&] { return reader->value()["sheets"].at(1)["top"].number(); };
    call("reading.goToFind", R"({"page": 12})");
    const double before = top();
    SUBCASE("it stays where it was")
    {
        givePicture(12);
        giveWords(12, test::kWords, "?q=harbour");
        // The line begins at a tenth of 3200 points, and has 64 above it.
        CHECK(top() == doctest::Approx(-(320 - 64)));
    }
    SUBCASE("a hand was faster")
    {
        hand("down", R"("x": 300, "y": 300)", true);
        hand("move", R"("x": 300, "y": 320)", true);
        const double moved = top();
        CHECK(moved != before);
        givePicture(12);
        giveWords(12, test::kWords, "?q=harbour");
        CHECK(top() == moved);
    }
}

TEST_CASE_FIXTURE(Fixture, "a highlight that a list leads to comes into sight on an enlarged page")
{
    marks = R"([{"publicId": "h1", "kind": "highlight", "page": 30, "note": null, "text": "harbour library", "color": "yellow", "lines": [[2000, 9000, 3900, 9200]]}])";
    const auto reader = open(64, "12");
    call("reading.zoom", R"({"factor": 2, "x": 0, "y": 0})");
    call("reading.goTo", R"({"page": 30, "markId": "h1"})");
    CHECK(reader->value()["page"] == Json(30));
    CHECK(reader->value()["sheets"].at(1)["top"].number() == doctest::Approx(-(0.92 * 1600 - 736)));
}

TEST_CASE_FIXTURE(Fixture, "an enlarged page says so, and the size that is chosen already leads back")
{
    const auto reader = open(64, "12");
    CHECK(reader->value()["zoomText"] == Json(""));
    CHECK(reader->value()["viewHeadings"]["fit"] == Json("Size"));
    call("reading.zoom", R"({"factor": 1.5625, "x": 300, "y": 400})");
    CHECK(reader->value()["zoomText"] == Json("156\u00a0%"));
    CHECK(reader->value()["viewHeadings"]["fit"] == Json("Size, 156\u00a0%"));
    call("reading.setView", R"({"paper": "warm"})");
    CHECK(reader->value()["zoom"] == Json(1.5625));
    call("reading.setView", R"({"fit": "page"})");
    CHECK(reader->value()["zoom"] == Json(1));
}

TEST_CASE_FIXTURE(Fixture, "the photos of an issue are inverted with its paper, which the choice says")
{
    const auto reader = open(64, "12");
    CHECK(reader->value()["viewChoices"]["paper"].at(3) == *Json::parse(R"({"value": "inverted", "label": "Inverted, photos too"})"));
}

TEST_CASE_FIXTURE(Fixture, "pages that scroll stand in one strip, whose place the app tells")
{
    pageSizes = "[[400, 800], [400, 800], [400, 800], [400, 800], [400, 800], [400, 800], [400, 800], [400, 800], [400, 800], [400, 800], [400, 800], [400, 800]]";
    const auto reader = open(12, "6", test::kNarrow, kScrolls);
    call("reading.setView", R"({"layout": "scroll"})");
    CHECK(reader->value()["scroll"] == *Json::parse(R"({"width": 600, "height": 14488, "top": 6040, "left": 0, "orders": 1})"));
    CHECK(reader->value()["viewChoices"]["fit"].isNull());
    CHECK(reader->value()["twoPages"] == Json(false));
    // Four on each side of the one in sight are drawn, each at its place in the strip.
    CHECK(reader->value()["sheets"].size() == 9);
    const Json &shown = reader->value()["sheets"].at(4);
    CHECK(shown["key"] == Json("6"));
    CHECK(shown["side"] == Json(0));
    CHECK(shown["top"] == Json(6040));
    CHECK(shown["width"] == Json(600));
    CHECK(shown["height"] == Json(1200));

    scrollTo(6740);
    CHECK(reader->value()["page"] == Json(6));
    CHECK(reader->value()["sheets"].size() == 10);
    CHECK(reader->value()["shownText"] == Json("Page 6 of 12"));
    CHECK(reader->value()["scroll"]["orders"] == Json(1));
    scrollTo(7000);
    CHECK(reader->value()["shownText"] == Json("Page 7 of 12"));
    pass(1s);
    CHECK(position()["page"] == Json(7));
    call("reading.press", R"({"key": "pageDown"})");
    CHECK(reader->value()["scroll"]["top"] == Json(7680));
    CHECK(reader->value()["scroll"]["orders"] == Json(2));
}

TEST_CASE_FIXTURE(Fixture, "an app that cannot scroll the pages offers no such layout, and turns them for a member who chose it elsewhere")
{
    call("reading.setView", R"({"layout": "scroll"})");
    const auto reader = open(64, "12", test::kWide);
    CHECK(reader->value()["layout"] == Json("automatic"));
    CHECK(reader->value()["scroll"].isNull());
    CHECK(reader->value()["twoPages"] == Json(true));
    CHECK(reader->value()["viewChoices"]["layout"].size() == 3);
    CHECK(reader->value()["viewChoices"]["fit"].size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "words are selected where they stand in the strip")
{
    hasText = "true";
    pageSizes = "[]";
    const auto reader = open(64, "12", test::kNarrow, kScrolls);
    call("reading.setView", R"({"layout": "scroll"})");
    givePicture(12);
    giveWords(12, test::kWords);
    const double top = reader->value()["scroll"]["top"].number();
    scrollTo(top + 50);
    // The second line of the page: its middle lies at 1400 of 849 points.
    const std::string down = std::to_string(0.14 * 849 - 50);
    hand("down", R"("x": 90, "y": )" + down, true);
    hand("move", R"("x": 150, "y": )" + down, true);
    hand("up", R"("x": 150, "y": )" + down, true);
    CHECK(selectedText() == "opens again");
}

TEST_CASE_FIXTURE(Fixture, "a double tap on words fits their column, and zooms to 250 % while they are on their way")
{
    hasText = "true";
    const auto reader = open(64, "12");
    const auto tapTwice = [this](double x, double y) {
        for (int tap = 0; tap < 2; ++tap) {
            hand("down", point(x, y), false);
            hand("up", point(x, y), false);
        }
    };
    tapTwice(2400, 1100);
    CHECK(reader->value()["zoom"] == Json(2.5));
    call("reading.setView", R"({"fit": "page"})");
    givePicture(12);
    giveWords(12, test::kWords);
    pass(1s);
    tapTwice(2400, 1100);
    // Both paragraphs reach from a tenth to 39 hundredths of a page that is 566 points wide.
    CHECK(reader->value()["zoom"].number() == doctest::Approx(552 / (0.29 * 800 * 210 / 297)));
}

TEST_CASE_FIXTURE(Fixture, "the words of a page are read as text in its place, without its picture")
{
    hasText = "true";
    const auto reader = open(64, "12");
    CHECK(reader->value()["offersText"] == Json(true));
    CHECK(reader->value()["text"].isNull());
    call("reading.readAsText", R"({"on": true})");
    CHECK(reader->value()["text"]["pages"].at(0) == *Json::parse(R"({"page": 12, "title": "Page 12", "paragraphs": [], "findsChosen": false, "message": "Loading the words…"})"));
    giveWords(12, test::kWords);
    CHECK(reader->value()["text"]["pages"].at(0)["paragraphs"] == *Json::parse(R"([
        {"headline": false, "pieces": [{"text": "The ", "match": false}, {"text": "harbour library", "match": true}, {"text": " opens again", "match": false}]},
        {"headline": false, "pieces": [{"text": "Ghita was there", "match": false}]}])"));
    // Nobody has stepped to these finds.
    CHECK(reader->value()["text"]["pages"].at(0)["findsChosen"] == Json(false));
    CHECK(reader->value()["text"]["size"] == Json(18));
    CHECK(reader->value()["text"]["message"] == Json(""));
    call("reading.readAsText", R"({"on": false})");
    CHECK(reader->value()["text"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "a key moves the text, and turns at its ends")
{
    hasText = "true";
    const auto reader = open(64, "12");
    call("reading.readAsText");
    const auto by = [this](const char *parameters) { return call("reading.press", parameters)->value["textBy"]; };
    CHECK(by(R"({"key": "down"})") == Json(0.25));
    CHECK(by(R"({"key": "up"})") == Json(-0.25));
    CHECK(by(R"({"key": "pageDown"})") == Json(0.85));
    CHECK(by(R"({"key": "pageUp"})") == Json(-0.85));
    CHECK(reader->value()["page"] == Json(12));
    CHECK(by(R"({"key": "pageDown", "atEnd": true})") == Json(0));
    CHECK(reader->value()["page"] == Json(13));
    by(R"({"key": "pageUp", "atStart": true})");
    by(R"({"key": "left"})");
    CHECK(reader->value()["page"] == Json(11));
    by(R"({"key": "end"})");
    CHECK(reader->value()["page"] == Json(64));
    // Words are selected on a picture alone.
    CHECK(call("reading.press", R"({"key": "enter"})")->value["taken"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "text has the size of the books, which its choices and the keys change while the page behind it stays as it is")
{
    hasText = "true";
    const auto reader = open(64, "12");
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 400})");
    call("reading.readAsText");
    const auto text = [&reader]() -> const Json & { return reader->value()["text"]; };
    CHECK(text()["sizeHeading"] == Json("Text size, 100\u00a0%"));
    CHECK(text()["sizeSteps"] == *Json::parse(R"([{"size": 110, "label": "Larger", "possible": true}, {"size": 90, "label": "Smaller", "possible": true},
        {"size": 100, "label": "Back to 100\u00a0%", "possible": false}])"));
    CHECK(reader->value()["viewChoices"]["fit"].isNull());
    // As `books.setView` does.
    habits->bookViews.choose(Json::object({{"size", 110}}));
    CHECK(text()["size"].number() == doctest::Approx(19.8));
    CHECK(call("reading.press", R"({"key": "zoomIn"})")->value["taken"] == Json(true));
    CHECK(text()["sizeHeading"] == Json("Text size, 125\u00a0%"));
    call("reading.press", R"({"key": "zoomOut"})");
    CHECK(text()["sizeHeading"] == Json("Text size, 110\u00a0%"));
    call("reading.press", R"({"key": "zoomReset"})");
    CHECK(text()["size"] == Json(18));
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 400})");
    call("reading.switchFit");
    CHECK(reader->value()["fit"] == Json("page"));
    call("reading.readAsText", R"({"on": false})");
    CHECK(reader->value()["zoomText"] == Json("200\u00a0%"));
    CHECK(reader->value()["viewChoices"]["fit"].size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "a finger on the text turns or counts as a tap, and selects no words of the page behind it")
{
    hasText = "true";
    const auto reader = open(64, "12");
    givePicture(12);
    giveWords(12, test::kWords);
    call("reading.readAsText");
    const auto touch = [this](const char *phase, int x, int at) {
        call("reading.touch", (R"({"phase": ")" + std::string(phase) + R"(", "id": 1, "x": )" + std::to_string(x) + R"(, "y": 100, "time": )" + std::to_string(at) + "}").c_str());
    };
    touch("down", 150, 0);
    pass(1s);
    touch("up", 150, 1000);
    CHECK(reader->value()["selection"].isNull());
    CHECK(reader->value()["taps"] == Json(1));
    touch("down", 500, 2000);
    touch("move", 300, 2010);
    touch("up", 100, 2020);
    CHECK(reader->value()["page"] == Json(13));
    giveWords(13, test::kNoWords);
    CHECK(reader->value()["page"] == Json(14));
    touch("down", 10, 3000);
    touch("up", 10, 3010);
    CHECK(reader->value()["page"] == Json(13));
    // A finger that was down when the pages came back means nothing on them.
    touch("down", 300, 4000);
    call("reading.readAsText", R"({"on": false})");
    touch("up", 300, 4010);
    pass(1s);
    CHECK(reader->value()["taps"] == Json(1));
}

TEST_CASE_FIXTURE(Fixture, "Escape leads from the text to the pages, from an enlarged page to the fitted one, and then out of the issue")
{
    hasText = "true";
    const auto reader = open(64, "12");
    const auto escape = [this] { return call("reading.press", R"({"key": "escape"})")->value["taken"].boolean(); };
    CHECK_FALSE(escape());
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 400})");
    call("reading.readAsText");
    CHECK(escape());
    CHECK(reader->value()["text"].isNull());
    CHECK(reader->value()["zoom"] == Json(2));
    CHECK(escape());
    CHECK(reader->value()["zoom"] == Json(1));
    CHECK_FALSE(escape());
}

TEST_CASE_FIXTURE(Fixture, "the page field has both numbers of a pair")
{
    const auto reader = open(64, "20", test::kWide);
    CHECK(reader->value()["pageText"] == Json("20–21"));
    call("reading.goTo", R"({"page": 1})");
    CHECK(reader->value()["pageText"] == Json("1"));
}

TEST_CASE_FIXTURE(Fixture, "each pair is one step of the slider, which names it while it is dragged, and a typed number is still one page")
{
    const auto reader = open(7, "3", test::kWide);
    CHECK(reader->value()["step"] == Json(2));
    CHECK(reader->value()["stepCount"] == Json(4));
    CHECK(call("reading.nameStep", R"({"step": 3})")->value == *Json::parse(R"({"page": 4, "pageText": "4–5", "shownText": "Pages 4 and 5 of 7"})"));
    CHECK(call("reading.nameStep", R"({"step": 1})")->value["pageText"] == Json("1"));
    CHECK(call("reading.nameStep", R"({"step": 99})")->value["pageText"] == Json("6–7"));
    CHECK(reader->value()["page"] == Json(3));

    call("reading.goTo", R"({"step": 4})");
    CHECK(reader->value()["page"] == Json(6));
    CHECK(reader->value()["step"] == Json(4));
    CHECK(reader->value()["returnPage"] == Json(3));
    call("reading.goTo", R"({"page": 5})");
    CHECK(reader->value()["page"] == Json(5));
    CHECK(reader->value()["step"] == Json(3));

    SUBCASE("a page that stands alone is a step")
    {
        call("reading.resize", test::kNarrow);
        CHECK(reader->value()["step"] == Json(5));
        CHECK(reader->value()["stepCount"] == Json(7));
    }
    SUBCASE("the pairs begin with the cover")
    {
        call("reading.shiftPairs");
        CHECK(reader->value()["step"] == Json(3));
        CHECK(reader->value()["pageText"] == Json("5–6"));
        CHECK(reader->value()["stepCount"] == Json(4));
    }
}

TEST_CASE_FIXTURE(Fixture, "the overview has the pages of a pair beside each other, and an empty place beside a page that stands alone")
{
    // The fourth page is a wide one.
    pageSizes = "[[600, 800], [600, 800], [600, 800], [1200, 800], [600, 800], [600, 800], [600, 800]]";
    const auto reader = open(7, "4", test::kWide);
    const auto overview = watch("reading.overview", R"({"issueId": "winter"})");
    CHECK(overview->value()["paired"] == Json(true));
    CHECK(placesIn(overview->value()) == std::vector{0, 1, 2, 3, 4, 0, 5, 6, 7, 0});
    const Json &empty = overview->value()["pages"].at(5);
    CHECK(empty == *Json::parse(R"({"key": "beside-4", "page": 0})"));

    // The page in sight is the same one.
    call("reading.shiftPairs");
    CHECK(reader->value()["pageText"] == Json("4"));
    CHECK(placesIn(overview->value()) == std::vector{1, 2, 3, 0, 4, 0, 5, 6, 7, 0});

    call("reading.resize", test::kNarrow);
    CHECK(overview->value()["paired"] == Json(false));
    CHECK(placesIn(overview->value()) == std::vector{1, 2, 3, 4, 5, 6, 7});
}

TEST_CASE_FIXTURE(Fixture, "the overview has no pairs where the pages scroll")
{
    const auto reader = open(5, "2", test::kWide, kScrolls);
    call("reading.setView", R"({"layout": "scroll"})");
    const auto overview = watch("reading.overview", R"({"issueId": "winter"})");
    CHECK(placesIn(overview->value()) == std::vector{1, 2, 3, 4, 5});
    CHECK(reader->value()["stepCount"] == Json(5));
}

TEST_CASE_FIXTURE(Fixture, "the ribbon of a bookmark with a note opens the note, also of a page that stands alone")
{
    marks = R"([{"publicId": "m11", "kind": "bookmark", "page": 11, "note": "A recipe"}, {"publicId": "m12", "kind": "bookmark", "page": 12, "note": "Ghita Nørby"},
        {"publicId": "m13", "kind": "bookmark", "page": 13, "note": null}])";
    const auto reader = open(64, "12", test::kNarrow, kScrolls);
    CHECK(drawn(*reader, "bookmarkLabel") == Json("Edit the note of page 12"));
    CHECK(drawn(*reader, "ribbonButton") == Json(true));
    const Json noted = drawn(*reader, "noted");
    CHECK(noted["kind"] == Json("bookmark"));
    CHECK(noted["issueId"] == Json("winter"));
    CHECK(noted["page"] == Json(12));
    CHECK(noted["note"] == Json("Ghita Nørby"));
    CHECK(noted["title"] == Json("Page 12"));
    // The button in the upper bar still removes both.
    CHECK(reader->value()["bookmark"]["label"] == Json("Remove the bookmark of page 12"));
    // The page beside it has no button before it is there.
    const Json before = reader->value()["sheets"].at(0)["pages"].at(0);
    CHECK_FALSE(before["noted"].isNull());
    CHECK(before["ribbonButton"] == Json(false));
    const auto overview = watch("reading.overview", R"({"issueId": "winter"})");
    CHECK(pagesWith(overview->value(), "hasNote") == std::vector{11, 12});

    SUBCASE("without a note a page alone leaves it to the upper bar")
    {
        call("reading.turn");
        CHECK(drawn(*reader, "ribbonButton") == Json(false));
        CHECK(drawn(*reader, "noted").isNull());
        CHECK(drawn(*reader, "bookmarkLabel") == Json("Remove the bookmark of page 13"));
    }
    SUBCASE("each page of a pair has one")
    {
        call("reading.resize", test::kWide);
        for (const Json &page : reader->value()["sheets"].at(1)["pages"].items()) CHECK(page["ribbonButton"] == Json(true));
    }
    SUBCASE("pages that scroll have none")
    {
        call("reading.setView", R"({"layout": "scroll"})");
        CHECK(drawn(*reader, "ribbonButton") == Json(false));
        CHECK_FALSE(drawn(*reader, "noted").isNull());
    }
}

TEST_CASE_FIXTURE(Fixture, "a page that is read as text has no button at its ribbon")
{
    hasText = "true";
    marks = R"([{"publicId": "m12", "kind": "bookmark", "page": 12, "note": "Ghita Nørby"}])";
    const auto reader = open(64, "12");
    CHECK(drawn(*reader, "ribbonButton") == Json(true));
    call("reading.readAsText");
    CHECK(drawn(*reader, "ribbonButton") == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a bookmark without a note has the picture of its page in the list, which loads near the rows in sight")
{
    std::string many = R"([{"publicId": "a", "kind": "bookmark", "page": 2, "note": null}, {"publicId": "b", "kind": "bookmark", "page": 4, "note": "A recipe"})";
    for (int page = 6; page <= 60; page += 2) many += R"(, {"publicId": "m)" + std::to_string(page) + R"(", "kind": "bookmark", "page": )" + std::to_string(page) + R"(, "note": null})";
    many += "]";
    marks = many.c_str();
    pageSizes = "[[600, 800], [1200, 800]]";
    const auto reader = open(64, "12");
    auto list = watch("reading.marks", R"({"issueId": "winter"})");
    for (const int page : {12, 13, 14, 15, 16, 11, 10}) givePicture(page);
    CHECK(asking().empty());
    CHECK(list->row(0)["showsPage"] == Json(true));
    CHECK(list->row(0)["aspect"] == Json(1.5));
    CHECK(list->row(0)["picture"] == Json(0));
    CHECK(list->row(1)["showsPage"] == Json(false));

    const auto small = [this] {
        std::vector<std::string> pages;
        while (!asking().empty()) {
            const std::string one = asking().front();
            pages.push_back(one.substr(std::string_view("GET /api/reading/issues/winter/pages/").size()));
            asked(one).answer(200, Json::object());
        }
        return pages;
    };
    using Pages = std::vector<std::string>;
    call("reading.marksSight", R"({"first": 0, "last": 1})");
    CHECK(small() == Pages{"2?width=240", "6?width=240", "8?width=240", "10?width=240", "12?width=240"});
    CHECK(list->row(0)["picture"] == Json(240));
    CHECK(list->row(0)["failed"] == Json(false));
    CHECK(list->row(8)["picture"] == Json(0));
    call("reading.marksSight", R"({"first": 20, "last": 20})");
    CHECK(small() == Pages{"42?width=240", "44?width=240", "40?width=240", "46?width=240", "38?width=240", "48?width=240", "36?width=240", "50?width=240", "34?width=240"});

    // One that loses its note shows its page then.
    call("reading.marksSight", R"({"first": 1, "last": 1})");
    small();
    call("reading.setBookmark", R"({"issueId": "winter", "page": 4, "note": ""})");
    CHECK(list->row(1)["showsPage"] == Json(true));
    CHECK(std::ranges::contains(asking(), std::string("GET /api/reading/issues/winter/pages/4?width=240")));
    list.reset();
    CHECK_FALSE(std::ranges::contains(asking(), std::string("GET /api/reading/issues/winter/pages/4?width=240")));
}

TEST_CASE_FIXTURE(Fixture, "the gestures of a magazine, a comic and a book differ in what two taps, two fingers and a held one do")
{
    const auto handsOn = [this](const char *kind, const char *twoPages = "false") {
        const Json said = call("reader.gestures", (R"({"kind": ")" + std::string(kind) + R"(", "twoPages": )" + twoPages + "}").c_str())->value;
        CHECK(said["title"] == Json("Reading by touch"));
        std::vector<std::string> hands;
        for (const Json &row : said["rows"].items()) {
            CHECK_FALSE(row["effect"].string().empty());
            hands.push_back(row["hand"].string());
        }
        return hands;
    };
    using Hands = std::vector<std::string>;
    const Hands turns{"Tap at the left or right edge", "Swipe", "Tap in the middle"};
    const auto with = [&turns](Hands own) {
        own.insert(own.begin(), turns.begin(), turns.end());
        return own;
    };
    CHECK(handsOn("magazine") == with({"Double tap on a column", "Two fingers apart or together", "Hold a word"}));
    CHECK(handsOn("newspaper") == handsOn("magazine"));
    CHECK(handsOn("comic") == with({"Double tap", "Two fingers apart or together"}));
    CHECK(handsOn("book") == with({"Tap on a picture or a table", "Hold a word"}));
    CHECK(handsOn("pictureBook") == handsOn("comic"));
    // Of a pair each page takes a bookmark at its own corner.
    for (const char *kind : {"magazine", "comic", "book", "pictureBook"}) {
        Hands hands = handsOn(kind);
        hands.push_back("Tap the upper corner of a page");
        CHECK(handsOn(kind, "true") == hands);
    }
}

TEST_CASE_FIXTURE(Fixture, "the text passes over a page without words that a turn has come to, and stays at one that it was opened at or led to")
{
    hasText = "true";
    const auto reader = open(64, "12");
    call("reading.readAsText");
    giveWords(12, test::kNoWords);
    CHECK(reader->value()["page"] == Json(12));
    CHECK(reader->value()["text"]["message"] == Json("This page has no words."));
    call("reading.turn");
    giveWords(13, test::kNoWords);
    CHECK(reader->value()["page"] == Json(14));
    giveWords(14, test::kWords);
    CHECK(reader->value()["page"] == Json(14));
    call("reading.turn", R"({"step": -1})");
    giveWords(13, test::kNoWords);
    giveWords(12, test::kNoWords);
    CHECK(reader->value()["page"] == Json(11));
    call("reading.goTo", R"({"page": 30})");
    giveWords(30, test::kNoWords);
    CHECK(reader->value()["page"] == Json(30));
    CHECK(reader->value()["text"]["message"] == Json("This page has no words."));
}

TEST_CASE_FIXTURE(Fixture, "a turn before the text was opened does not pass over its page")
{
    hasText = "true";
    const auto reader = open(64, "12");
    call("reading.turn");
    call("reading.readAsText");
    giveWords(13, test::kNoWords);
    CHECK(reader->value()["page"] == Json(13));
}

TEST_CASE_FIXTURE(Fixture, "a find is a look of its own, and the way back restores the place that a stay at the one before has replaced")
{
    const auto reader = openWithFinds();
    const char *const report = "PUT /api/reading/issues/winter/position";
    step(1);
    pass(20s);
    pass(1s);
    CHECK(position()["page"] == Json(21));
    answer(report, R"({"page": 21, "readAt": null})");
    step(1);
    pass(2s);
    for (const std::string &request : asking()) CHECK(request != report);
    call("reading.goBack");
    CHECK(reader->value()["page"] == Json(12));
    pass(1s);
    CHECK(position()["page"] == Json(12));
}

TEST_CASE_FIXTURE(Fixture, "the way back to a page that was only looked at is a look again, and never calls the issue read")
{
    const auto reader = open(64, "12");
    const char *const report = "PUT /api/reading/issues/winter/position";
    call("reading.press", R"({"key": "end"})");
    call("reading.goTo", R"({"page": 30})");
    call("reading.turn");
    pass(1s);
    CHECK(position()["page"] == Json(31));
    answer(report, R"({"page": 31, "readAt": null})");
    call("reading.goBack");
    CHECK(reader->value()["page"] == Json(64));
    CHECK(reader->value()["turned"] == Json(false));
    pass(30s);
    for (const std::string &request : asking()) CHECK(request != report);
    // The page before both jumps was the place of the member.
    call("reading.goBack");
    pass(1s);
    CHECK(position()["page"] == Json(12));
}

TEST_CASE_FIXTURE(Fixture, "a look that the way back leads to becomes the place after twenty seconds")
{
    const auto reader = open(64, "12");
    call("reading.goTo", R"({"page": 30})");
    call("reading.goTo", R"({"page": 50})");
    call("reading.goBack");
    pass(19s);
    CHECK(reader->value()["turned"] == Json(false));
    pass(1s);
    CHECK(reader->value()["turned"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "other words have a way back of their own")
{
    const auto reader = openWithFinds();
    step(1);
    find("library", R"([{"page": 30, "line": []}])");
    step(1);
    CHECK(reader->value()["returnPage"] == Json(21));
    call("reading.goBack");
    CHECK(reader->value()["returnPage"] == Json(12));
}

TEST_CASE_FIXTURE(Fixture, "a find of pages that scroll comes into sight with its words, unless somebody has scrolled on")
{
    hasText = "true";
    const auto reader = open(64, "12", R"({"width": 600, "height": 400})", kScrolls);
    call("reading.setView", R"({"layout": "scroll"})");
    find("harbour", R"([{"page": 20, "line": []}])");
    step(1);
    const double top = reader->value()["scroll"]["top"].number();
    const char *const low = R"({"page": 20, "matches": 1, "words": [{"text": "harbour", "box": [1000, 9000, 2000, 9200], "line": 0, "block": 0, "continues": false, "match": 1}]})";
    double expected = 0;
    SUBCASE("it comes into sight") { expected = top + 0.92 * 849 - (400 - 64); }
    SUBCASE("somebody has scrolled on")
    {
        scrollTo(top + 40);
        expected = top + 40;
    }
    givePicture(20);
    giveWords(20, low, "?q=harbour");
    CHECK(reader->value()["scroll"]["top"].number() == doctest::Approx(expected));
}

TEST_CASE_FIXTURE(Fixture, "a step to a find in letters that are too low fills the window with its column, and the way back shows the whole page")
{
    const auto reader = openWithFinds(R"([{"page": 20, "line": []}])");
    step(1);
    CHECK(reader->value()["zoom"] == Json(1));
    givePicture(20);
    // Of a page 800 points high, a line of a thousandth is 8 high.
    const char *const low = R"({"page": 20, "matches": 1, "words": [{"text": "harbour", "box": [1000, 4000, 2000, 4100], "line": 0, "block": 0, "continues": false, "match": 1},
        {"text": "library", "box": [2100, 4000, 3000, 4100], "line": 0, "block": 0, "continues": false, "match": null}]})";
    SUBCASE("the pages are looked at")
    {
        giveWords(20, low, "?q=harbour");
        CHECK(reader->value()["zoom"].number() == doctest::Approx(4));
        CHECK(reader->value()["turned"] == Json(false));
    }
    SUBCASE("they are read as text, where the page that has the find says so")
    {
        call("reading.readAsText");
        giveWords(20, low, "?q=harbour");
        CHECK(reader->value()["zoom"] == Json(1));
        CHECK(reader->value()["text"]["pages"].at(0)["findsChosen"] == Json(true));
    }
    call("reading.goBack");
    CHECK(reader->value()["page"] == Json(12));
    CHECK(reader->value()["zoom"] == Json(1));
}

TEST_CASE_FIXTURE(Fixture, "a page that has only its number and the name of the magazine has no words to read as text")
{
    hasText = "true";
    const auto reader = open(64, "12");
    call("reading.readAsText");
    giveWords(12, test::kWords);
    call("reading.turn");
    giveWords(13, R"({"page": 13, "matches": 0, "words": [{"text": "13", "box": [1000, 9700, 1200, 9780], "line": 0, "block": 0, "continues": false, "match": null}]})");
    // A turn passes over it.
    CHECK(reader->value()["page"] == Json(14));
}

TEST_CASE_FIXTURE(Fixture, "the text takes the place of one page where the pages scroll")
{
    hasText = "true";
    const auto reader = open(64, "12", test::kNarrow, kScrolls);
    call("reading.setView", R"({"layout": "scroll"})");
    call("reading.readAsText");
    CHECK(reader->value()["scroll"].isNull());
    CHECK(reader->value()["layout"] == Json("scroll"));
    CHECK(reader->value()["page"] == Json(12));
    call("reading.readAsText", R"({"on": false})");
    CHECK(reader->value()["scroll"]["top"].number() > 0);
}

TEST_CASE_FIXTURE(Fixture, "a comic and an issue without words offer no text")
{
    SUBCASE("a comic")
    {
        hasText = "true";
        kind = "comic";
    }
    SUBCASE("a magazine") { hasText = "false"; }
    const auto reader = open(64, "12");
    CHECK(reader->value()["offersText"] == Json(false));
    call("reading.readAsText");
    CHECK(reader->value()["text"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "a new bookmark offers its note beside it, until its page is turned")
{
    const auto reader = open(64, "12");
    call("reading.setBookmark", R"({"issueId": "winter", "page": 12})");
    CHECK(reader->value()["noteOffer"].isNull());
    const char *const made = R"({"publicId": "m12", "kind": "bookmark", "page": 12, "note": null})";
    answer("PUT /api/reading/issues/winter/bookmarks/12", made);
    CHECK(reader->value()["noteOffer"] == *Json::parse(R"({"page": 12, "label": "Add a note", "rest": 8000})"));
    SUBCASE("a turn") { call("reading.turn"); }
    SUBCASE("the app says that its time is over") { call("reading.endNoteOffer"); }
    SUBCASE("the bookmark goes") { call("reading.removeMark", R"({"issueId": "winter", "page": 12})"); }
    CHECK(reader->value()["noteOffer"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "a bookmark that is brought back or gets a note offers none")
{
    const auto reader = open(64, "12");
    const char *parameters = R"({"issueId": "winter", "page": 12, "note": "A recipe"})";
    SUBCASE("with a note") {}
    SUBCASE("brought back") { parameters = R"({"issueId": "winter", "page": 12, "restores": true})"; }
    call("reading.setBookmark", parameters);
    answer("PUT /api/reading/issues/winter/bookmarks/12", test::kMark12);
    CHECK(reader->value()["noteOffer"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "each page of a pair says what its own button for the bookmark does")
{
    marks = R"([{"publicId": "m13", "kind": "bookmark", "page": 13, "note": null}])";
    const auto reader = open(64, "12", test::kWide);
    const Json &pair = reader->value()["sheets"].at(1)["pages"];
    CHECK(pair.at(0)["bookmarkLabel"] == Json("Bookmark page 12"));
    CHECK(pair.at(1)["bookmarkLabel"] == Json("Remove the bookmark of page 13"));
}

TEST_CASE_FIXTURE(Fixture, "the marks of an issue leave as one text, each with its place, its passage and its note")
{
    marks = R"([{"publicId": "m2", "kind": "bookmark", "page": 2, "note": null},
        {"publicId": "h4", "kind": "highlight", "page": 4, "text": "The harbour library\nopens again", "color": "yellow", "lines": [], "note": "Ask Ghita Nørby"},
        {"publicId": "m9", "kind": "bookmark", "page": 9, "note": "A recipe"},
        {"publicId": "h9", "kind": "highlight", "page": 9, "text": "two eggs", "color": "blue", "lines": [], "note": null}])";
    const auto reader = open(64, "12");
    CHECK(call("reading.marksText")->value["text"] == Json("Harbour Weekly, 31 December 2026\n\n"
                                                           "Page 2, bookmark\n\n"
                                                           "Page 4\n“The harbour library\nopens again”\nNote: Ask Ghita Nørby\n\n"
                                                           "Page 9, bookmark\nNote: A recipe\n\n"
                                                           "Page 9\n“two eggs”"));
}

TEST_CASE_FIXTURE(Fixture, "the last page of the newest issue says so, and offers all issues of its title")
{
    previous = R"({"publicId": "autumn", "kind": "magazine", "designation": {"date": "2026-10-01"}})";
    SUBCASE("the newest")
    {
        const auto reader = open(64, "63");
        CHECK(reader->value()["titleEnd"].isNull());
        call("reading.turn");
        CHECK(reader->value()["titleEnd"] == *Json::parse(R"({"text": "This is the newest issue.", "label": "All issues", "publicationId": "harbour"})"));
        CHECK(reader->value()["wakes"] == Json(1));
    }
    SUBCASE("one with a next one")
    {
        next = previous;
        const auto reader = open(64, "64");
        CHECK(reader->value()["titleEnd"].isNull());
        CHECK(reader->value()["nextIssue"]["issueId"] == Json("autumn"));
    }
}

TEST_CASE_FIXTURE(Fixture, "a place that the server did not take is told after three reports in a row, until one comes through")
{
    const auto reader = open(64, "12");
    const char *const report = "PUT /api/reading/issues/winter/position";
    call("reading.turn");
    for (int failure = 1; failure <= 3; ++failure) {
        CHECK(reader->value()["placeProblem"] == Json(""));
        pass(30s);
        asked(report).fail(HttpError::Unreachable);
        clock.settle();
    }
    CHECK(reader->value()["placeProblem"] == Json("Your place could not be saved yet."));
    pass(30s);
    answer(report, R"({"page": 13, "readAt": null})");
    CHECK(reader->value()["placeProblem"] == Json(""));
    call("reading.turn");
    pass(1s);
    asked(report).fail(HttpError::Unreachable);
    clock.settle();
    CHECK(reader->value()["placeProblem"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "a title goes on with the issue that was read last, and asks for it only where one was begun")
{
    const char *const last = "GET /api/user/continue-reading?limit=100&page=1";
    SUBCASE("nothing was begun")
    {
        const auto title = watch("reading.begunIssue", R"({"publicationId": "harbour", "startedCount": 0})");
        CHECK(asking().empty());
        CHECK(title->value()["value"]["offer"].isNull());
        CHECK(title->value()["loading"] == Json(false));
    }
    SUBCASE("an issue was begun")
    {
        const auto title = watch("reading.begunIssue", R"({"publicationId": "harbour", "startedCount": 2})");
        answer(last, (R"([{"publicId": "one", "publication": {"publicId": "tales", "title": "Sample Tales"}, "reading": {"page": 3, "readAt": null}}, )"
                      + std::string(test::kIssue) + "]").c_str());
        CHECK(title->value()["value"]["offer"] == *Json::parse(R"({"issueId": "winter", "text": "Continue 31 December 2026, page 12"})"));
    }
    SUBCASE("one without a name of its own")
    {
        const auto title = watch("reading.begunIssue", R"({"publicationId": "tales", "startedCount": 1})");
        answer(last, R"([{"publicId": "one", "publication": {"publicId": "tales", "title": "Sample Tales"}, "designation": {}, "reading": {"page": 3, "readAt": null}}])");
        CHECK(title->value()["value"]["offer"]["text"] == Json("Continue, page 3"));
    }
    SUBCASE("it lies behind the last ones")
    {
        const auto title = watch("reading.begunIssue", R"({"publicationId": "tales", "startedCount": 1})");
        answer(last, (std::string("[") + test::kIssue + "]").c_str());
        CHECK(title->value()["value"]["offer"].isNull());
    }
}

TEST_CASE_FIXTURE(Fixture, "a pointer is told apart from a resting hand, and the side of its turn button and the corner of its page are named")
{
    const auto pointer = [this](double x, double y, int time) {
        return call("reader.pointer", (R"({"corners": [{"page": 22, "x": 100, "y": 48}, {"page": 23, "x": 1100, "y": 48}], "width": 1200, "height": 800, "x": )" + std::to_string(x) + R"(, "y": )" + std::to_string(y) + R"(, "time": )"
                                       + std::to_string(time) + "}").c_str())->value;
    };
    CHECK(pointer(600, 400, 0) == *Json::parse(R"({"wakes": false, "near": "", "corner": null})"));
    CHECK(pointer(1100, 400, 100) == *Json::parse(R"({"wakes": true, "near": "right", "corner": null})"));
    call("reader.pointerLeft");
    CHECK(pointer(20, 400, 200) == *Json::parse(R"({"wakes": false, "near": "left", "corner": null})"));
    CHECK(pointer(1060, 100, 300)["corner"] == Json(23));
    CHECK(call("reader.pointer", R"({"width": 1200, "height": 800, "x": 1060, "y": 100, "time": 400})")->value["corner"].isNull());
}
