#include "baander/client/app/reading_names.h"

#include "baander/client/app/favorite_names.h"

#include "app/signed_in_member.h"
#include "library/live_data_fixture.h"
#include "support/fake_files.h"
#include "support/fake_storage.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

constexpr const char *kNarrow = R"({"width": 600, "height": 800})";
constexpr const char *kWide = R"({"width": 1200, "height": 800})";
/** A bookmark on page 40 and one with a note on page 12, as the server answers. */
constexpr const char *kMark40 = R"({"publicId": "m40", "kind": "bookmark", "page": 40, "note": null})";
constexpr const char *kMark12 = R"({"publicId": "m12", "kind": "bookmark", "page": 12, "note": "Ghita Nørby at the harbour"})";

/** The harbour library / opens again, and in another paragraph: Ghita was there. */
constexpr const char *kWords = R"({"page": 12, "matches": 1, "words": [
    {"text": "The", "box": [1000, 1000, 1900, 1200], "line": 0, "block": 0, "continues": false, "match": null},
    {"text": "harbour", "box": [2000, 1000, 2900, 1200], "line": 0, "block": 0, "continues": false, "match": 1},
    {"text": "library", "box": [3000, 1000, 3900, 1200], "line": 0, "block": 0, "continues": false, "match": 1},
    {"text": "opens", "box": [1000, 1300, 1900, 1500], "line": 1, "block": 0, "continues": false, "match": null},
    {"text": "again", "box": [2000, 1300, 2900, 1500], "line": 1, "block": 0, "continues": false, "match": null},
    {"text": "Ghita", "box": [1000, 2200, 1900, 2400], "line": 2, "block": 1, "continues": false, "match": null},
    {"text": "was", "box": [2000, 2200, 2900, 2400], "line": 2, "block": 1, "continues": false, "match": null},
    {"text": "there", "box": [3000, 2200, 3900, 2400], "line": 2, "block": 1, "continues": false, "match": null}]})";
constexpr const char *kNoWords = R"({"page": 12, "matches": 0, "words": []})";
/** "harbour library" in yellow, as the server answers. */
constexpr const char *kHighlight = R"({"publicId": "h1", "kind": "highlight", "page": 12, "note": null, "text": "harbour library", "color": "yellow",
    "lines": [[2000, 1000, 3900, 1200]]})";

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"catalog", "activity", "marks"};
        addAll();
        goLive();
        clock.settle();
    }

    void addAll()
    {
        const auto favorites = std::make_shared<Favorites>(clock.loop, api);
        addFavoriteNames(names, clock.loop, api, live, favorites);
        addReadingNames(names, clock.loop, member, live, storage, log, favorites);
    }

    struct Watch
    {
        const Json &value() const
        {
            REQUIRE_FALSE(outcomes.empty());
            REQUIRE(outcomes.back());
            return outcomes.back()->value;
        }
        const Json &row(std::size_t index) const { return value()["rows"].at(index); }
        std::vector<NamedOutcome> outcomes;
        std::shared_ptr<Signal<WatchCommand>> commands = std::make_shared<Signal<WatchCommand>>();
        Connection connection;
    };

    std::unique_ptr<Watch> watch(std::string_view name, const char *parameters = "{}")
    {
        auto watch = std::make_unique<Watch>();
        watch->connection = names.watch(name, {.parameters = *Json::parse(parameters), .commands = watch->commands},
                                        [watch = watch.get()](NamedOutcome outcome) { watch->outcomes.push_back(std::move(outcome)); });
        clock.settle();
        return watch;
    }
    /** What came of it, or the failure `waiting` while the server has not answered. */
    const NamedOutcome &call(std::string_view name, const char *parameters = "{}")
    {
        answers.clear();
        calls.push_back(names.call(name, {.parameters = *Json::parse(parameters)}, [this](NamedOutcome outcome) { answers.push_back(std::move(outcome)); }));
        clock.settle();
        return answers.empty() ? waiting : answers.back();
    }

    /** `GET /api/x?y` of every request that waits for its answer. */
    std::vector<std::string> asking()
    {
        clock.settle();
        std::vector<std::string> open;
        for (std::size_t i = 0; i < http.count(); ++i) {
            if (http.at(i).isOpen()) open.push_back(askedBy(http.at(i)));
        }
        return open;
    }
    static std::string askedBy(const test::FakeHttp::Exchange &call)
    {
        return call.request.method + ' ' + call.target().substr(std::string_view("https://music.baander.app").size());
    }
    test::FakeHttp::Exchange &asked(std::string_view request)
    {
        clock.settle();
        for (std::size_t i = http.count(); i-- > 0;) {
            if (http.at(i).isOpen() && askedBy(http.at(i)) == request) return http.at(i);
        }
        FAIL("No open request " << request);
        return http.last();
    }
    void answer(std::string_view request, const char *data, int status = 200)
    {
        asked(request).answer(status, Json::object({{status < 400 ? "data" : "error", *Json::parse(data)}}));
        clock.settle();
    }

    /** The reader of an issue of this many upright pages, on a stage where one stands alone. */
    std::unique_ptr<Watch> open(int pageCount, const char *page, const char *stage = R"({"width": 600, "height": 800})",
                                const char *parameters = R"({"issueId": "winter"})")
    {
        auto reader = watch("reading.reader", parameters);
        CHECK(reader->value()["status"] == Json("opening"));
        REQUIRE(call("reading.resize", stage));
        answer("GET /api/reading/issues/winter", (R"({"publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly", "rightToLeft": )" + std::string(rightToLeft)
            + R"(}, "kind": ")" + kind + R"(", "designation": )" + designation + R"(, "state": "readable", "hasText": )" + std::string(hasText)
            + R"(, "pageSizes": )" + pageSizes + R"(, "canDownload": true,
            "previous": )" + std::string(previous) + R"(, "next": )" + std::string(next) + R"(,
            "reading": {"page": )" + std::string(page) + R"(, "readAt": null}, "pageCount": )" + std::to_string(pageCount) + "}").c_str());
        answer(kMarks, marks);
        CHECK(reader->value()["status"] == Json("reading"));
        return reader;
    }
    /** What was reported of the position last. */
    Json position() { return asked("PUT /api/reading/issues/winter/position").json(); }

    /** Answers that the server has removed the bookmark of this page of the issue. */
    void removed(int page)
    {
        asked("DELETE /api/reading/issues/winter/bookmarks/" + std::to_string(page)).answer(204, Json());
        clock.settle();
        REQUIRE(answers.back());
    }
    /** The pages of the overview that have this member. */
    static std::vector<int> pagesWith(const Json &overview, const char *member)
    {
        std::vector<int> pages;
        for (const Json &page : overview["pages"].items()) {
            if (page[member].boolean() || page[member].integer() > 0) pages.push_back(static_cast<int>(page["page"].integer()));
        }
        return pages;
    }

    /** An issue whose first shown page has these words, which came after its picture. */
    std::unique_ptr<Watch> openWithWords(const char *parameters = R"({"issueId": "winter"})", const char *stage = kNarrow)
    {
        hasText = "true";
        auto reader = open(64, "12", stage, parameters);
        givePicture(12);
        const std::string words = "GET /api/reading/issues/winter/pages/12/words";
        const std::string searched = Json::parse(parameters)->operator[]("q").string();
        answer(searched.empty() ? words : words + "?q=" + searched, kWords);
        return reader;
    }
    void givePicture(int page) { asked("GET /api/reading/issues/winter/pages/" + std::to_string(page) + "?width=1600").answer(200, Json::object()); }
    /** What this member of the shown page has. */
    static Json drawn(const Watch &reader, const char *member)
    {
        for (const Json &sheet : reader.value()["sheets"].items()) {
            if (sheet["side"] == Json(0)) return sheet["pages"].at(0)[member];
        }
        return {};
    }
    /** `"x": …, "y": …` of a point of the shown page in ten-thousandths, when it stands alone in the middle of 600 by 800. */
    static std::string point(double across, double down)
    {
        const double width = 800 * 210.0 / 297.0;
        return "\"x\": " + std::to_string((600 - width) / 2 + across / 10'000 * width) + ", \"y\": " + std::to_string(down / 10'000 * 800);
    }
    void hand(const char *phase, const std::string &at, bool isMouse, int time = 0)
    {
        call("reading.touch", ("{\"phase\": \"" + std::string(phase) + "\", \"id\": 1, " + at + ", \"mouse\": " + (isMouse ? "true" : "false")
                               + ", \"time\": " + std::to_string(time) + "}").c_str());
    }
    /** Selects "harbour library opens" with a mouse. */
    void selectByMouse()
    {
        hand("down", point(2400, 1100), true);
        hand("move", point(3400, 1100), true);
        hand("move", point(1400, 1400), true);
        hand("up", point(1400, 1400), true);
    }
    void press(const char *key, bool extends = false)
    {
        REQUIRE(call("reading.press", (R"({"key": ")" + std::string(key) + R"(", "extends": )" + (extends ? "true}" : "false}")).c_str()));
    }
    std::string selectedText() { return call("reading.selectedText")->value["text"].string(); }

    static constexpr const char *kMarks = "GET /api/reading/issues/winter/marks";
    static constexpr const char *kIssueRead = "GET /api/reading/issues/winter";
    static constexpr const char *kWordsRead = "GET /api/reading/issues/winter/pages/12/words";
    static constexpr const char *kTextRead = "GET /api/reading/issues/winter/pages/12/text";

    /** Of the issue that open() opens. */
    const char *hasText = "false";
    const char *kind = "magazine";
    const char *designation = R"({"date": "2026-12-31"})";
    const char *rightToLeft = "false";
    const char *pageSizes = "[]";
    const char *marks = "[]";
    const char *previous = "null";
    const char *next = "null";
    test::SignedInMember member{api};
    test::FakeStorage storage;
    test::FakeLog log;
    Registry names;
    std::vector<Connection> calls;
    std::vector<NamedOutcome> answers;
    const NamedOutcome waiting = std::unexpected(failure("waiting", ""));
};

constexpr const char *kIssue = R"({"publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly"},
    "designation": {"date": "2026-12-31", "year": 2026}, "state": "readable", "pageCount": 64, "reading": {"page": 12, "readAt": null}})";

} // namespace

TEST_CASE_FIXTURE(Fixture, "the lists of titles and issues come with their words")
{
    const auto titles = watch("reading.publications", R"({"q": "", "limit": 24})");
    answer("GET /api/reading/publications?limit=24&page=1", R"([{"publicId": "harbour", "title": "Harbour Weekly", "issueCount": 2, "unreadCount": 1, "latestIssue": null}])");
    CHECK(titles->row(0)["countsText"] == Json("2 issues, 1 unread"));

    const auto begun = watch("reading.continueReading", R"({"dates": {"day": "d. M. y"}})");
    answer("GET /api/user/continue-reading?limit=50&page=1", (std::string("[") + kIssue + "]").c_str());
    CHECK(begun->row(0)["name"] == Json("31. 12. 2026"));

    const auto years = watch("reading.issuesByYear", R"({"publicationId": "harbour"})");
    answer("GET /api/reading/publications/harbour/issues?limit=50&page=1", (std::string("[") + kIssue + "]").c_str());
    CHECK(years->row(0)["label"] == Json("2026"));
    CHECK(years->row(0)["issues"].at(0)["progressText"] == Json("Page 12 of 64"));

    // The member has read on elsewhere, or a scan has found an issue.
    SUBCASE("a position") { change("activity"); }
    SUBCASE("the catalog") { change("catalog"); }
    pass(1s);
    CHECK(asking().size() == 3);
}

TEST_CASE_FIXTURE(Fixture, "a choice leaves out the title or the issue that it is about")
{
    const auto titles = watch("reading.publications", R"({"library": "press", "q": "ha", "except": "harbour"})");
    answer("GET /api/reading/publications?library=press&limit=50&page=1&q=ha", R"([{"publicId": "harbour", "title": "Harbour Weekly"}, {"publicId": "hall", "title": "Hall Notes"}])");
    CHECK(titles->value()["rows"].size() == 1);
    CHECK(titles->row(0)["publicId"] == Json("hall"));

    const auto issues = watch("reading.issues", R"({"publicationId": "harbour", "except": "winter"})");
    answer("GET /api/reading/publications/harbour/issues?limit=50&page=1", (std::string("[") + kIssue + "]").c_str());
    CHECK(issues->value()["rows"].empty());
}

TEST_CASE_FIXTURE(Fixture, "an issue is joined with others of its kind only")
{
    const auto issues = watch("reading.issues", R"({"publicationId": "tales", "except": "one", "kind": "comic"})");
    answer("GET /api/reading/publications/tales/issues?limit=50&page=1",
           R"([{"publicId": "one", "kind": "comic"}, {"publicId": "two", "kind": "comic"}, {"publicId": "paper", "kind": "magazine"}])");
    REQUIRE(issues->value()["rows"].size() == 1);
    CHECK(issues->row(0)["publicId"] == Json("two"));
}

TEST_CASE_FIXTURE(Fixture, "a title or an issue that is gone says so")
{
    const auto title = watch("reading.publication", R"({"publicationId": "harbour"})");
    answer("GET /api/reading/publications/harbour", R"({"message": "Not found"})", 404);
    CHECK(title->value()["failure"]["message"] == Json("This title is no longer in your libraries."));
    const auto issue = watch("reading.issue", R"({"issueId": "winter"})");
    answer("GET /api/reading/issues/winter", R"({"message": "Not found"})", 404);
    CHECK(issue->value()["failure"]["message"] == Json("This issue is no longer in your libraries."));
}

TEST_CASE_FIXTURE(Fixture, "a read mark is saved and what shows the issue is read again")
{
    const auto begun = watch("reading.continueReading");
    answer("GET /api/user/continue-reading?limit=50&page=1", (std::string("[") + kIssue + "]").c_str());
    call("reading.setRead", R"({"issueId": "winter", "read": true})");
    CHECK(asked("PUT /api/reading/issues/winter/read").json() == *Json::parse(R"({"read": true})"));
    answer("PUT /api/reading/issues/winter/read", R"({"page": null, "readAt": "2026-12-22T12:00:00Z"})");
    REQUIRE(answers.back());
    answer("GET /api/user/continue-reading?limit=50&page=1", "[]");
    CHECK(begun->value()["rows"].empty());

    call("reading.setRead", R"({"issueId": "winter", "read": false})");
    asked("PUT /api/reading/issues/winter/read").answer(500, Json::object());
    CHECK(answers.back().error().message == "Could not mark the issue as unread. Try again.");
}

TEST_CASE_FIXTURE(Fixture, "a corrected date moves the issue to its place")
{
    const auto years = watch("reading.issuesByYear", R"({"publicationId": "harbour"})");
    const std::string list = "GET /api/reading/publications/harbour/issues?limit=50&page=1";
    answer(list, (std::string("[") + kIssue + "]").c_str());
    const auto review = watch("reading.review");
    answer("GET /api/admin/reading/review?limit=50&page=1", "[]");

    call("reading.correctIssue", R"({"issueId": "winter", "designation": {"date": "2026-12-31", "year": 2026}, "fields": {"date": "2027-01-07", "year": "2027"}})");
    CHECK(asked("PATCH /api/admin/reading/issues/winter").json() == *Json::parse(R"({"date": "2027-01-07", "year": 2027})"));
    answer("PATCH /api/admin/reading/issues/winter", kIssue);
    CHECK(answers.back());
    CHECK(asking() == std::vector<std::string>{list, "GET /api/admin/reading/review?limit=50&page=1"});
    answer(list, R"([{"publicId": "winter", "publication": {"title": "Harbour Weekly"}, "designation": {"date": "2027-01-07", "year": 2027}}])");
    CHECK(years->row(0)["label"] == Json("2027"));
    CHECK(years->row(0)["issues"].at(0)["name"] == Json("7 January 2027"));
}

TEST_CASE_FIXTURE(Fixture, "a correction that cannot be right is refused before the server is asked, and a refusal of the server is told")
{
    CHECK(call("reading.correctIssue", R"({"issueId": "winter", "designation": {}, "fields": {"week": "60"}})").error().message == "A week is a number from 1 to 53.");
    CHECK(call("reading.renamePublication", R"({"publicationId": "harbour", "title": "  "})").error().message == "Enter a title.");
    CHECK(call("reading.moveIssue", R"({"issueId": "winter"})").error().message == "Choose a title, or enter a new one.");
    CHECK(asking().empty());

    call("reading.moveIssue", R"({"issueId": "winter", "publication": "elsewhere"})");
    answer("PATCH /api/admin/reading/issues/winter", R"({"message": "The title belongs to another library."})", 422);
    CHECK(answers.back().error().message == "The title belongs to another library.");
    call("reading.joinIssue", R"({"issueId": "winter", "issue": "double"})");
    CHECK(asked("POST /api/admin/reading/issues/winter/join").json() == *Json::parse(R"({"issue": "double"})"));
    asked("POST /api/admin/reading/issues/winter/join").answer(500, Json::object());
    CHECK(answers.back().error().message == "The correction could not be saved. Try again.");
}

TEST_CASE_FIXTURE(Fixture, "each correction goes to its route")
{
    call("reading.renamePublication", R"({"publicationId": "harbour", "title": " Harbour News "})");
    CHECK(asked("PATCH /api/admin/reading/publications/harbour").json() == *Json::parse(R"({"title": "Harbour News"})"));
    call("reading.renamePublication", R"({"publicationId": "tales", "publication": {"title": "Sample Tales", "rightToLeft": false},
        "title": "Sample Tales", "direction": "rightToLeft"})");
    CHECK(asked("PATCH /api/admin/reading/publications/tales").json() == *Json::parse(R"({"rightToLeft": true})"));
    call("reading.correctIssue", R"({"issueId": "tale", "kind": "comic", "designation": {"number": 12, "year": 2019, "name": null}, "fields": {"name": " The Lighthouse "}})");
    CHECK(asked("PATCH /api/admin/reading/issues/tale").json() == *Json::parse(R"({"name": "The Lighthouse"})"));
    call("reading.moveIssue", R"({"issueId": "winter", "newPublicationTitle": " Hall Notes "})");
    CHECK(asked("PATCH /api/admin/reading/issues/winter").json() == *Json::parse(R"({"newPublicationTitle": "Hall Notes"})"));
    call("reading.separateCopy", R"({"issueId": "winter", "copy": "second"})");
    CHECK(asked("POST /api/admin/reading/issues/winter/separate").json() == *Json::parse(R"({"copy": "second"})"));
}

TEST_CASE_FIXTURE(Fixture, "the reader opens where the member stopped and shows the pages around it")
{
    const auto reader = open(64, "12");
    const Json &state = reader->value();
    CHECK(state["page"] == Json(12));
    CHECK(state["shownText"] == Json("Page 12 of 64"));
    CHECK(state["issue"]["fullName"] == Json("Harbour Weekly, 31 December 2026"));
    REQUIRE(state["sheets"].size() == 3);
    CHECK(state["sheets"].at(1)["key"] == Json("12"));
    CHECK(state["sheets"].at(1)["offset"] == Json(0));
    CHECK(state["sheets"].at(2)["offset"] == Json(616));
    CHECK(state["sheets"].at(1)["height"].number() == doctest::Approx(800));

    call("reading.resize", R"({"width": 1200, "height": 800})");
    CHECK(reader->value()["shownText"] == Json("Pages 12 and 13 of 64"));
    CHECK(reader->value()["twoPages"] == Json(true));
    call("reading.shiftPairs");
    CHECK(reader->value()["shownText"] == Json("Pages 11 and 12 of 64"));
    call("reading.press", R"({"key": "right"})");
    CHECK(reader->value()["shownText"] == Json("Pages 13 and 14 of 64"));
    call("reading.goTo", R"({"page": 64})");
    CHECK(reader->value()["after"] == Json(false));
    call("reading.turn", R"({"step": -1})");
    CHECK(reader->value()["shownText"] == Json("Pages 61 and 62 of 64"));
}

TEST_CASE_FIXTURE(Fixture, "a page of the reader has its picture, and the bytes of it are given by name")
{
    const auto reader = open(1, "null");
    CHECK(reader->value()["sheets"].at(0)["pages"].at(0)["picture"] == Json(0));
    auto &request = asked("GET /api/reading/issues/winter/pages/1?width=1600");
    request.head(200, {{"Content-Type", "image/jpeg"}});
    request.done({.error = HttpError::None, .detail = {}, .body = "bytes"});
    CHECK(reader->value()["sheets"].at(0)["pages"].at(0)["picture"] == Json(1600));
    const NamedOutcome picture = call("reading.picture", R"({"issueId": "winter", "page": 1, "width": 1600})");
    REQUIRE(picture);
    CHECK(picture->body == "bytes");
    CHECK(picture->bodyType == "image/jpeg");
    CHECK_FALSE(call("reading.picture", R"({"issueId": "spring", "page": 1, "width": 1600})"));

    // A screen with two pixels for each point, and the page at twice its size.
    call("reading.resize", R"({"width": 600, "height": 800, "pixelRatio": 2})");
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 400})");
    CHECK(asked("GET /api/reading/issues/winter/pages/1?width=2400").isOpen());
}

TEST_CASE_FIXTURE(Fixture, "a page that cannot be shown says why, and can be asked for again")
{
    const auto reader = open(1, "null");
    const auto page = [&reader] { return reader->value()["sheets"].at(0)["pages"].at(0); };
    asked("GET /api/reading/issues/winter/pages/1?width=1600").answer(500, Json::object());
    CHECK(page()["problemText"] == Json("This page could not be loaded."));
    CHECK(page()["mayRetry"] == Json(true));
    CHECK(page()["retryLabel"] == Json("Retry page 1"));
    CHECK(reader->value()["sheets"].at(0)["problemText"] == Json(""));
    call("reading.retryPage", R"({"page": 1})");
    CHECK(page()["problemText"] == Json(""));
    CHECK(page()["retryLabel"] == Json(""));
    asked("GET /api/reading/issues/winter/pages/1?width=1600").answer(409, Json::object({{"reason", "damaged"}}));
    CHECK(page()["problemText"] == Json("Damaged file"));
    CHECK(page()["mayRetry"] == Json(false));
    CHECK(page()["retryLabel"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "two pages that did not come say so once, and are asked for again together")
{
    const auto reader = open(3, "2", kWide);
    const auto sheet = [&reader] { return reader->value()["sheets"].at(1); };
    const auto refuse = [this](int page, int status, const Json &answer = Json::object()) {
        asked("GET /api/reading/issues/winter/pages/" + std::to_string(page) + "?width=1600").answer(status, answer);
    };
    REQUIRE(sheet()["key"] == Json("2-3"));
    refuse(3, 500);
    CHECK(sheet()["problemText"] == Json(""));
    CHECK(sheet()["pages"].at(0)["problemText"] == Json(""));
    CHECK(sheet()["pages"].at(1)["problemText"] == Json("This page could not be loaded."));
    CHECK(sheet()["pages"].at(1)["retryLabel"] == Json("Retry page 3"));

    SUBCASE("with the words for both")
    {
        refuse(2, 500);
        CHECK(sheet()["problemText"] == Json("These pages could not be loaded."));
        CHECK(sheet()["mayRetry"] == Json(true));
        CHECK(sheet()["retryLabel"] == Json("Retry pages 2 and 3"));
        for (const Json &page : sheet()["pages"].items()) CHECK(page["problemText"] == Json(""));

        const std::size_t reports = reader->outcomes.size();
        call("reading.retryShown");
        CHECK(reader->outcomes.size() == reports + 1);
        CHECK(sheet()["problemText"] == Json(""));
        givePicture(2);
        givePicture(3);
        for (const Json &page : sheet()["pages"].items()) CHECK(page["picture"] == Json(1600));
    }
    SUBCASE("with those of the issue")
    {
        call("reading.retryShown");
        refuse(2, 409, Json::object({{"reason", "unavailable"}}));
        refuse(3, 409, Json::object({{"reason", "unavailable"}}));
        CHECK(sheet()["problemText"] == Json("File not available"));
        CHECK(sheet()["mayRetry"] == Json(true));
        for (const Json &page : sheet()["pages"].items()) CHECK(page["problemText"] == Json(""));
    }
}

TEST_CASE_FIXTURE(Fixture, "a page that is being drawn shows its small picture, and without one it says after a second that it is on its way")
{
    const auto reader = open(64, "12");
    call("reading.goTo", R"({"page": 61})");
    const auto page = [&reader](std::size_t sheet) { return reader->value()["sheets"].at(sheet)["pages"].at(0); };
    REQUIRE(page(1)["page"] == Json(61));
    clock.advance(999ms);
    CHECK(page(1)["waitingText"] == Json(""));
    clock.advance(1ms);
    CHECK(page(1)["waitingText"] == Json("Drawing page 61…"));
    for (const std::size_t beside : {0, 2}) CHECK(page(beside)["waitingText"] == Json(""));
    CHECK(page(1)["smallPicture"] == Json(0));

    asked("GET /api/reading/issues/winter/pages/61?width=240").answer(200, Json::object());
    CHECK(page(1)["waitingText"] == Json(""));
    CHECK(page(1)["smallPicture"] == Json(240));
    CHECK(page(1)["picture"] == Json(0));
    givePicture(61);
    CHECK(page(1)["smallPicture"] == Json(0));
    CHECK(page(1)["picture"] == Json(1600));
    // An app may still be showing it while it makes the usual one ready.
    CHECK(call("reading.picture", R"({"issueId": "winter", "page": 61, "width": 240})"));
}

TEST_CASE_FIXTURE(Fixture, "the words of the shown page are there for a screen reader")
{
    const auto reader = watch("reading.reader", R"({"issueId": "winter"})");
    call("reading.resize", R"({"width": 600, "height": 800})");
    answer("GET /api/reading/issues/winter", R"({"state": "readable", "pageCount": 3, "hasText": true, "reading": {"page": null}})");
    answer("GET /api/reading/issues/winter/pages/1/text", R"({"page": 1, "text": "The harbour reads again"})");
    CHECK(reader->value()["sheets"].at(0)["pages"].at(0)["text"] == Json("The harbour reads again"));
    call("reading.turn", R"({"step": 1})");
    CHECK(asked("GET /api/reading/issues/winter/pages/2/text").isOpen());
}

TEST_CASE_FIXTURE(Fixture, "an issue that cannot be opened has a reason, and Retry where the file may come back")
{
    const auto reader = watch("reading.reader", R"({"issueId": "winter"})");
    answer("GET /api/reading/issues/winter", R"({"state": "unavailable", "pageCount": 3, "reading": {}})");
    CHECK(reader->value()["status"] == Json("unreadable"));
    CHECK(reader->value()["message"] == Json("File not available"));
    CHECK(reader->value()["mayRetry"] == Json(true));
    (*reader->commands)(WatchCommand::Retry);
    CHECK(reader->value()["busy"] == Json(true));
    answer("GET /api/reading/issues/winter", R"({"state": "damaged", "pageCount": null, "reading": {}})");
    CHECK(reader->value()["message"] == Json("Damaged file"));
    CHECK(reader->value()["mayRetry"] == Json(false));
    CHECK(call("reading.turn").error().code == "not_possible");
}

TEST_CASE_FIXTURE(Fixture, "an issue that could not be loaded can be asked for again, and one that is gone cannot")
{
    const auto reader = watch("reading.reader", R"({"issueId": "winter"})");
    asked("GET /api/reading/issues/winter").answer(500, Json::object());
    CHECK(reader->value()["status"] == Json("failed"));
    CHECK(reader->value()["message"] == Json("The issue could not be loaded."));
    CHECK(reader->value()["mayRetry"] == Json(true));
    (*reader->commands)(WatchCommand::Retry);
    answer("GET /api/reading/issues/winter", R"({"message": "Not found"})", 404);
    CHECK(reader->value()["message"] == Json("This issue is not in your libraries."));
    CHECK(reader->value()["mayRetry"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "the page is reported a second after the last turn, with the time it was turned at")
{
    const auto reader = open(64, "12");
    clock.advance(5s);
    for (const std::string &request : asking()) CHECK_FALSE(request.starts_with("PUT"));
    const std::string turnedAt = isoTime(clock.loop.wallNow() + 700ms);
    call("reading.turn", R"({"step": 1})");
    clock.advance(700ms);
    call("reading.turn", R"({"step": 1})");
    clock.advance(999ms);
    for (const std::string &request : asking()) CHECK_FALSE(request.starts_with("PUT"));
    clock.advance(1ms);
    CHECK(position() == Json::object({{"page", 14}, {"observedAt", turnedAt}}));
}

TEST_CASE_FIXTURE(Fixture, "leaving the reader reports at once, and an issue that was only opened reports nothing")
{
    auto reader = open(64, "12");
    reader.reset();
    clock.advance(2s);
    CHECK(asking().empty());

    reader = open(64, "12");
    call("reading.turn", R"({"step": 1})");
    SUBCASE("closed") { reader.reset(); }
    SUBCASE("out of sight") { (*reader->commands)(WatchCommand::Hide); }
    CHECK(position()["page"] == Json(13));
}

TEST_CASE_FIXTURE(Fixture, "the last page counts as shown without a turn")
{
    const auto reader = open(1, "null");
    clock.advance(1s);
    CHECK(position()["page"] == Json(1));
}

TEST_CASE_FIXTURE(Fixture, "an issue opened at a page of a search has no position before another page is turned to")
{
    const char *stage = R"({"width": 600, "height": 800})";
    auto reader = open(64, "12", stage, R"({"issueId": "winter", "page": 64})");
    CHECK(reader->value()["page"] == Json(64));
    CHECK(reader->value()["turned"] == Json(false));
    const auto reported = [this] { return std::ranges::any_of(asking(), [](const std::string &request) { return request.starts_with("PUT"); }); };
    clock.advance(2s);
    CHECK_FALSE(reported());
    reader.reset();
    clock.advance(2s);
    CHECK_FALSE(reported());

    reader = open(64, "12", stage, R"({"issueId": "winter", "page": 40})");
    call("reading.resize", R"({"width": 1200, "height": 800})");
    clock.advance(2s);
    CHECK_FALSE(reported());
    call("reading.turn", R"({"step": -1})");
    CHECK(reader->value()["turned"] == Json(true));
    clock.advance(1s);
    CHECK(position()["page"] == Json(38));
}

TEST_CASE_FIXTURE(Fixture, "a page that is no page of the issue opens it where the member stopped, or at its end")
{
    CHECK(open(64, "12", R"({"width": 600, "height": 800})", R"({"issueId": "winter", "page": 0})")->value()["page"] == Json(12));
    CHECK(open(64, "12", R"({"width": 600, "height": 800})", R"({"issueId": "winter", "page": 900})")->value()["page"] == Json(64));
}

TEST_CASE_FIXTURE(Fixture, "a position that could not be sent waits, and goes out later in the order of time")
{
    auto reader = open(64, "12");
    call("reading.turn");
    reader.reset();
    asked("PUT /api/reading/issues/winter/position").fail(HttpError::Unreachable);
    const Json first = http.last().json();
    CHECK(asking().empty());

    reader = watch("reading.reader", R"({"issueId": "spring"})");
    call("reading.resize", R"({"width": 600, "height": 800})");
    answer("GET /api/reading/issues/spring", R"({"state": "readable", "pageCount": 1, "reading": {"page": null}})");
    reader.reset();
    // The older one goes first.
    CHECK(asking() == std::vector<std::string>{"PUT /api/reading/issues/winter/position"});
    asked("PUT /api/reading/issues/winter/position").fail(HttpError::Unreachable);
    pass(30s);
    CHECK(position() == first);
    answer("PUT /api/reading/issues/winter/position", R"({"page": 13, "readAt": null})");
    CHECK(asking() == std::vector<std::string>{"PUT /api/reading/issues/spring/position"});
    // What the server refuses for good does not come back.
    answer("PUT /api/reading/issues/spring/position", R"({"message": "Not found"})", 404);
    pass(1min);
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "a newer page takes the place of the one that waits, and nothing goes out for another account")
{
    const auto reader = open(64, "12");
    call("reading.turn");
    clock.advance(1s);
    auto &sent = asked("PUT /api/reading/issues/winter/position");
    call("reading.turn");
    sent.fail(HttpError::Interrupted);
    clock.advance(1s);
    CHECK(position()["page"] == Json(14));
    asked("PUT /api/reading/issues/winter/position").fail(HttpError::Unreachable);
    member.become("user_bo");
    pass(1min);
    for (const std::string &request : asking()) CHECK_FALSE(request.starts_with("PUT"));
}

TEST_CASE_FIXTURE(Fixture, "a page that the server has not heard of survives the end of the app, and the issue opens there")
{
    auto reader = open(64, "12");
    call("reading.turn");
    reader.reset();
    asked("PUT /api/reading/issues/winter/position").fail(HttpError::Unreachable);
    names = {};
    addAll();
    reader = open(64, "12");
    CHECK(reader->value()["page"] == Json(13));
    clock.advance(1s);
    CHECK(position()["page"] == Json(13));
}

TEST_CASE_FIXTURE(Fixture, "what shows the issue is read again once its position is saved")
{
    const auto details = watch("reading.issue", R"({"issueId": "winter"})");
    answer("GET /api/reading/issues/winter", kIssue);
    auto reader = open(64, "12");
    call("reading.turn");
    reader.reset();
    answer("PUT /api/reading/issues/winter/position", R"({"page": 13, "readAt": null})");
    pass(1s);
    CHECK(asked("GET /api/reading/issues/winter").isOpen());
}

TEST_CASE_FIXTURE(Fixture, "a hand on the pages turns them, and its taps are counted")
{
    const auto reader = open(64, "12");
    const auto finger = [this](const char *phase, int x, int time) {
        call("reading.touch", (R"({"id": 1, "y": 400, "phase": ")" + std::string(phase) + R"(", "x": )" + std::to_string(x) + R"(, "time": )" + std::to_string(time) + "}").c_str());
    };
    finger("down", 500, 0);
    finger("move", 300, 10);
    CHECK(reader->value()["sheets"].at(1)["offset"] == Json(-200));
    finger("up", 300, 200);
    CHECK(reader->value()["page"] == Json(13));
    CHECK(reader->value()["settles"] == Json(true));

    finger("down", 300, 1000);
    finger("up", 300, 1010);
    clock.advance(300ms);
    CHECK(reader->value()["taps"] == Json(1));

    call("reading.wheel", R"({"x": 300, "y": 400, "right": 0, "down": -100, "zooms": true})");
    CHECK(reader->value()["zoom"].number() == doctest::Approx(1.284).epsilon(0.001));
}

TEST_CASE_FIXTURE(Fixture, "the form of a correction is checked without the server")
{
    const NamedOutcome form = call("reading.designationForm", R"({"designation": {"number": 4}, "fields": {"number": "5"}})");
    REQUIRE(form);
    CHECK(form->value["changes"] == *Json::parse(R"({"number": 5})"));
    CHECK(form->value["ready"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "the original file goes to the place that the person chose, and nothing is left of one that did not arrive")
{
    test::FakeFiles files;
    addReadingFileName(names, clock.loop, api, files);
    const auto save = [this] { call("reading.saveFile", R"({"issueId": "winter", "path": "/home/anna/Harbour.pdf"})"); };

    save();
    CHECK(files.open == std::vector<std::string>{"/home/anna/Harbour.pdf"});
    auto &file = asked("GET /api/reading/issues/winter/file");
    CHECK(file.request.sink != nullptr);
    file.head(200);
    file.done({});
    REQUIRE(answers.back());
    CHECK(files.exists("/home/anna/Harbour.pdf"));
    CHECK(files.open.empty());

    save();
    SUBCASE("refused")
    {
        answer("GET /api/reading/issues/winter/file", R"({"message": "Your account may not download."})", 403);
        CHECK(answers.back().error().message == "Your account may not download.");
    }
    SUBCASE("ended") { calls.clear(); }
    CHECK_FALSE(files.exists("/home/anna/Harbour.pdf"));
    CHECK(files.open.empty());

    files.readOnly = true;
    save();
    CHECK(answers.back().error().message == "The file could not be written there.");
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "the words of a search are found on the pages of all issues")
{
    CHECK(watch("reading.search", R"({"q": "  "})")->value()["value"].isNull());
    CHECK(asking().empty());

    const auto found = watch("reading.search", R"({"q": " the harbour "})");
    CHECK(found->value()["loading"] == Json(true));
    answer("GET /api/reading/search?q=the%20harbour", (R"({"total": 312, "issues": [{"issue": )" + std::string(kIssue) + R"(, "pages": [
        {"page": 12, "line": [{"text": "…to ", "match": false}, {"text": "the harbour", "match": true}]}, {"page": 13, "line": []}]}]})").c_str());
    const Json &value = found->value()["value"];
    CHECK(value["message"] == Json("The best 2 of 312 pages. Add a word to find fewer."));
    CHECK(value["issues"].at(0)["issue"]["designationLine"] == Json("31 December 2026"));
    CHECK(value["issues"].at(0)["pages"].at(0)["pageText"] == Json("Page 12"));
    CHECK(value["issues"].at(0)["pages"].at(0)["line"].at(1)["text"] == Json("the harbour"));

    // A scan has found an issue.
    change("catalog");
    pass(1s);
    answer("GET /api/reading/search?q=the%20harbour", R"({"total": 0, "issues": []})");
    CHECK(found->value()["value"]["message"] == Json("No page has these words. Scanned pages are found once the server has read them, and comics are not searched."));
}

TEST_CASE_FIXTURE(Fixture, "a search that failed says so")
{
    const auto found = watch("reading.search", R"({"q": "harbour"})");
    asked("GET /api/reading/search?q=harbour").answer(500, Json::object());
    CHECK(found->value()["failure"]["message"] == Json("The pages could not be searched."));
}

TEST_CASE_FIXTURE(Fixture, "titles and issues are found by name together")
{
    const auto found = watch("search.reading", R"({"q": " harbour ", "issues": 5})");
    const char *titles = "GET /api/reading/publications?limit=12&q=harbour";
    const char *issues = "GET /api/reading/issues?limit=5&q=harbour";
    const auto message = [&found] { return found->value()["value"]["message"].string(); };
    answer(titles, R"([{"publicId": "harbour", "title": "Harbour Weekly", "issueCount": 2, "unreadCount": 1, "latestIssue": null}])");
    CHECK(found->value()["loading"] == Json(true));
    CHECK(message().empty());

    SUBCASE("by the title alone")
    {
        answer(issues, "[]");
        CHECK(found->value()["value"]["titles"].at(0)["countsText"] == Json("2 issues, 1 unread"));
        CHECK(message() == "Add a date, a week, a number or the name of a story to find an issue.");
    }
    SUBCASE("with an issue")
    {
        answer(issues, (std::string("[") + kIssue + "]").c_str());
        CHECK(found->value()["value"]["issues"].at(0)["name"] == Json("31 December 2026"));
        CHECK(message().empty());

        // The member's own mark shows here too.
        call("reading.setRead", R"({"issueId": "winter", "read": true})");
        answer("PUT /api/reading/issues/winter/read", R"({"page": null, "readAt": "2026-12-22T12:00:00Z"})");
        CHECK(asking() == std::vector<std::string>{titles, issues});
    }
    SUBCASE("or one of them fails")
    {
        asked(issues).answer(500, Json::object());
        CHECK(found->value()["failure"]["message"] == Json("Titles and issues could not be searched."));
        CHECK(message().empty());
    }
}

TEST_CASE_FIXTURE(Fixture, "a search by name that finds nothing says so")
{
    const auto found = watch("search.reading", R"({"q": "ferry"})");
    answer("GET /api/reading/publications?limit=12&q=ferry", "[]");
    answer("GET /api/reading/issues?limit=12&q=ferry", "[]");
    CHECK(found->value()["value"]["message"] == Json("No titles or issues for “ferry”."));
}

TEST_CASE_FIXTURE(Fixture, "the open issue is searched, and the entries of its shown pages are marked")
{
    const auto search = watch("reading.readerSearch");
    CHECK(search->value().empty());
    hasText = "true";
    const auto reader = open(64, "12", R"({"width": 1200, "height": 800})");
    CHECK(search->value()["searchable"] == Json(true));
    CHECK(search->value()["words"] == Json(""));

    call("reading.find", R"({"q": " harbour "})");
    CHECK(search->value()["words"] == Json("harbour"));
    CHECK(search->value()["loading"] == Json(true));
    answer("GET /api/reading/issues/winter/search?q=harbour", R"({"total": 3, "pages": [{"page": 3, "line": []}, {"page": 12, "line": []}, {"page": 13, "line": []}]})");
    const auto marks = [&search] {
        Json shown = Json::array();
        for (const Json &page : search->value()["pages"].items()) shown.append(page["shown"]);
        return shown;
    };
    CHECK(search->value()["loading"] == Json(false));
    CHECK(search->value()["message"] == Json("3 pages"));
    CHECK(search->value()["pages"].at(1)["pageText"] == Json("Page 12"));
    CHECK(marks() == Json::array({false, true, true}));
    call("reading.goTo", R"({"page": 3})");
    CHECK(marks() == Json::array({true, false, false}));

    // They are there when the list opens again.
    CHECK(watch("reading.readerSearch")->value()["pages"].size() == 3);
    CHECK(std::ranges::none_of(asking(), [](const std::string &request) { return request.contains("search"); }));
    // Meanwhile the server can have recognized the words of more pages.
    call("reading.find", R"({"q": "harbour"})");
    CHECK(search->value()["loading"] == Json(true));
    const auto &again = asked("GET /api/reading/issues/winter/search?q=harbour");
    call("reading.find", R"({"q": "harbour"})");
    CHECK_FALSE(again.cancelled);
    answer("GET /api/reading/issues/winter/search?q=harbour", R"({"total": 1, "pages": [{"page": 40, "line": []}]})");
    CHECK(search->value()["message"] == Json("1 page"));

    call("reading.find", R"({"q": "ferry"})");
    auto &old = asked("GET /api/reading/issues/winter/search?q=ferry");
    call("reading.find", R"({"q": "quay"})");
    CHECK(old.cancelled);
    CHECK(search->value()["pages"].empty());
    answer("GET /api/reading/issues/winter/search?q=quay", R"({"total": 0, "pages": []})");
    CHECK(search->value()["message"] == Json("No page has these words so far."));
    call("reading.find", R"({"q": ""})");
    CHECK(search->value()["message"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "a search in the open issue that failed is made again with the same words")
{
    hasText = "true";
    const auto search = watch("reading.readerSearch");
    const auto reader = open(64, "12");
    call("reading.find", R"({"q": "harbour"})");
    asked("GET /api/reading/issues/winter/search?q=harbour").answer(500, Json::object());
    clock.settle();
    CHECK(search->value()["failed"] == Json(true));
    CHECK(search->value()["message"] == Json("The pages could not be searched."));
    call("reading.find", R"({"q": "harbour"})");
    CHECK(search->value()["failed"] == Json(false));
    answer("GET /api/reading/issues/winter/search?q=harbour", R"({"total": 1, "pages": [{"page": 3, "line": []}]})");
    CHECK(search->value()["message"] == Json("1 page"));
}

TEST_CASE_FIXTURE(Fixture, "an issue without text says that it cannot be searched")
{
    const auto search = watch("reading.readerSearch");
    const auto reader = watch("reading.reader", R"({"issueId": "winter"})");
    CHECK(search->value().empty());
    answer("GET /api/reading/issues/winter", R"({"state": "readable", "pageCount": 3, "hasText": false, "reading": {"page": null}})");
    CHECK(search->value()["searchable"] == Json(false));
    CHECK(search->value()["message"] == Json("No words of this issue can be searched so far."));
}

TEST_CASE_FIXTURE(Fixture, "an open issue whose first words are recognized can be searched, and nothing else of it changes")
{
    const auto search = watch("reading.readerSearch");
    marks = R"([{"publicId": "m13", "kind": "bookmark", "page": 13, "note": null}])";
    const auto reader = open(64, "12");
    givePicture(12);
    call("reading.turn");
    givePicture(13);
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 400})");
    call("reading.setView", R"({"panel": "bookmarks"})");
    CHECK_FALSE(std::ranges::contains(asking(), kIssueRead));

    change("activity");
    pass(1s);
    CHECK_FALSE(std::ranges::contains(asking(), kIssueRead));
    change("catalog");
    pass(1s);
    CHECK(reader->value()["busy"] == Json(false));
    answer(kIssueRead, R"({"publicId": "winter", "state": "readable", "hasText": false, "pageCount": 64, "reading": {"page": 12}})");
    CHECK(search->value()["searchable"] == Json(false));
    pass(1min);
    CHECK_FALSE(std::ranges::contains(asking(), kIssueRead));

    const Json before = reader->value();
    change("catalog");
    pass(1s);
    // Another device has read on, and an administrator has corrected the title.
    answer(kIssueRead, R"({"publicId": "winter", "publication": {"publicId": "harbour", "title": "Comet Monthly"}, "state": "readable", "hasText": true,
        "pageCount": 3, "reading": {"page": 2}})");
    CHECK(search->value()["searchable"] == Json(true));
    CHECK(search->value()["message"] == Json(""));
    Json expected = before;
    expected.member("issue").set("hasText", true);
    CHECK(reader->value() == expected);
    CHECK(reader->value()["page"] == Json(13));
    CHECK(reader->value()["zoom"] == Json(2));
    CHECK(reader->value()["panel"] == Json("bookmarks"));
    CHECK(reader->value()["bookmark"]["set"] == Json(true));

    answer("GET /api/reading/issues/winter/pages/13/text", R"({"page": 13, "text": "The harbour library"})");
    CHECK(drawn(*reader, "text") == Json("The harbour library"));
    answer("GET /api/reading/issues/winter/pages/13/words", kWords);
    press("enter");
    CHECK(reader->value()["wordCursor"] == Json(true));
    change("catalog");
    pass(1min);
    CHECK_FALSE(std::ranges::contains(asking(), kIssueRead));
}

TEST_CASE_FIXTURE(Fixture, "an open issue without words is not read again out of sight, and a read that fails is repeated")
{
    const auto search = watch("reading.readerSearch");
    const auto reader = open(64, "12", kNarrow, R"({"issueId": "winter", "q": "harbour"})");
    (*reader->commands)(WatchCommand::Hide);
    change("catalog");
    pass(1min);
    CHECK_FALSE(std::ranges::contains(asking(), kIssueRead));
    (*reader->commands)(WatchCommand::Show);
    pass(1s);
    asked(kIssueRead).answer(502, Json::object());
    clock.settle();
    CHECK(reader->value()["status"] == Json("reading"));
    pass(900ms);
    CHECK_FALSE(std::ranges::contains(asking(), kIssueRead));
    pass(200ms);
    answer(kIssueRead, R"({"state": "readable", "hasText": true, "pageCount": 64, "reading": {"page": 12}})");
    // The words that the issue was opened with are looked for now.
    answer("GET /api/reading/issues/winter/search?q=harbour", R"({"total": 1, "pages": [{"page": 12, "line": []}]})");
    CHECK(search->value()["message"] == Json("1 page"));
}

TEST_CASE_FIXTURE(Fixture, "words that are recognized while an issue opens are not missed")
{
    const auto search = watch("reading.readerSearch");
    const auto reader = watch("reading.reader", R"({"issueId": "winter"})");
    auto &first = asked(kIssueRead);
    change("catalog");
    pass(1s);
    first.answer(200, *Json::parse(R"({"data": {"state": "readable", "pageCount": 3, "hasText": false, "reading": {"page": null}}})"));
    pass(1s);
    answer(kIssueRead, R"({"state": "readable", "pageCount": 3, "hasText": true, "reading": {"page": null}})");
    CHECK(search->value()["searchable"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "a bookmark is about the page in the field, also when two pages are shown")
{
    marks = R"([{"publicId": "m41", "kind": "bookmark", "page": 41, "note": null}])";
    const auto reader = open(64, "40", kWide);
    const auto bookmark = [&reader] { return reader->value()["bookmark"]; };
    CHECK(reader->value()["shownText"] == Json("Pages 40 and 41 of 64, page 41 bookmarked"));
    CHECK(bookmark()["page"] == Json(40));
    CHECK(bookmark()["set"] == Json(false));
    CHECK(bookmark()["label"] == Json("Bookmark page 40"));

    call("reading.setBookmark", R"({"issueId": "winter", "page": 40})");
    // Before the server has answered.
    CHECK(bookmark()["set"] == Json(true));
    CHECK(bookmark()["pending"] == Json(true));
    CHECK(bookmark()["label"] == Json("Remove the bookmark of page 40"));
    CHECK(reader->value()["shownText"] == Json("Pages 40 and 41 of 64, both bookmarked"));
    CHECK(asked("PUT /api/reading/issues/winter/bookmarks/40").json() == Json::object());
    answer("PUT /api/reading/issues/winter/bookmarks/40", kMark40);
    REQUIRE(answers.back());
    CHECK(answers.back()->value["message"] == Json("Page 40 is bookmarked"));
    CHECK(bookmark()["pending"] == Json(false));

    const Json pages = reader->value()["sheets"].at(1)["pages"];
    CHECK(pages.at(0)["bookmarked"] == Json(true));
    CHECK(pages.at(0)["label"] == Json("Page 40, bookmarked"));
    call("reading.goTo", R"({"page": 41})");
    CHECK(bookmark()["label"] == Json("Remove the bookmark of page 41"));
}

TEST_CASE_FIXTURE(Fixture, "a bookmark that the server refuses goes back, and the reason is told")
{
    const auto reader = open(64, "40");
    call("reading.setBookmark", R"({"issueId": "winter", "page": 40})");
    CHECK(reader->value()["bookmark"]["set"] == Json(true));
    const auto refuse = [this](int status, const char *error, const char *sentence) {
        answer("PUT /api/reading/issues/winter/bookmarks/40", error, status);
        CHECK(answers.back().error().message == sentence);
    };
    SUBCASE("too many")
    {
        refuse(409, R"({"message": "This issue has as many bookmarks as it can hold. Remove one to add another.", "details": {"reason": "too_many_marks"}})",
               "This issue has as many bookmarks as it can hold. Remove one to add another.");
    }
    SUBCASE("an issue that cannot be read any more")
    {
        refuse(409, R"({"message": "The pages of this issue cannot be read.", "details": {"reason": "damaged"}})", "The pages of this issue cannot be read.");
    }
    SUBCASE("a page that a shorter file does not have") { refuse(422, R"({"message": "The issue has no page 40."})", "The issue has no page 40."); }
    SUBCASE("without a word") { refuse(500, "{}", "Page 40 could not be bookmarked. Try again."); }
    CHECK(reader->value()["bookmark"]["set"] == Json(false));
    // The change may have been made and only its answer lost, so the server is asked what it has.
    answer(kMarks, (std::string("[") + kMark40 + "]").c_str());
    CHECK(reader->value()["bookmark"]["set"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "two quick presses arrive in their order, and what was pressed last is shown meanwhile")
{
    const auto reader = open(64, "40");
    const auto isSet = [&reader] { return reader->value()["bookmark"]["set"]; };
    call("reading.setBookmark", R"({"issueId": "winter", "page": 40})");
    call("reading.removeMark", R"({"issueId": "winter", "page": 40})");
    CHECK(isSet() == Json(false));
    CHECK(std::ranges::none_of(asking(), [](const std::string &request) { return request.starts_with("DELETE"); }));
    answer("PUT /api/reading/issues/winter/bookmarks/40", kMark40);
    CHECK(isSet() == Json(false));
    removed(40);
    CHECK(isSet() == Json(false));
    CHECK(reader->value()["bookmark"]["pending"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "the marks of the issue stand by page, and a removed one can be brought back with its note")
{
    const std::string both = std::string("[") + kMark12 + ", " + kMark40 + "]";
    marks = both.c_str();
    const auto reader = open(64, "40");
    const auto list = watch("reading.marks", R"({"issueId": "winter"})");
    CHECK_FALSE(std::ranges::contains(asking(), kMarks));
    CHECK(list->value()["loading"] == Json(false));
    REQUIRE(list->value()["rows"].size() == 2);
    CHECK(list->row(0)["title"] == Json("Page 12"));
    CHECK(list->row(0)["text"] == Json("Ghita Nørby at the harbour"));
    CHECK(list->row(0)["label"] == Json("Bookmark, page 12, Ghita Nørby at the harbour"));
    CHECK(list->row(0)["shown"] == Json(false));
    CHECK(list->row(1)["markId"] == Json("m40"));
    CHECK(list->row(1)["note"] == Json(""));
    CHECK(list->row(1)["shown"] == Json(true));

    call("reading.removeMark", R"({"issueId": "winter", "markId": "m12"})");
    CHECK(list->value()["rows"].size() == 1);
    removed(12);
    CHECK(answers.back()->value["message"] == Json("The bookmark of page 12 was removed"));
    const Json restore = answers.back()->value["restore"];
    CHECK(restore == *Json::parse(R"({"issueId": "winter", "page": 12, "note": "Ghita Nørby at the harbour", "restores": true})"));

    call("reading.setBookmark", restore.dump().c_str());
    CHECK(list->row(0)["text"] == Json("Ghita Nørby at the harbour"));
    CHECK(asked("PUT /api/reading/issues/winter/bookmarks/12").json() == *Json::parse(R"({"note": "Ghita Nørby at the harbour"})"));
    const Json key = list->row(0)["key"];
    answer("PUT /api/reading/issues/winter/bookmarks/12", kMark12);
    CHECK(answers.back()->value["message"] == Json("Page 12 is bookmarked"));
    CHECK(list->row(0)["key"] == key);

    call("reading.removeMark", R"({"issueId": "winter", "markId": "elsewhere"})");
    CHECK(answers.back().error().message == "This bookmark is no longer there.");
}

TEST_CASE_FIXTURE(Fixture, "a note is written, kept by a bookmark without one, emptied, and refused when it is too long")
{
    marks = R"([{"publicId": "m12", "kind": "bookmark", "page": 12, "note": "Ghita Nørby at the harbour"}])";
    const auto reader = open(64, "12");
    const std::string put = "PUT /api/reading/issues/winter/bookmarks/12";
    CHECK(reader->value()["noteLimit"] == Json(2000));
    call("reading.setBookmark", R"({"issueId": "winter", "page": 12, "note": "  Ove\r\nSprogøe  "})");
    CHECK(reader->value()["bookmark"]["note"] == Json("Ove\r\nSprogøe"));
    CHECK(asked(put).json() == *Json::parse(R"({"note": "Ove\r\nSprogøe"})"));
    // The server keeps one kind of line break and no control characters.
    const char *kept = R"({"publicId": "m12", "kind": "bookmark", "page": 12, "note": "Ove\nSprogøe"})";
    answer(put, kept);
    CHECK(answers.back()->value["message"] == Json("The note was saved"));
    CHECK(reader->value()["bookmark"]["note"] == Json("Ove\nSprogøe"));

    call("reading.setBookmark", R"({"issueId": "winter", "page": 12})");
    CHECK(reader->value()["bookmark"]["note"] == Json("Ove\nSprogøe"));
    CHECK(asked(put).json() == Json::object());
    answer(put, kept);

    call("reading.setBookmark", R"({"issueId": "winter", "page": 12, "note": " "})");
    CHECK(reader->value()["bookmark"]["note"] == Json(""));
    asked(put).answer(500, Json::object());
    clock.settle();
    CHECK(answers.back().error().message == "The note could not be saved. Try again.");
    CHECK(reader->value()["bookmark"]["note"] == Json("Ove\nSprogøe"));
    answer(kMarks, marks);

    const std::size_t sent = http.count();
    Json given = *Json::parse(R"({"issueId": "winter", "page": 12})");
    std::string note;
    for (int i = 0; i < 2000; ++i) note += "ø";
    given.set("note", note + "ø");
    call("reading.setBookmark", given.dump().c_str());
    CHECK(answers.back().error().message == "A note has at most 2,000 characters.");
    CHECK(http.count() == sent);
    given.set("note", note);
    call("reading.setBookmark", given.dump().c_str());
    CHECK(asked(put).isOpen());
}

TEST_CASE_FIXTURE(Fixture, "a note that two joined issues made longer than one may be is there as a whole")
{
    const std::string joined = std::string(2000, 'a') + "\n\n" + std::string(2000, 'b');
    const std::string row = Json::array({Json::object({{"publicId", "m12"}, {"kind", "bookmark"}, {"page", 12}, {"note", joined}})}).dump();
    marks = row.c_str();
    const auto reader = open(64, "12");
    CHECK(reader->value()["bookmark"]["note"] == Json(joined));
    CHECK(watch("reading.marks", R"({"issueId": "winter"})")->row(0)["text"] == Json(joined));
}

TEST_CASE_FIXTURE(Fixture, "a mark of another device arrives while the issue is open, and none while it is out of sight")
{
    const auto reader = open(64, "40");
    change("marks");
    pass(1s);
    answer(kMarks, (std::string("[") + kMark40 + "]").c_str());
    CHECK(reader->value()["bookmark"]["set"] == Json(true));

    const auto isAsking = [this] { return std::ranges::contains(asking(), kMarks); };
    change("activity");
    pass(1s);
    CHECK_FALSE(isAsking());
    (*reader->commands)(WatchCommand::Hide);
    change("marks");
    pass(1s);
    CHECK_FALSE(isAsking());
    (*reader->commands)(WatchCommand::Show);
    pass(1s);
    CHECK(isAsking());
}

TEST_CASE_FIXTURE(Fixture, "a read that began before a press does not take the press back")
{
    const auto reader = open(64, "40");
    change("marks");
    pass(1s);
    auto &early = asked(kMarks);
    call("reading.setBookmark", R"({"issueId": "winter", "page": 40})");
    CHECK(early.cancelled);
    // The server tells of the change before it has answered.
    change("marks");
    pass(1s);
    CHECK_FALSE(std::ranges::contains(asking(), kMarks));
    answer("PUT /api/reading/issues/winter/bookmarks/40", kMark40);
    CHECK(reader->value()["bookmark"]["set"] == Json(true));
    answer(kMarks, (std::string("[") + kMark40 + "]").c_str());
    CHECK(reader->value()["bookmark"]["set"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "a press reaches the server also when the issue is closed before its turn comes")
{
    auto reader = open(64, "40");
    call("reading.setBookmark", R"({"issueId": "winter", "page": 40})");
    call("reading.setBookmark", R"({"issueId": "winter", "page": 40, "note": "Ove Sprogøe"})");
    reader.reset();
    answer("PUT /api/reading/issues/winter/bookmarks/40", kMark40);
    CHECK(asked("PUT /api/reading/issues/winter/bookmarks/40").json()["note"] == Json("Ove Sprogøe"));
    answer("PUT /api/reading/issues/winter/bookmarks/40", kMark40);
    CHECK(answers.back());
}

TEST_CASE_FIXTURE(Fixture, "marks that could not be loaded say so and can be asked for again, and no marks have a sentence")
{
    const auto list = watch("reading.marks", R"({"issueId": "winter"})");
    CHECK(list->value()["loading"] == Json(true));
    CHECK(list->value()["value"]["message"] == Json(""));
    asked(kMarks).answer(500, Json::object());
    clock.settle();
    CHECK(list->value()["failure"]["message"] == Json("The bookmarks could not be loaded."));
    (*list->commands)(WatchCommand::Retry);
    answer(kMarks, "[]");
    CHECK(list->value()["failure"].isNull());
    CHECK(list->value()["value"]["message"] == Json("No bookmarks yet. Press Bookmark while you read a page, or select words to highlight them."));
}

TEST_CASE_FIXTURE(Fixture, "a mark that a shorter file left past the end opens the last page, and is removed by its own number")
{
    marks = R"([{"publicId": "m90", "kind": "bookmark", "page": 90, "note": null}])";
    const auto reader = open(64, "12");
    const auto list = watch("reading.marks", R"({"issueId": "winter"})");
    CHECK(list->row(0)["title"] == Json("Page 90"));
    CHECK(list->row(0)["openPage"] == Json(64));
    call("reading.goTo", R"({"page": 90})");
    CHECK(reader->value()["page"] == Json(64));
    CHECK(reader->value()["bookmark"]["set"] == Json(false));
    CHECK(list->row(0)["shown"] == Json(true));
    call("reading.removeMark", R"({"issueId": "winter", "markId": "m90"})");
    removed(90);
    CHECK(list->value()["rows"].empty());
}

TEST_CASE_FIXTURE(Fixture, "the marks of all issues have their issue in words, and one that is removed leaves the list at once")
{
    const auto list = watch("reading.allMarks", R"({"q": "", "dates": {"day": "d. M. y"}})");
    const std::string all = "GET /api/user/reading-marks?limit=50&page=1";
    CHECK(list->value()["value"]["message"] == Json(""));
    asked(all).answer(200, *Json::parse(R"({"data": [{"publicId": "m90", "kind": "bookmark", "page": 90, "note": "Ghita Nørby", "issue": {
        "publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly"}, "designation": {"date": "2026-12-31"},
        "coverUrl": "/api/images/cover", "pageCount": 64}}], "meta": {"current_page": 1, "last_page": 3, "per_page": 50, "total": 120}})"));
    clock.settle();
    const Json row = list->row(0);
    CHECK(row["issueId"] == Json("winter"));
    CHECK(row["issueName"] == Json("Harbour Weekly, 31. 12. 2026"));
    CHECK(row["label"] == Json("Harbour Weekly, 31. 12. 2026, page 90, Ghita Nørby"));
    CHECK(row["coverUrl"] == Json("/api/images/cover"));
    CHECK(row["openPage"] == Json(64));
    CHECK(list->value()["pages"] == Json(3));
    CHECK(list->value()["total"] == Json(120));

    // A list of issues does not change with a mark.
    const auto begun = watch("reading.continueReading");
    answer("GET /api/user/continue-reading?limit=50&page=1", "[]");
    call("reading.removeMark", R"({"issueId": "winter", "page": 90})");
    CHECK(list->value()["rows"].empty());
    CHECK(list->value()["total"] == Json(119));
    asked("DELETE /api/reading/issues/winter/bookmarks/90").answer(500, Json::object());
    clock.settle();
    CHECK(answers.back().error().message == "The bookmark of page 90 could not be removed. Try again.");
    CHECK(list->value()["rows"].size() == 1);
    CHECK(list->value()["total"] == Json(120));

    call("reading.removeMark", R"({"issueId": "winter", "markId": "m90"})");
    removed(90);
    // The app gave no note, but the list has it.
    CHECK(answers.back()->value["restore"]["note"] == Json("Ghita Nørby"));
    CHECK(std::ranges::contains(asking(), all));
    CHECK_FALSE(std::ranges::contains(asking(), std::string("GET /api/user/continue-reading?limit=50&page=1")));
    // It is not back while the list is read again.
    CHECK(list->value()["rows"].empty());
    answer(all, "[]");
    CHECK(list->value()["value"]["message"] == Json("No bookmarks yet. Press Bookmark while you read a page, or select words to highlight them."));

    // The server looks for notes that have every one of the words.
    const auto found = watch("reading.allMarks", R"({"q": "  ferry quay "})");
    answer("GET /api/user/reading-marks?limit=50&page=1&q=ferry%20quay", "[]");
    CHECK(found->value()["value"]["message"] == Json("No bookmark or highlight has these words."));
}

TEST_CASE_FIXTURE(Fixture, "a bookmark in a comic has the number of the comic, without its story")
{
    const auto list = watch("reading.allMarks");
    answer("GET /api/user/reading-marks?limit=50&page=1", R"([{"publicId": "m3", "kind": "bookmark", "page": 3, "note": null, "issue": {
        "publicId": "tale", "publication": {"publicId": "tales", "title": "Sample Tales", "rightToLeft": false}, "kind": "comic",
        "designation": {"date": "2019-03-06", "number": 12, "year": 2019, "name": "The Lighthouse"}, "coverUrl": null, "pageCount": 24}}])");
    CHECK(list->row(0)["issueName"] == Json("Sample Tales, No. 12, 2019"));
    CHECK(list->row(0)["label"] == Json("Sample Tales, No. 12, 2019, page 3"));
}

TEST_CASE_FIXTURE(Fixture, "a bookmark of an issue that is not open is removed and brought back with the note that the app knows")
{
    const std::string put = "PUT /api/reading/issues/winter/bookmarks/12";
    const auto message = [&](const std::string &parameters) {
        call("reading.setBookmark", parameters.c_str());
        answer(put, kMark12);
        REQUIRE(answers.back());
        return answers.back()->value["message"].string();
    };
    call("reading.removeMark", R"({"issueId": "winter", "page": 12, "markId": "m12", "note": "Ghita Nørby at the harbour"})");
    removed(12);
    const Json restore = answers.back()->value["restore"];
    CHECK(restore["note"] == Json("Ghita Nørby at the harbour"));
    CHECK(message(restore.dump()) == "Page 12 is bookmarked");

    // Nobody knows here that the page has a bookmark already.
    CHECK(message(R"({"issueId": "winter", "page": 12, "note": "Ove Sprogøe"})") == "The note was saved");
    CHECK(message(R"({"issueId": "winter", "page": 12, "note": ""})") == "The note was removed");
    CHECK(message(R"({"issueId": "winter", "page": 12})") == "Page 12 is bookmarked");

    // Nobody looks at the marks of the issue, so they are not read after a refusal either.
    call("reading.setBookmark", R"({"issueId": "winter", "page": 12})");
    const std::size_t sent = http.count();
    asked(put).answer(500, Json::object());
    clock.settle();
    CHECK_FALSE(answers.back());
    CHECK(http.count() == sent);
}

TEST_CASE_FIXTURE(Fixture, "after a jump the reader leads back, and reports no position until the member turns a page")
{
    auto reader = open(64, "12");
    const auto reported = [this] { return std::ranges::any_of(asking(), [](const std::string &request) { return request.starts_with("PUT"); }); };
    call("reading.goTo", R"({"page": 64})");
    CHECK(reader->value()["returnPage"] == Json(12));
    CHECK(reader->value()["returnLabel"] == Json("Back to page 12"));
    CHECK(reader->value()["turned"] == Json(false));
    clock.advance(2s);
    CHECK_FALSE(reported());
    call("reading.goBack");
    CHECK(reader->value()["page"] == Json(12));
    CHECK(reader->value()["returnPage"] == Json(0));
    CHECK(reader->value()["returnLabel"] == Json(""));
    clock.advance(2s);
    CHECK_FALSE(reported());

    SUBCASE("and none when it closes after a jump")
    {
        call("reading.press", R"({"key": "end"})");
        reader.reset();
        clock.advance(2s);
        CHECK_FALSE(reported());
    }
    SUBCASE("then the one turned to, and the one it leads back to")
    {
        call("reading.goTo", R"({"page": 60})");
        call("reading.turn");
        CHECK(reader->value()["turned"] == Json(true));
        CHECK(reader->value()["returnPage"] == Json(12));
        clock.advance(1s);
        CHECK(position()["page"] == Json(61));
        answer("PUT /api/reading/issues/winter/position", R"({"page": 61, "readAt": null})");
        call("reading.goBack");
        CHECK(reader->value()["turned"] == Json(true));
        clock.advance(1s);
        CHECK(position()["page"] == Json(12));
    }
    SUBCASE("or the one that an app opens again")
    {
        call("reading.goTo", R"({"page": 60, "jump": false})");
        CHECK(reader->value()["turned"] == Json(true));
        CHECK(reader->value()["returnPage"] == Json(0));
        clock.advance(1s);
        CHECK(position()["page"] == Json(60));
    }
}

TEST_CASE_FIXTURE(Fixture, "a page that a jump or a search led to is reported after a look of twenty seconds")
{
    const auto reported = [this] { return std::ranges::any_of(asking(), [](const std::string &request) { return request.starts_with("PUT"); }); };
    SUBCASE("after a jump, and the one before again after the way back")
    {
        const auto reader = open(64, "12");
        call("reading.goTo", R"({"page": 40})");
        clock.advance(19999ms);
        CHECK(reader->value()["turned"] == Json(false));
        clock.advance(1ms);
        CHECK(reader->value()["turned"] == Json(true));
        CHECK(reader->value()["returnPage"] == Json(12));
        clock.advance(1s);
        CHECK(position()["page"] == Json(40));
        answer("PUT /api/reading/issues/winter/position", R"({"page": 40, "readAt": null})");
        call("reading.goBack");
        clock.advance(1s);
        CHECK(position()["page"] == Json(12));
    }
    SUBCASE("where a search opened the issue")
    {
        const auto reader = open(64, "12", kNarrow, R"({"issueId": "winter", "page": 40})");
        clock.advance(21s);
        CHECK(position()["page"] == Json(40));
    }
    SUBCASE("and not while the app is out of sight")
    {
        const auto reader = open(64, "12");
        call("reading.goTo", R"({"page": 40})");
        clock.advance(15s);
        (*reader->commands)(WatchCommand::Hide);
        clock.advance(1min);
        (*reader->commands)(WatchCommand::Show);
        clock.advance(4s);
        CHECK_FALSE(reported());
        clock.advance(2s);
        CHECK(reported());
    }
    SUBCASE("nor while a panel lies over the pages")
    {
        const auto reader = open(64, "12");
        call("reading.goTo", R"({"page": 40})");
        clock.advance(15s);
        call("reading.cover", R"({"covered": true})");
        clock.advance(1min);
        CHECK_FALSE(reported());
        call("reading.cover", R"({"covered": false})");
        clock.advance(19s);
        CHECK_FALSE(reported());
        clock.advance(2s);
        CHECK(reported());
    }
    SUBCASE("nor where the last page is in sight")
    {
        const auto reader = open(63, "12", kWide);
        call("reading.goTo", R"({"page": 62})");
        REQUIRE(reader->value()["shownText"] == Json("Pages 62 and 63 of 63"));
        clock.advance(1min);
        CHECK_FALSE(reported());
        CHECK(reader->value()["turned"] == Json(false));
    }
}

TEST_CASE_FIXTURE(Fixture, "an edge that a finger taps turns the page, and so does a notch of the wheel")
{
    const auto reader = open(64, "12");
    hand("down", "\"x\": 590, \"y\": 300", false);
    hand("up", "\"x\": 590, \"y\": 300", false, 60);
    CHECK(reader->value()["page"] == Json(13));
    for (const char *time : {"1000", "1040.5"}) {
        call("reading.wheel", (R"({"x": 300, "y": 300, "right": 0, "down": 100, "zooms": false, "time": )" + std::string(time) + "}").c_str());
    }
    CHECK(reader->value()["page"] == Json(15));
    CHECK(reader->value()["taps"] == Json(0));
}

TEST_CASE_FIXTURE(Fixture, "a turn right before a jump is still reported")
{
    const auto reader = open(64, "12");
    call("reading.turn");
    call("reading.goTo", R"({"page": 64})");
    clock.advance(1s);
    CHECK(position()["page"] == Json(13));
}

TEST_CASE_FIXTURE(Fixture, "the last page offers the next issue, and the first page the one before")
{
    next = R"({"publicId": "spring", "designation": {"date": "2027-01-07", "week": null, "number": null, "year": 2027}})";
    previous = R"({"publicId": "autumn", "designation": {"date": "2026-12-24", "week": null, "number": null, "year": 2026}})";
    const auto reader = open(64, "12", kNarrow, R"({"issueId": "winter", "dates": {"day": "d. M. y"}})");
    CHECK(reader->value()["nextIssue"].isNull());
    CHECK(reader->value()["previousIssue"].isNull());
    call("reading.goTo", R"({"page": 64})");
    CHECK(reader->value()["nextIssue"] == *Json::parse(R"({"issueId": "spring", "name": "7. 1. 2027", "label": "Next issue: 7. 1. 2027"})"));
    CHECK(reader->value()["previousIssue"].isNull());
    call("reading.goTo", R"({"page": 1})");
    CHECK(reader->value()["nextIssue"].isNull());
    CHECK(reader->value()["previousIssue"]["label"] == Json("Previous issue: 24. 12. 2026"));
}

TEST_CASE_FIXTURE(Fixture, "an issue without a neighbour offers none")
{
    const auto reader = open(1, "null");
    CHECK(reader->value()["after"] == Json(false));
    CHECK(reader->value()["nextIssue"].isNull());
    CHECK(reader->value()["previousIssue"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "a new issue takes over from the open one, whose end does not touch it")
{
    auto old = open(64, "12");
    auto oldOverview = watch("reading.overview", R"({"issueId": "winter"})");
    call("reading.overviewSight", R"({"first": 1, "last": 4})");

    const auto reader = watch("reading.reader", R"({"issueId": "spring"})");
    const auto overview = watch("reading.overview", R"({"issueId": "spring"})");
    CHECK(overview->value() == *Json::parse(R"({"loading": true, "current": 0, "rightToLeft": false, "pages": []})"));
    REQUIRE(call("reading.resize", kNarrow));
    answer("GET /api/reading/issues/spring", R"({"state": "readable", "pageCount": 2, "reading": {"page": null}})");
    answer("GET /api/reading/issues/spring/marks", "[]");
    call("reading.overviewSight", R"({"first": 1, "last": 2})");
    old.reset();
    oldOverview.reset();
    call("reading.turn");
    CHECK(reader->value()["page"] == Json(2));
    CHECK(overview->value()["pages"].size() == 2);
    CHECK(overview->value()["current"] == Json(2));
    asked("GET /api/reading/issues/spring/pages/2?width=1600").answer(200, Json::object());
    const auto small = [this] { return std::ranges::contains(asking(), std::string("GET /api/reading/issues/spring/pages/1?width=240")); };
    CHECK(small());
    // One of two that show the same overview goes.
    auto second = watch("reading.overview", R"({"issueId": "spring"})");
    second.reset();
    CHECK(small());
}

TEST_CASE_FIXTURE(Fixture, "the overview has every page at once, and its small pictures as they come")
{
    marks = R"([{"publicId": "m3", "kind": "bookmark", "page": 3, "note": null}])";
    const auto reader = open(5, "2", kWide);
    auto overview = watch("reading.overview", R"({"issueId": "winter"})");
    CHECK(overview->value()["loading"] == Json(false));
    CHECK(overview->value()["current"] == Json(2));
    REQUIRE(overview->value()["pages"].size() == 5);
    CHECK(pagesWith(overview->value(), "shown") == std::vector{2, 3});
    CHECK(pagesWith(overview->value(), "bookmarked") == std::vector{3});
    CHECK(overview->value()["pages"].at(2)["label"] == Json("Page 3, bookmarked"));
    CHECK(overview->value()["pages"].at(0)["aspect"].number() == doctest::Approx(210.0 / 297.0));
    CHECK(pagesWith(overview->value(), "picture").empty());

    for (const int page : {2, 3, 4, 5, 1}) asked("GET /api/reading/issues/winter/pages/" + std::to_string(page) + "?width=1600").answer(200, Json::object());
    CHECK(asking().empty());
    call("reading.overviewSight", R"({"first": 1, "last": 4})");
    auto &request = asked("GET /api/reading/issues/winter/pages/1?width=240");
    request.head(200, {{"Content-Type", "image/jpeg"}});
    request.done({.error = HttpError::None, .detail = {}, .body = "small"});
    asked("GET /api/reading/issues/winter/pages/2?width=240").answer(502, Json::object());
    clock.settle();
    CHECK(pagesWith(overview->value(), "picture") == std::vector{1});
    CHECK(pagesWith(overview->value(), "failed") == std::vector{2});
    CHECK(call("reading.picture", R"({"issueId": "winter", "page": 1, "width": 240})")->body == "small");

    // On the same pair the number in the field is another one.
    call("reading.goTo", R"({"page": 3})");
    CHECK(overview->value()["current"] == Json(3));
    CHECK_FALSE(asking().empty());
    overview.reset();
    CHECK(asking().empty());
}

TEST_CASE_FIXTURE(Fixture, "the view of the reader holds for all issues, and survives a new start")
{
    auto reader = open(64, "12", kWide);
    CHECK(reader->value()["layout"] == Json("automatic"));
    CHECK(reader->value()["fit"] == Json("page"));
    CHECK(reader->value()["paper"] == Json("printed"));
    CHECK(reader->value()["panel"] == Json("pages"));
    CHECK(reader->value()["viewChoices"]["layout"].at(0) == *Json::parse(R"({"value": "automatic", "label": "Two where they fit"})"));
    CHECK(reader->value()["viewChoices"]["paper"].size() == 4);
    CHECK(reader->value()["viewHeadings"] == *Json::parse(R"({"layout": "Pages", "direction": "Reading direction of this title", "fit": "Size", "paper": "Paper"})"));

    REQUIRE(call("reading.setView", R"({"layout": "one", "paper": "warm"})"));
    CHECK(reader->value()["twoPages"] == Json(false));
    CHECK(reader->value()["shownText"] == Json("Page 12 of 64"));
    CHECK(reader->value()["paper"] == Json("warm"));
    REQUIRE(call("reading.switchFit"));
    CHECK(reader->value()["fit"] == Json("width"));
    CHECK(reader->value()["fitsWidth"] == Json(true));
    CHECK(call("reading.setView", R"({"paper": "pink", "layout": "two"})").error().code == "invalid_view");
    CHECK(reader->value()["layout"] == Json("one"));
    REQUIRE(call("reading.setView", R"({"panel": "bookmarks"})"));

    reader.reset();
    names = {};
    addAll();
    const auto again = open(64, "12", kWide);
    CHECK(again->value()["layout"] == Json("one"));
    CHECK(again->value()["fitsWidth"] == Json(true));
    CHECK(again->value()["paper"] == Json("warm"));
    CHECK(again->value()["panel"] == Json("bookmarks"));

    // Another account on this device has its own.
    member.become("user_bo");
    CHECK(watch("reading.reader", R"({"issueId": "winter"})")->value()["paper"] == Json("printed"));
    member.become("user_anna");
    CHECK(watch("reading.reader", R"({"issueId": "winter"})")->value()["paper"] == Json("warm"));
}

TEST_CASE_FIXTURE(Fixture, "the pages of a title from right to left stand turned, and the app hears what is at each side")
{
    rightToLeft = "true";
    kind = "comic";
    const auto reader = open(64, "12", kWide);
    const auto overview = watch("reading.overview", R"({"issueId": "winter"})");
    const auto &state = [&reader]() -> const Json & { return reader->value(); };
    CHECK(state()["direction"] == Json("rightToLeft"));
    CHECK(state()["rightToLeft"] == Json(true));
    CHECK(overview->value()["rightToLeft"] == Json(true));
    CHECK(state()["shownText"] == Json("Pages 12 and 13 of 64"));
    CHECK(state()["leftTurn"] == *Json::parse(R"({"step": 1, "label": "Next page", "possible": true})"));
    CHECK(state()["rightTurn"] == *Json::parse(R"({"step": -1, "label": "Previous page", "possible": true})"));

    // The sheets and the pages keep the order of reading, and only their places turn.
    REQUIRE(state()["sheets"].size() == 3);
    const Json before = state()["sheets"].at(0);
    CHECK(before["key"] == Json("10-11"));
    CHECK(before["offset"] == Json(1216));
    const Json shown = state()["sheets"].at(1);
    CHECK(shown["key"] == Json("12-13"));
    CHECK(shown["pages"].at(0)["page"] == Json(12));
    CHECK(shown["pages"].at(0)["left"].number() == doctest::Approx(shown["width"].number() / 2));
    CHECK(shown["pages"].at(0)["ribbonAtLeft"] == Json(false));
    CHECK(shown["pages"].at(1)["left"] == Json(0));
    CHECK(shown["pages"].at(1)["ribbonAtLeft"] == Json(true));
    CHECK(state()["sheets"].at(2)["offset"] == Json(-1216));

    call("reading.press", R"({"key": "left"})");
    CHECK(state()["shownText"] == Json("Pages 14 and 15 of 64"));
    CHECK(state()["settles"] == Json(true));
    call("reading.goTo", R"({"page": 64})");
    CHECK(state()["leftTurn"]["possible"] == Json(false));
    CHECK(state()["rightTurn"]["possible"] == Json(true));

    // A page that stands alone has its ribbon at the right in both directions.
    call("reading.resize", kNarrow);
    CHECK(drawn(*reader, "ribbonAtLeft") == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "the member reads a title in another direction, on this device and for this title alone")
{
    kind = "comic";
    auto reader = open(64, "12", kWide);
    const auto overview = watch("reading.overview", R"({"issueId": "winter"})");
    CHECK(reader->value()["direction"] == Json("leftToRight"));
    CHECK(reader->value()["viewChoices"]["direction"]
          == *Json::parse(R"([{"value": "leftToRight", "label": "Left to right"}, {"value": "rightToLeft", "label": "Right to left"}])"));
    call("reading.turn", R"({"step": 1})");
    REQUIRE(call("reading.setDirection", R"({"direction": "rightToLeft"})"));
    CHECK(reader->value()["direction"] == Json("rightToLeft"));
    CHECK(reader->value()["settles"] == Json(false));
    CHECK(reader->value()["shownText"] == Json("Pages 14 and 15 of 64"));
    CHECK(overview->value()["rightToLeft"] == Json(true));
    CHECK(call("reading.setDirection", R"({"direction": "upwards"})").error().code == "invalid_view");

    SUBCASE("it survives a new start")
    {
        REQUIRE(call("reading.setView", R"({"paper": "warm"})"));
        reader.reset();
        names = {};
        addAll();
        reader = open(64, "12");
        CHECK(reader->value()["direction"] == Json("rightToLeft"));
        CHECK(reader->value()["paper"] == Json("warm"));
        // It stays right when an administrator turns the title.
        reader.reset();
        rightToLeft = "true";
        reader = open(64, "12");
        CHECK(reader->value()["direction"] == Json("rightToLeft"));
    }
    SUBCASE("another account has its own choice")
    {
        reader.reset();
        member.become("user_bo");
        CHECK(open(64, "12")->value()["direction"] == Json("leftToRight"));
    }
    SUBCASE("the title's own direction is no choice, and follows a correction")
    {
        REQUIRE(call("reading.setDirection", R"({"direction": "leftToRight"})"));
        reader.reset();
        rightToLeft = "true";
        CHECK(open(64, "12")->value()["direction"] == Json("rightToLeft"));
    }
    SUBCASE("another title keeps its own")
    {
        reader.reset();
        reader = watch("reading.reader", R"({"issueId": "spring"})");
        answer("GET /api/reading/issues/spring", R"({"publication": {"publicId": "tales"}, "kind": "comic", "state": "readable", "pageCount": 3, "reading": {}})");
        CHECK(reader->value()["direction"] == Json("leftToRight"));
    }
}

TEST_CASE_FIXTURE(Fixture, "a magazine offers a direction only where it is read from right to left")
{
    CHECK(open(64, "12")->value()["viewChoices"]["direction"].isNull());
    rightToLeft = "true";
    auto reader = open(64, "12");
    CHECK(reader->value()["viewChoices"]["direction"].size() == 2);
    // The way back stays in the menu, also when the title itself is turned later.
    REQUIRE(call("reading.setDirection", R"({"direction": "leftToRight"})"));
    CHECK(reader->value()["viewChoices"]["direction"].size() == 2);
    REQUIRE(call("reading.setDirection", R"({"direction": "rightToLeft"})"));
    CHECK(call("reading.setDirection", R"({"direction": "rightToLeft"})"));
}

TEST_CASE_FIXTURE(Fixture, "a comic has nothing of words: no search, no selection, no sentence, and it is not read again")
{
    kind = "comic";
    const auto reader = open(64, "12", kNarrow, R"({"issueId": "winter", "q": "harbour"})");
    const auto list = watch("reading.marks", R"({"issueId": "winter"})");
    const auto search = watch("reading.readerSearch");
    givePicture(12);
    CHECK(reader->value()["offersSearch"] == Json(false));
    CHECK(search->value()["searchable"] == Json(false));
    CHECK(search->value()["message"] == Json(""));
    CHECK(list->value()["value"]["message"] == Json("No bookmarks yet. Press Bookmark while you read a page."));

    const auto isSilent = [&reader] {
        return reader->value()["notice"]["count"] == Json(0) && reader->value()["spoken"]["count"] == Json(0) && reader->value()["selection"].isNull()
            && reader->value()["wordCursor"] == Json(false);
    };
    CHECK(call("reading.press", R"({"key": "enter"})")->value["taken"] == Json(false));
    CHECK(call("reading.press", R"({"key": "escape"})")->value["taken"] == Json(false));
    CHECK(isSilent());
    // A finger that has rested turns the page afterwards.
    hand("down", R"("x": 500, "y": 400)", false);
    clock.advance(1s);
    CHECK(isSilent());
    hand("move", R"("x": 300, "y": 400)", false, 1000);
    hand("move", R"("x": 200, "y": 400)", false, 1400);
    hand("up", R"("x": 200, "y": 400)", false, 1400);
    CHECK(reader->value()["page"] == Json(13));
    selectByMouse();
    CHECK(isSilent());
    call("reading.find", R"({"q": "harbour"})");

    // Neither a scan nor the way back into sight asks for words.
    change("catalog");
    pass(1s);
    (*reader->commands)(WatchCommand::Hide);
    (*reader->commands)(WatchCommand::Show);
    for (const std::string &request : asking()) {
        INFO(request);
        CHECK(request.find("/words") == std::string::npos);
        CHECK(request.find("/text") == std::string::npos);
        CHECK(request.find("/search") == std::string::npos);
        CHECK(request != kIssueRead);
    }
}

TEST_CASE_FIXTURE(Fixture, "an issue that may get words is not told that it has none while it opens")
{
    const auto reader = watch("reading.reader", R"({"issueId": "winter"})");
    const auto list = watch("reading.marks", R"({"issueId": "winter"})");
    answer(kMarks, "[]");
    CHECK(list->value()["value"]["message"] == Json(""));
    answer(kIssueRead, R"({"kind": "magazine", "state": "readable", "pageCount": 3, "reading": {}})");
    CHECK(list->value()["value"]["message"] == Json("No bookmarks yet. Press Bookmark while you read a page, or select words to highlight them."));
    CHECK(reader->value()["offersSearch"] == Json(true));
}

TEST_CASE_FIXTURE(Fixture, "a comic is asked for in the larger width only where its page is wider than the usual one")
{
    kind = "comic";
    pageSizes = "[[1600, 2400], [2000, 3000]]";
    const auto reader = open(2, "null");
    call("reading.resize", R"({"width": 600, "height": 800, "pixelRatio": 2})");
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 400})");
    const std::string larger = "GET /api/reading/issues/winter/pages/";
    CHECK_FALSE(std::ranges::contains(asking(), larger + "1?width=2400"));
    call("reading.turn", R"({"step": 1})");
    CHECK(std::ranges::contains(asking(), larger + "2?width=2400"));
}

TEST_CASE_FIXTURE(Fixture, "the issues beside a comic have its kind of name")
{
    kind = "comic";
    designation = R"({"date": "2019-03-06", "number": 12, "year": 2019, "name": "The Lighthouse"})";
    next = R"({"publicId": "spring", "kind": "comic", "designation": {"date": "2019-04-03", "number": 13, "year": 2019, "name": "The Ferry"}})";
    previous = R"({"publicId": "autumn", "kind": "comic", "designation": {"date": "2019-02-06", "year": 2019, "name": "The Quay"}})";
    const auto reader = open(1, "null");
    CHECK(reader->value()["issue"]["designationLine"] == Json("No. 12, 2019 · The Lighthouse"));
    CHECK(reader->value()["nextIssue"]["label"] == Json("Next issue: No. 13, 2019"));
    CHECK(reader->value()["previousIssue"]["label"] == Json("Previous issue: The Quay"));
}

TEST_CASE_FIXTURE(Fixture, "a view that cannot be read or kept is told to the log, and the reader goes on")
{
    storage.readFailure = "broken";
    const auto reader = open(64, "12");
    CHECK(log.lines.size() == 1);
    storage.writeFailure = "full";
    REQUIRE(call("reading.setView", R"({"paper": "inverted"})"));
    CHECK(reader->value()["paper"] == Json("inverted"));
    CHECK(log.lines.back() == "The view of the reader could not be saved: full");
}

TEST_CASE_FIXTURE(Fixture, "a mouse selects words, which have their boxes, their text and a bar")
{
    const auto reader = openWithWords();
    CHECK(reader->value()["selection"].isNull());
    hand("down", point(2400, 1100), true);
    hand("move", point(3400, 1100), true);
    CHECK(reader->value()["selection"]["moving"] == Json(true));
    hand("move", point(1400, 1400), true);
    hand("up", point(1400, 1400), true);
    const Json selection = reader->value()["selection"];
    CHECK(selection["kind"] == Json("words"));
    CHECK(selection["page"] == Json(12));
    CHECK(selection["moving"] == Json(false));
    CHECK(selection["handles"] == Json(false));
    CHECK(selection["count"] == Json(3));
    CHECK(selection["noteLabel"] == Json("Note"));
    CHECK(selection["problemText"] == Json(""));
    CHECK(selection["box"]["left"].number() == doctest::Approx(0.1));
    CHECK(selection["box"]["width"].number() == doctest::Approx(0.29));
    CHECK(selection["box"]["height"].number() == doctest::Approx(0.05));
    CHECK(selection["start"]["x"].number() == doctest::Approx(0.2));
    CHECK(selection["end"]["x"].number() == doctest::Approx(0.19));
    CHECK(selection["end"]["top"].number() == doctest::Approx(0.13));
    CHECK(drawn(*reader, "selected").size() == 2);
    CHECK(selectedText() == "harbour library opens");

    // A press beside the words ends it, and does not bring the controls or zoom.
    hand("down", point(5000, 5000), true);
    hand("up", point(5000, 5000), true);
    CHECK(reader->value()["selection"].isNull());
    CHECK(reader->value()["zoom"] == Json(1));
    CHECK(selectedText().empty());
}

TEST_CASE_FIXTURE(Fixture, "a finger that rests on a word selects it, and its handles take the ends along")
{
    const auto reader = openWithWords();
    hand("down", point(2400, 1100), false);
    clock.advance(500ms);
    CHECK(selectedText() == "harbour");
    CHECK(reader->value()["selection"]["moving"] == Json(true));
    hand("up", point(2400, 1100), false, 600);
    CHECK(reader->value()["selection"]["handles"] == Json(true));
    CHECK(reader->value()["selection"]["moving"] == Json(false));

    const auto handle = [this](const char *phase, const char *which, const std::string &at) {
        call("reading.select", ("{\"phase\": \"" + std::string(phase) + "\", \"handle\": \"" + which + "\", " + at + "}").c_str());
    };
    // The finger took it 200 below the text, and stays so far from it.
    handle("down", "end", point(2900, 1300));
    CHECK(reader->value()["selection"]["moving"] == Json(true));
    handle("move", "end", point(1500, 1600));
    CHECK(selectedText() == "harbour library opens");
    // Past the other end it becomes that one.
    handle("move", "end", point(1500, 1300));
    CHECK(selectedText() == "The harbour");
    handle("up", "end", point(1500, 1300));
    CHECK(reader->value()["selection"]["moving"] == Json(false));

    handle("down", "start", point(1000, 1100));
    handle("move", "start", point(2500, 1100));
    handle("up", "start", point(2500, 1100));
    CHECK(selectedText() == "harbour");
    // The finger did not turn the page, and its taps are none for the controls.
    CHECK(reader->value()["page"] == Json(12));
    CHECK(reader->value()["taps"] == Json(0));
}

TEST_CASE_FIXTURE(Fixture, "a finger finds a word that is a little beside it, and none far from the text")
{
    const auto reader = openWithWords();
    // 100 of the page are 8 points.
    hand("down", point(2400, 1590), false);
    clock.advance(500ms);
    CHECK(selectedText() == "again");
    hand("up", point(2400, 1590), false);
    call("reading.clearSelection");
    hand("down", point(2400, 4000), false);
    clock.advance(500ms);
    CHECK(reader->value()["selection"].isNull());
    CHECK(reader->value()["notice"]["count"] == Json(0));
}

TEST_CASE_FIXTURE(Fixture, "a page without words says so once for each try to select, and not before")
{
    hasText = "true";
    const auto reader = open(64, "12");
    const auto notice = [&reader] { return reader->value()["notice"]; };
    CHECK(std::ranges::none_of(asking(), [](const std::string &request) { return request.ends_with("/words"); }));
    // While they are on their way a rest means nothing.
    hand("down", point(2400, 1100), false);
    clock.advance(500ms);
    hand("up", point(2400, 1100), false);
    CHECK(notice()["count"] == Json(0));
    givePicture(12);
    answer("GET /api/reading/issues/winter/pages/12/words", kNoWords);
    CHECK(notice()["count"] == Json(0));

    hand("down", point(2400, 1100), false);
    clock.advance(500ms);
    CHECK(notice() == *Json::parse(R"({"count": 1, "text": "No words on this page can be selected so far."})"));
    hand("up", point(2400, 1100), false);
    // Each try asks the server once more, and the keys wait for its answer.
    answer(kWordsRead, kNoWords);
    CHECK(notice()["count"] == Json(1));
    press("enter");
    CHECK(notice()["count"] == Json(1));
    answer(kWordsRead, kNoWords);
    CHECK(notice()["count"] == Json(2));
    // A mouse moves the page, also where it has no words.
    hand("down", point(2400, 1100), true);
    hand("move", point(5400, 1100), true);
    hand("move", point(6400, 1100), true);
    hand("up", point(6400, 1100), true);
    answer(kWordsRead, kNoWords);
    CHECK(notice()["count"] == Json(2));
    pass(10min);
    CHECK_FALSE(std::ranges::contains(asking(), kWordsRead));
}

TEST_CASE_FIXTURE(Fixture, "the words of a page that are recognized after it was opened are there at the next try")
{
    hasText = "true";
    const auto reader = open(64, "12");
    givePicture(12);
    answer(kTextRead, R"({"page": 12, "text": ""})");
    answer(kWordsRead, kNoWords);
    CHECK_FALSE(std::ranges::contains(asking(), kTextRead));
    SUBCASE("Enter puts the cursor on them")
    {
        press("enter");
        answer(kWordsRead, kWords);
        CHECK(reader->value()["wordCursor"] == Json(true));
        CHECK(reader->value()["notice"]["count"] == Json(0));
    }
    SUBCASE("a finger selects the second time")
    {
        hand("down", point(2400, 1100), false);
        clock.advance(500ms);
        hand("up", point(2400, 1100), false);
        answer(kWordsRead, kWords);
        hand("down", point(2400, 1100), false);
        clock.advance(500ms);
        CHECK(selectedText() == "harbour");
        CHECK(reader->value()["notice"]["count"] == Json(1));
    }
    SUBCASE("a mouse selects the second time")
    {
        selectByMouse();
        CHECK(reader->value()["selection"].isNull());
        answer(kWordsRead, kWords);
        selectByMouse();
        CHECK(selectedText() == "harbour library opens");
    }
    SUBCASE("the page is turned to again")
    {
        call("reading.turn");
        givePicture(13);
        call("reading.turn", R"({"step": -1})");
        answer(kTextRead, R"({"page": 12, "text": "The harbour library"})");
        answer(kWordsRead, kWords);
    }
    SUBCASE("the app is in sight again")
    {
        (*reader->commands)(WatchCommand::Hide);
        (*reader->commands)(WatchCommand::Show);
        answer(kWordsRead, kWords);
    }
    if (std::ranges::contains(asking(), kTextRead)) answer(kTextRead, R"({"page": 12, "text": "The harbour library"})");
    CHECK(drawn(*reader, "text") == Json("The harbour library"));
    // A page with words is asked for once.
    (*reader->commands)(WatchCommand::Hide);
    (*reader->commands)(WatchCommand::Show);
    press("enter");
    CHECK_FALSE(std::ranges::contains(asking(), kWordsRead));
    CHECK_FALSE(std::ranges::contains(asking(), kTextRead));
}

TEST_CASE_FIXTURE(Fixture, "a search that is made again marks its finds on a shown page whose words were recognized meanwhile")
{
    hasText = "true";
    const auto reader = open(64, "12");
    givePicture(12);
    answer(kWordsRead, kNoWords);
    const std::string search = "GET /api/reading/issues/winter/search?q=harbour";
    const std::string words = std::string(kWordsRead) + "?q=harbour";
    call("reading.find", R"({"q": "harbour"})");
    answer(search, R"({"total": 0, "pages": []})");
    answer(words, kNoWords);
    CHECK_FALSE(std::ranges::contains(asking(), words));
    call("reading.find", R"({"q": "harbour"})");
    answer(search, R"({"total": 1, "pages": [{"page": 12, "line": []}]})");
    answer(words, kWords);
    CHECK(drawn(*reader, "finds").size() == 1);
    CHECK(reader->value()["spoken"]["text"] == Json("1 find on page 12"));
}

TEST_CASE_FIXTURE(Fixture, "an issue without text asks for no words, and one whose words could not be read asks again when somebody selects")
{
    SUBCASE("without text")
    {
        const auto reader = open(64, "12");
        givePicture(12);
        CHECK(std::ranges::none_of(asking(), [](const std::string &request) { return request.ends_with("/words"); }));
        press("enter");
        CHECK(reader->value()["notice"]["text"] == Json("No words on this page can be selected so far."));
    }
    SUBCASE("not read")
    {
        hasText = "true";
        const auto reader = open(64, "12");
        givePicture(12);
        asked("GET /api/reading/issues/winter/pages/12/words").answer(502, Json::object());
        press("enter");
        CHECK(reader->value()["notice"]["text"] == Json("The words of this page could not be read. Try again."));
        CHECK(asked("GET /api/reading/issues/winter/pages/12/words").isOpen());
    }
}

TEST_CASE_FIXTURE(Fixture, "from the word cursor to a stored highlight with keys alone")
{
    const auto reader = openWithWords();
    const auto spoken = [&reader] { return reader->value()["spoken"]["text"].string(); };
    CHECK_FALSE(call("reading.press", R"({"key": "escape"})")->value["taken"].boolean());
    press("enter");
    CHECK(reader->value()["wordCursor"] == Json(true));
    CHECK(reader->value()["selection"].isNull());
    CHECK(drawn(*reader, "cursor")["left"].number() == doctest::Approx(0.1));
    CHECK(spoken() == "The");
    press("right");
    CHECK(spoken() == "harbour");
    CHECK(reader->value()["page"] == Json(12));
    press("right", true);
    CHECK(selectedText() == "harbour library");
    CHECK(spoken() == "harbour library selected");
    press("right", true);
    CHECK(spoken() == "opens selected");
    press("left", true);
    CHECK(spoken() == "opens not selected");

    CHECK(reader->value()["barAsked"] == Json(0));
    press("enter");
    CHECK(reader->value()["barAsked"] == Json(1));
    call("reading.highlight", R"({"color": "yellow"})");
    CHECK(reader->value()["selection"].isNull());
    CHECK(reader->value()["wordCursor"] == Json(true));
    CHECK(drawn(*reader, "highlights").at(0)["label"] == Json("Yellow highlight, page 12, harbour library"));
    CHECK(asked("POST /api/reading/issues/winter/highlights").json()
          == *Json::parse(R"({"page": 12, "text": "harbour library", "color": "yellow", "lines": [[2000, 1000, 3900, 1200]], "note": ""})"));
    answer("POST /api/reading/issues/winter/highlights", kHighlight, 201);
    REQUIRE(answers.back());
    CHECK(answers.back()->value["markId"] == Json("h1"));
    CHECK(answers.back()->value["message"] == Json(""));
    CHECK(spoken() == "Highlighted in yellow");

    // On a highlight Enter opens its bar, and Escape leads back to the cursor and then out.
    press("left");
    CHECK(spoken() == "harbour, yellow highlight");
    press("enter");
    CHECK(reader->value()["selection"]["kind"] == Json("highlight"));
    CHECK(reader->value()["barAsked"] == Json(2));
    press("escape");
    CHECK(reader->value()["selection"].isNull());
    CHECK(reader->value()["wordCursor"] == Json(true));
    press("escape");
    CHECK(reader->value()["wordCursor"] == Json(false));
    CHECK_FALSE(call("reading.press", R"({"key": "escape"})")->value["taken"].boolean());
}

TEST_CASE_FIXTURE(Fixture, "keys mean the pages again without a cursor, and one that selects never turns a page")
{
    const auto reader = openWithWords();
    CHECK_FALSE(call("reading.press", R"({"key": "right", "extends": true})")->value["taken"].boolean());
    CHECK(reader->value()["page"] == Json(12));
    // Shift goes on with what a hand selected, and an arrow alone moves on from its head.
    selectByMouse();
    press("right", true);
    CHECK(selectedText() == "harbour library opens again");
    press("left");
    CHECK(reader->value()["selection"].isNull());
    CHECK(reader->value()["wordCursor"] == Json(true));
    CHECK(reader->value()["spoken"]["text"] == Json("opens"));
    press("escape");
    CHECK(call("reading.press", R"({"key": "right"})")->value["taken"].boolean());
    CHECK(reader->value()["page"] == Json(13));
}

TEST_CASE_FIXTURE(Fixture, "the cursor waits for the words, and comes into sight on an enlarged page")
{
    hasText = "true";
    const auto reader = open(64, "12");
    press("enter");
    CHECK(reader->value()["wordCursor"] == Json(false));
    givePicture(12);
    // Enlarged, the lower end of the page is in sight and has no words.
    call("reading.zoom", R"({"factor": 4, "x": 300, "y": 800})");
    answer("GET /api/reading/issues/winter/pages/12/words", kWords);
    CHECK(reader->value()["wordCursor"] == Json(true));
    CHECK(reader->value()["spoken"]["text"] == Json("The"));
    const Json sheet = reader->value()["sheets"].at(1);
    const double top = sheet["top"].number() + drawn(*reader, "cursor")["top"].number() * sheet["height"].number();
    const double left = sheet["left"].number() + drawn(*reader, "cursor")["left"].number() * sheet["width"].number();
    CHECK(top == doctest::Approx(64));
    CHECK(left == doctest::Approx(64));
}

TEST_CASE_FIXTURE(Fixture, "the cursor that was asked for on one page does not come on another")
{
    hasText = "true";
    const auto reader = open(64, "11");
    press("enter");
    call("reading.turn");
    givePicture(12);
    answer("GET /api/reading/issues/winter/pages/12/words", kWords);
    CHECK(reader->value()["wordCursor"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a selection ends when its page leaves the sight, and stays in another zoom")
{
    const auto reader = openWithWords();
    selectByMouse();
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 400})");
    CHECK(selectedText() == "harbour library opens");
    call("reading.turn");
    CHECK(reader->value()["selection"].isNull());
    call("reading.turn", R"({"step": -1})");
    CHECK(reader->value()["selection"].isNull());
}

TEST_CASE_FIXTURE(Fixture, "a press on a highlight opens its bar ahead of the controls, with its colour, its note and Remove")
{
    marks = R"([{"publicId": "h1", "kind": "highlight", "page": 12, "note": "Ghita Nørby", "text": "harbour library", "color": "green", "lines": [[2000, 1000, 3900, 1200]]}])";
    const auto reader = openWithWords();
    CHECK(drawn(*reader, "highlights").at(0)["chosen"] == Json(false));
    hand("down", point(2400, 1100), false);
    hand("up", point(2400, 1100), false, 10);
    const Json selection = reader->value()["selection"];
    CHECK(selection["kind"] == Json("highlight"));
    CHECK(selection["markId"] == Json("h1"));
    CHECK(selection["color"] == Json("green"));
    CHECK(selection["note"] == Json("Ghita Nørby"));
    CHECK(selection["noteLabel"] == Json("Edit the note"));
    CHECK(selection["removable"] == Json(true));
    CHECK(drawn(*reader, "highlights").at(0)["chosen"] == Json(true));
    CHECK(selectedText() == "harbour library");
    clock.advance(1s);
    CHECK(reader->value()["taps"] == Json(0));

    // A tap elsewhere closes it and does nothing else; the next one is for the controls.
    hand("down", point(5000, 5000), false);
    hand("up", point(5000, 5000), false, 2000);
    clock.advance(1s);
    CHECK(reader->value()["selection"].isNull());
    CHECK(reader->value()["taps"] == Json(0));
    hand("down", point(5000, 5000), false);
    hand("up", point(5000, 5000), false, 4000);
    clock.advance(1s);
    CHECK(reader->value()["taps"] == Json(1));

    call("reading.openHighlight", R"({"markId": "h1"})");
    CHECK(reader->value()["selection"]["kind"] == Json("highlight"));
    selectByMouse();
    CHECK(reader->value()["selection"]["kind"] == Json("words"));
}

TEST_CASE_FIXTURE(Fixture, "the pointer of a mouse is a text cursor over words and a hand where the page can move")
{
    marks = R"([{"publicId": "h1", "kind": "highlight", "page": 12, "note": null, "text": "Ghita", "color": "pink", "lines": [[1000, 2200, 1900, 2400]]}])";
    const auto reader = openWithWords();
    const auto pointer = [this](double across, double down) { return call("reading.pointAt", ("{" + point(across, down) + "}").c_str())->value; };
    CHECK(pointer(2400, 1100) == *Json::parse(R"({"over": "word", "cursor": "text"})"));
    CHECK(pointer(1400, 2300) == *Json::parse(R"({"over": "highlight", "cursor": "pointer"})"));
    CHECK(pointer(5000, 5000) == *Json::parse(R"({"over": "page", "cursor": "arrow"})"));
    CHECK(pointer(-100, 5000) == *Json::parse(R"({"over": "none", "cursor": "arrow"})"));
    call("reading.zoom", R"({"factor": 2, "x": 300, "y": 800})");
    CHECK(call("reading.pointAt", R"({"x": 300, "y": 780})")->value["cursor"] == Json("hand"));
}

TEST_CASE_FIXTURE(Fixture, "a highlight that is refused goes, and its words are selected again")
{
    const auto reader = openWithWords();
    const std::string post = "POST /api/reading/issues/winter/highlights";
    const auto refuse = [&] {
        answer(post, R"({"message": "This issue has as many bookmarks as it can hold. Remove one to add another.", "details": {"reason": "too_many_marks"}})", 409);
        CHECK(answers.back().error().message == "This issue has as many bookmarks as it can hold. Remove one to add another.");
    };
    selectByMouse();
    call("reading.highlight", R"({"color": "yellow", "note": "Ove Sprogøe"})");
    CHECK(reader->value()["selection"].isNull());
    SUBCASE("for a second try with the same note")
    {
        refuse();
        CHECK(drawn(*reader, "highlights").empty());
        CHECK(selectedText() == "harbour library opens");
        call("reading.highlight", R"({"color": "yellow", "note": "Ove Sprogøe"})");
        answer(post, R"({"publicId": "h1", "kind": "highlight", "page": 12, "note": "Ove Sprogøe", "text": "harbour library opens", "color": "yellow", "lines": []})", 201);
        CHECK(answers.back()->value["message"] == Json("The note was saved"));
        CHECK(reader->value()["selection"].isNull());
    }
    SUBCASE("unless something else was selected meanwhile")
    {
        hand("down", point(1400, 2300), true);
        hand("move", point(2400, 2300), true);
        hand("up", point(2400, 2300), true);
        refuse();
        CHECK(selectedText() == "Ghita was");
        call("reading.clearSelection");
        CHECK(call("reading.highlight", R"({"color": "yellow"})").error().code == "nothing_selected");
    }
    SUBCASE("and are taken once more while their page is out of sight")
    {
        call("reading.turn");
        refuse();
        CHECK(reader->value()["selection"].isNull());
        call("reading.highlight", R"({"color": "yellow", "note": "Ove Sprogøe"})");
        const Json sent = asked(post).json();
        CHECK(sent["page"] == Json(12));
        CHECK(sent["text"] == Json("harbour library opens"));
        CHECK(sent["note"] == Json("Ove Sprogøe"));
    }
}

TEST_CASE_FIXTURE(Fixture, "a highlight whose answer was lost is looked for before anything else is sent")
{
    const auto reader = openWithWords();
    const std::string post = "POST /api/reading/issues/winter/highlights";
    const auto posts = [this] {
        int count = 0;
        for (std::size_t i = 0; i < http.count(); ++i) count += http.at(i).request.method == "POST" && http.at(i).target().ends_with("/highlights");
        return count;
    };
    const auto select = [this] {
        hand("down", point(2400, 1100), true);
        hand("move", point(3400, 1100), true);
        hand("up", point(3400, 1100), true);
    };
    select();
    call("reading.highlight", R"({"color": "yellow"})");
    asked(post).fail(HttpError::Interrupted);
    clock.settle();
    // It stays in sight until it is known.
    CHECK(answers.empty());
    CHECK(drawn(*reader, "highlights").size() == 1);

    SUBCASE("and it is there")
    {
        answer(kMarks, (std::string("[") + kHighlight + "]").c_str());
        REQUIRE(answers.back());
        CHECK(answers.back()->value["markId"] == Json("h1"));
        CHECK(drawn(*reader, "highlights").size() == 1);
        CHECK(reader->value()["selection"].isNull());
        CHECK(posts() == 1);
        // The same words once more are another highlight.
        select();
        call("reading.highlight", R"({"color": "yellow"})");
        CHECK(asked(post).isOpen());
        CHECK(drawn(*reader, "highlights").size() == 2);
    }
    SUBCASE("and it is not")
    {
        SUBCASE("among none") { answer(kMarks, "[]"); }
        SUBCASE("among those of others") { answer(kMarks, (std::string("[") + kMark12 + "]").c_str()); }
        CHECK(answers.back().error().message == "The connection to the server was lost.");
        CHECK(drawn(*reader, "highlights").empty());
        CHECK(selectedText() == "harbour library");
        CHECK(posts() == 1);
        call("reading.highlight", R"({"color": "yellow"})");
        CHECK(posts() == 2);
    }
    SUBCASE("and the marks cannot be read either, so the next try reads them first")
    {
        asked(kMarks).fail(HttpError::Unreachable);
        clock.settle();
        CHECK_FALSE(answers.back());
        CHECK(drawn(*reader, "highlights").empty());
        call("reading.highlight", R"({"color": "yellow"})");
        CHECK(posts() == 1);
        CHECK(drawn(*reader, "highlights").size() == 1);
        SUBCASE("it had been made") { answer(kMarks, (std::string("[") + kHighlight + "]").c_str()); }
        SUBCASE("it had not")
        {
            answer(kMarks, "[]");
            CHECK(posts() == 2);
            answer(post, kHighlight, 201);
        }
        REQUIRE(answers.back());
        CHECK(answers.back()->value["markId"] == Json("h1"));
        CHECK(drawn(*reader, "highlights").size() == 1);
    }
}

TEST_CASE_FIXTURE(Fixture, "a highlight that was there before is not taken for the one whose answer was lost")
{
    const std::string before = std::string("[") + kHighlight + "]";
    marks = before.c_str();
    const auto reader = openWithWords();
    hand("down", point(3400, 1100), true);
    hand("move", point(2400, 1100), true);
    hand("up", point(2400, 1100), true);
    call("reading.highlight", R"({"color": "yellow"})");
    asked("POST /api/reading/issues/winter/highlights").fail(HttpError::Interrupted);
    answer(kMarks, marks);
    REQUIRE_FALSE(answers.empty());
    CHECK_FALSE(answers.back());
    CHECK(drawn(*reader, "highlights").size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "a lost answer is looked for also when nobody shows the marks of the issue")
{
    call("reading.restoreMark", R"({"issueId": "winter", "kind": "highlight", "page": 12, "text": "harbour library", "color": "yellow",
        "lines": [[2000, 1000, 3900, 1200]], "note": "", "restores": true})");
    asked("POST /api/reading/issues/winter/highlights").fail(HttpError::Interrupted);
    answer(kMarks, (std::string("[") + kHighlight + "]").c_str());
    REQUIRE_FALSE(answers.empty());
    REQUIRE(answers.back());
    CHECK(answers.back()->value["markId"] == Json("h1"));
    CHECK(answers.back()->value["message"] == Json("Page 12 is highlighted"));
}

TEST_CASE_FIXTURE(Fixture, "a highlight changes its colour and its note, and what was not given stays")
{
    marks = R"([{"publicId": "h1", "kind": "highlight", "page": 12, "note": "Ghita Nørby", "text": "harbour library", "color": "green", "lines": [[2000, 1000, 3900, 1200]]}])";
    const auto reader = openWithWords();
    const std::string put = "PUT /api/reading/marks/h1";
    const auto highlight = [&reader] { return drawn(*reader, "highlights").at(0); };
    call("reading.openHighlight", R"({"markId": "h1"})");
    call("reading.changeMark", R"({"issueId": "winter", "markId": "h1", "color": "pink"})");
    CHECK(highlight()["color"] == Json("pink"));
    CHECK(reader->value()["selection"]["color"] == Json("pink"));
    CHECK(asked(put).json() == *Json::parse(R"({"color": "pink"})"));
    answer(put, R"({"publicId": "h1", "kind": "highlight", "page": 12, "note": "Ghita Nørby", "text": "harbour library", "color": "pink", "lines": [[2000, 1000, 3900, 1200]]})");
    CHECK(answers.back()->value["message"] == Json(""));
    CHECK(reader->value()["spoken"]["text"] == Json("Highlighted in pink"));

    call("reading.changeMark", R"({"issueId": "winter", "markId": "h1", "note": " "})");
    CHECK(reader->value()["selection"]["noteLabel"] == Json("Add a note"));
    CHECK(asked(put).json() == *Json::parse(R"({"note": ""})"));
    asked(put).answer(500, Json::object());
    clock.settle();
    CHECK(answers.back().error().message == "The note could not be saved. Try again.");
    CHECK(reader->value()["selection"]["note"] == Json("Ghita Nørby"));
    CHECK(highlight()["color"] == Json("pink"));

    call("reading.changeMark", R"({"issueId": "winter", "markId": "h1", "color": "red"})");
    CHECK_FALSE(answers.back());
}

TEST_CASE_FIXTURE(Fixture, "a removed highlight goes at once and is brought back as it was")
{
    marks = R"([{"publicId": "h1", "kind": "highlight", "page": 12, "note": "Ghita Nørby", "text": "harbour library", "color": "green", "lines": [[2000, 1000, 3900, 1200]]}])";
    const auto reader = openWithWords();
    const auto list = watch("reading.marks", R"({"issueId": "winter"})");
    CHECK(list->row(0)["kind"] == Json("highlight"));
    CHECK(list->row(0)["text"] == Json("harbour library"));
    CHECK(list->row(0)["note"] == Json("Ghita Nørby"));
    CHECK(list->row(0)["color"] == Json("green"));
    CHECK(list->row(0)["label"] == Json("Green highlight, page 12, harbour library, Ghita Nørby"));
    CHECK(reader->value()["bookmark"]["set"] == Json(false));
    call("reading.openHighlight", R"({"markId": "h1"})");

    call("reading.removeMark", R"({"issueId": "winter", "markId": "h1"})");
    CHECK(list->value()["rows"].empty());
    CHECK(reader->value()["selection"].isNull());
    asked("DELETE /api/reading/marks/h1").answer(204, Json());
    clock.settle();
    REQUIRE(answers.back());
    CHECK(answers.back()->value["message"] == Json("The highlight on page 12 was removed"));
    call("reading.restoreMark", answers.back()->value["restore"].dump().c_str());
    const Json key = list->row(0)["key"];
    CHECK(list->row(0)["markId"] == Json(""));
    CHECK(asked("POST /api/reading/issues/winter/highlights").json()
          == *Json::parse(R"({"page": 12, "text": "harbour library", "color": "green", "lines": [[2000, 1000, 3900, 1200]], "note": "Ghita Nørby"})"));

    // Removed again before the server has given it an id.
    call("reading.removeMark", ("{\"issueId\": \"winter\", \"key\": " + key.dump() + "}").c_str());
    CHECK(list->value()["rows"].empty());
    CHECK(std::ranges::none_of(asking(), [](const std::string &request) { return request.starts_with("DELETE"); }));
    answer("POST /api/reading/issues/winter/highlights", R"({"publicId": "h2", "kind": "highlight", "page": 12, "note": "Ghita Nørby", "text": "harbour library", "color": "green", "lines": [[2000, 1000, 3900, 1200]]})", 201);
    CHECK(list->value()["rows"].empty());
    asked("DELETE /api/reading/marks/h2").answer(204, Json());
    clock.settle();
    CHECK(answers.back()->value["message"] == Json("The highlight on page 12 was removed"));
}

TEST_CASE_FIXTURE(Fixture, "a new highlight keeps its key when it gets its id, and a read does not take it back")
{
    const auto reader = openWithWords();
    const auto list = watch("reading.marks", R"({"issueId": "winter"})");
    hand("down", point(2400, 1100), true);
    hand("move", point(3400, 1100), true);
    hand("up", point(3400, 1100), true);
    call("reading.highlight", R"({"color": "yellow"})");
    const Json key = list->row(0)["key"];
    answer("POST /api/reading/issues/winter/highlights", kHighlight, 201);
    CHECK(list->row(0)["key"] == key);
    CHECK(list->row(0)["markId"] == Json("h1"));
    change("marks");
    pass(1s);
    answer(kMarks, (std::string("[") + kHighlight + "]").c_str());
    CHECK(list->value()["rows"].size() == 1);
    CHECK(list->row(0)["key"] == key);
}

TEST_CASE_FIXTURE(Fixture, "a highlight in the list of all issues is removed and brought back, also when its issue is not open")
{
    const auto list = watch("reading.allMarks");
    const std::string all = "GET /api/user/reading-marks?limit=50&page=1";
    answer(all, (std::string("[") + R"({"publicId": "h1", "kind": "highlight", "page": 12, "note": "Ove Sprogøe", "text": "harbour library", "color": "blue",
        "lines": [[2000, 1000, 3900, 1200]], "issue": )" + kIssue + "}]").c_str());
    CHECK(list->row(0)["label"] == Json("Harbour Weekly, 31 December 2026, blue highlight, page 12, harbour library, Ove Sprogøe"));
    CHECK(list->row(0)["text"] == Json("harbour library"));

    call("reading.changeMark", R"({"issueId": "winter", "markId": "h1", "note": "Ghita Nørby"})");
    CHECK(asked("PUT /api/reading/marks/h1").json() == *Json::parse(R"({"note": "Ghita Nørby"})"));
    asked("PUT /api/reading/marks/h1").answer(500, Json::object());
    clock.settle();

    call("reading.removeMark", R"({"issueId": "winter", "markId": "h1"})");
    CHECK(list->value()["rows"].empty());
    asked("DELETE /api/reading/marks/h1").answer(204, Json());
    clock.settle();
    REQUIRE(answers.back());
    call("reading.restoreMark", answers.back()->value["restore"].dump().c_str());
    const Json sent = asked("POST /api/reading/issues/winter/highlights").json();
    CHECK(sent["text"] == Json("harbour library"));
    CHECK(sent["color"] == Json("blue"));
    CHECK(sent["note"] == Json("Ove Sprogøe"));
    CHECK(sent["lines"] == *Json::parse("[[2000, 1000, 3900, 1200]]"));
}

TEST_CASE_FIXTURE(Fixture, "the words that a search found are marked on the page, and announced as a number")
{
    const auto search = watch("reading.readerSearch");
    const auto reader = openWithWords(R"({"issueId": "winter", "page": 12, "q": "harbour"})");
    CHECK(search->value()["words"] == Json("harbour"));
    CHECK(asked("GET /api/reading/issues/winter/search?q=harbour").isOpen());
    const Json finds = drawn(*reader, "finds");
    REQUIRE(finds.size() == 1);
    CHECK(finds.at(0)["boxes"].size() == 1);
    CHECK(finds.at(0)["boxes"].at(0)["width"].number() == doctest::Approx(0.19));
    CHECK(reader->value()["spoken"] == *Json::parse(R"({"count": 1, "text": "1 find on page 12"})"));
    // It is said once for a page that stays.
    call("reading.setBookmark", R"({"issueId": "winter", "page": 12})");
    answer("PUT /api/reading/issues/winter/bookmarks/12", kMark12);
    CHECK(reader->value()["spoken"]["count"] == Json(1));

    call("reading.find", R"({"q": "ferry"})");
    answer("GET /api/reading/issues/winter/pages/12/words?q=ferry", kNoWords);
    CHECK(drawn(*reader, "finds").empty());
    CHECK(reader->value()["spoken"]["count"] == Json(1));
    call("reading.find", R"({"q": "\"harbour library\""})");
    answer("GET /api/reading/issues/winter/pages/12/words?q=%22harbour%20library%22", kWords);
    CHECK(drawn(*reader, "finds").size() == 1);
    CHECK(reader->value()["spoken"]["count"] == Json(2));
    // An emptied field ends the finds.
    call("reading.find", R"({"q": ""})");
    CHECK(drawn(*reader, "finds").empty());
}

TEST_CASE_FIXTURE(Fixture, "a passage that is too long for a highlight can be copied, and says why it cannot be highlighted")
{
    hasText = "true";
    const auto reader = open(64, "12");
    givePicture(12);
    Json words = Json::array();
    for (int line = 0; line < 201; ++line) {
        words.append(Json::object({{"text", "ø"}, {"box", Json::array({1000, line * 40, 1900, line * 40 + 30})}, {"line", line}, {"block", 0},
                                   {"continues", false}, {"match", nullptr}}));
    }
    answer("GET /api/reading/issues/winter/pages/12/words", Json::object({{"matches", 0}, {"words", std::move(words)}}).dump().c_str());
    hand("down", point(1400, 10), true);
    hand("move", point(1400, 8020), true);
    hand("up", point(1400, 8020), true);
    CHECK(reader->value()["selection"]["problemText"] == Json("A highlight has at most 200 lines. Select less."));
    CHECK(call("reading.highlight", R"({"color": "yellow"})").error().message == "A highlight has at most 200 lines. Select less.");
    CHECK(reader->value()["selection"]["count"] == Json(201));
}

TEST_CASE_FIXTURE(Fixture, "the order and the filter of the issues are kept for the account on this device")
{
    const auto view = watch("reading.issueView");
    CHECK(view->value() == *Json::parse(R"({"order": "newest", "unread": false, "unreadLabel": "Unread only",
        "orderChoices": [{"value": "newest", "label": "Newest first"}, {"value": "oldest", "label": "Oldest first"}]})"));
    REQUIRE(call("reading.setIssueView", R"({"order": "oldest"})"));
    REQUIRE(call("reading.setIssueView", R"({"unread": true})"));
    CHECK(view->value()["order"] == Json("oldest"));
    CHECK(view->value()["unread"] == Json(true));
    CHECK(call("reading.setIssueView", R"({"order": "random"})").error().code == "invalid_view");
    CHECK(call("reading.setIssueView", R"({"unread": "yes"})").error().code == "invalid_view");
    CHECK(view->value()["order"] == Json("oldest"));
    // The view of the reader is another one, and neither forgets the other.
    REQUIRE(call("reading.setView", R"({"paper": "warm"})"));

    names = {};
    addAll();
    const Json again = watch("reading.issueView")->value();
    CHECK(again["order"] == Json("oldest"));
    CHECK(again["unread"] == Json(true));
    CHECK(open(64, "12")->value()["paper"] == Json("warm"));
    member.become("user_bo");
    CHECK(watch("reading.issueView")->value()["order"] == Json("newest"));
}

TEST_CASE_FIXTURE(Fixture, "the titles of comics begin with their first issue, and have an order of their own")
{
    const auto comics = watch("reading.issueView", R"({"kind": "comic"})");
    const auto magazines = watch("reading.issueView", R"({"kind": "magazine"})");
    CHECK(comics->value()["order"] == Json("oldest"));
    CHECK(magazines->value()["order"] == Json("newest"));
    REQUIRE(call("reading.setIssueView", R"({"kind": "comic", "order": "newest"})"));
    REQUIRE(call("reading.setIssueView", R"({"kind": "magazine", "order": "oldest"})"));
    CHECK(comics->value()["order"] == Json("newest"));
    CHECK(magazines->value()["order"] == Json("oldest"));
    // The filter holds for both.
    REQUIRE(call("reading.setIssueView", R"({"kind": "comic", "unread": true})"));
    CHECK(magazines->value()["unread"] == Json(true));

    names = {};
    addAll();
    CHECK(watch("reading.issueView", R"({"kind": "comic"})")->value()["order"] == Json("newest"));
    CHECK(watch("reading.issueView")->value()["order"] == Json("oldest"));
}

TEST_CASE_FIXTURE(Fixture, "the issues of a title come in the order and with the filter that are given")
{
    const std::string path = "GET /api/reading/publications/harbour/issues?limit=50&page=1";
    const auto newest = watch("reading.issuesByYear", R"({"publicationId": "harbour", "order": "newest", "unread": false})");
    answer(path, "[]");
    CHECK(newest->value()["value"]["message"] == Json("This title has no issues."));

    const auto oldest = watch("reading.issuesByYear", R"({"publicationId": "harbour", "order": "oldest", "unread": true})");
    CHECK(oldest->value()["value"]["message"] == Json(""));
    answer(path + "&sort=date_asc&unread=true", (R"([{"publicId": "old", "publication": {"title": "Harbour Weekly"}, "designation": {}}, )" + std::string(kIssue) + "]").c_str());
    CHECK(oldest->row(0)["label"] == Json("Without a year"));
    CHECK(oldest->row(1)["label"] == Json("2026"));
    CHECK(oldest->value()["value"]["message"] == Json(""));
    // The last unread one was read elsewhere.
    change("activity");
    pass(1s);
    answer(path + "&sort=date_asc&unread=true", "[]");
    CHECK(oldest->value()["value"]["message"] == Json("You have read all issues of this title."));
}

TEST_CASE_FIXTURE(Fixture, "issues that could not be loaded are not called read")
{
    const auto issues = watch("reading.issuesByYear", R"({"publicationId": "harbour", "unread": true})");
    asked("GET /api/reading/publications/harbour/issues?limit=50&page=1&unread=true").answer(500, Json::object());
    clock.settle();
    CHECK(issues->value()["failure"]["message"] == Json("Issues could not be loaded."));
    CHECK(issues->value()["value"]["message"] == Json(""));
}

TEST_CASE_FIXTURE(Fixture, "all issues of a title are marked as read, and unread again with their places")
{
    const auto title = watch("reading.publication", R"({"publicationId": "harbour"})");
    answer("GET /api/reading/publications/harbour", R"({"publicId": "harbour", "title": "Harbour Weekly", "issueCount": 60, "unreadCount": 48, "startedCount": 3, "loved": false})");
    CHECK(title->value()["value"]["readAll"]["confirm"] == Json("Mark as read"));
    const auto begun = watch("reading.continueReading");
    answer("GET /api/user/continue-reading?limit=50&page=1", (std::string("[") + kIssue + "]").c_str());

    call("reading.markAllRead", R"({"publicationId": "harbour"})");
    const char *marked = R"({"readAt": "2026-12-31T10:15:30.123456+00:00", "issues": 48, "places": [{"issue": "winter", "page": 12}]})";
    answer("PUT /api/reading/publications/harbour/read", marked);
    REQUIRE(answers.back());
    CHECK(answers.back()->value["message"] == Json("48 issues were marked as read"));
    const Json restore = answers.back()->value["restore"];
    answer("GET /api/reading/publications/harbour", R"({"publicId": "harbour", "title": "Harbour Weekly", "issueCount": 60, "unreadCount": 0, "startedCount": 0, "loved": false})");
    CHECK(title->value()["value"]["readAll"].isNull());
    answer("GET /api/user/continue-reading?limit=50&page=1", "[]");
    CHECK(begun->value()["rows"].empty());

    call("reading.undoAllRead", restore.dump().c_str());
    CHECK(asked("POST /api/reading/publications/harbour/read/undo").json()
          == *Json::parse(R"({"readAt": "2026-12-31T10:15:30.123456+00:00", "places": [{"issue": "winter", "page": 12}]})"));
    SUBCASE("all of them")
    {
        answer("POST /api/reading/publications/harbour/read/undo", R"({"issues": 48})");
        CHECK(answers.back()->value["message"] == Json("48 issues are unread again"));
        CHECK(asked("GET /api/reading/publications/harbour").isOpen());
        CHECK(asked("GET /api/user/continue-reading?limit=50&page=1").isOpen());
    }
    SUBCASE("one, since the member has opened the others")
    {
        answer("POST /api/reading/publications/harbour/read/undo", R"({"issues": 1})");
        CHECK(answers.back()->value["message"] == Json("1 issue is unread again"));
    }
    SUBCASE("none")
    {
        answer("POST /api/reading/publications/harbour/read/undo", R"({"issues": 0})");
        CHECK(answers.back()->value["message"] == Json("Nothing was changed."));
    }
    SUBCASE("refused")
    {
        asked("POST /api/reading/publications/harbour/read/undo").answer(500, Json::object());
        clock.settle();
        CHECK(answers.back().error().message == "The issues could not be marked as unread. Try again.");
    }
}

TEST_CASE_FIXTURE(Fixture, "marking all issues as read that changed nothing offers no way back")
{
    call("reading.markAllRead", R"({"publicationId": "harbour"})");
    answer("PUT /api/reading/publications/harbour/read", R"({"readAt": "2026-12-31T10:15:30.123456+00:00", "issues": 0, "places": []})");
    CHECK(answers.back()->value["message"] == Json("All issues are read already."));
    CHECK(answers.back()->value["restore"].isNull());

    call("reading.markAllRead", R"({"publicationId": "harbour"})");
    answer("PUT /api/reading/publications/harbour/read", R"({"readAt": "2026-12-31T10:16:30.123456+00:00", "issues": 1, "places": []})");
    CHECK(answers.back()->value["message"] == Json("1 issue was marked as read"));

    call("reading.markAllRead", R"({"publicationId": "harbour"})");
    asked("PUT /api/reading/publications/harbour/read").answer(500, Json::object());
    clock.settle();
    CHECK(answers.back().error().message == "The issues could not be marked as read. Try again.");
}

TEST_CASE_FIXTURE(Fixture, "a loved title is loved everywhere once the server has it, and stands first where loved ones do")
{
    const char *titles = R"([{"publicId": "garden", "title": "Garden Almanac", "loved": false}, {"publicId": "harbour", "title": "Harbour Weekly", "loved": false}])";
    const std::string home = "GET /api/reading/publications?limit=50&page=1&sort=loved_desc";
    const auto list = watch("reading.publications", R"({"lovedFirst": true})");
    answer(home, titles);
    CHECK(list->row(1)["favorite"] == Json(false));
    const auto title = watch("reading.publication", R"({"publicationId": "harbour"})");
    answer("GET /api/reading/publications/harbour", R"({"publicId": "harbour", "title": "Harbour Weekly", "loved": false})");
    const auto other = watch("reading.publication", R"({"publicationId": "garden"})");
    answer("GET /api/reading/publications/garden", R"({"publicId": "garden", "title": "Garden Almanac", "loved": false})");
    const auto issues = watch("reading.issues", R"({"publicationId": "harbour"})");
    answer("GET /api/reading/publications/harbour/issues?limit=50&page=1", "[]");

    call("favorites.set", R"({"kind": "publication", "publicId": "harbour", "favorite": true})");
    answer("PUT /api/user/publications/loved/harbour", R"({"publicationPublicId": "harbour", "favorited": true})");
    REQUIRE(answers.back());
    CHECK(answers.back()->value["message"] == Json("Added to Favorites."));
    CHECK(title->value()["value"]["favorite"] == Json(true));
    CHECK(other->value()["value"]["favorite"] == Json(false));
    // The order of the list is the server's. The issues do not change with a love.
    CHECK(asking() == std::vector<std::string>{home});
    answer(home, R"([{"publicId": "harbour", "title": "Harbour Weekly", "loved": true}, {"publicId": "garden", "title": "Garden Almanac", "loved": false}])");
    CHECK(list->row(0)["favorite"] == Json(true));

    call("favorites.set", R"({"kind": "publication", "publicId": "harbour", "favorite": false})");
    asked("DELETE /api/user/publications/loved/harbour").answer(500, Json::object());
    clock.settle();
    CHECK(answers.back().error().message == "Could not update Favorites. Try again.");
    CHECK(title->value()["value"]["favorite"] == Json(true));
    // A later answer of the server counts again.
    change("activity");
    pass(1s);
    answer("GET /api/reading/publications/harbour", R"({"publicId": "harbour", "title": "Harbour Weekly", "loved": false})");
    CHECK(title->value()["value"]["favorite"] == Json(false));
}

TEST_CASE_FIXTURE(Fixture, "a title that a search found shows a love too, and has no list among the favorites")
{
    const auto found = watch("search.reading", R"({"q": "harbour"})");
    const char *titles = "GET /api/reading/publications?limit=12&q=harbour";
    answer(titles, R"([{"publicId": "harbour", "title": "Harbour Weekly", "loved": false}])");
    answer("GET /api/reading/issues?limit=12&q=harbour", "[]");
    call("favorites.set", R"({"kind": "publication", "publicId": "harbour", "favorite": true})");
    answer("PUT /api/user/publications/loved/harbour", R"({"publicationPublicId": "harbour", "favorited": true})");
    answer(titles, R"([{"publicId": "harbour", "title": "Harbour Weekly", "loved": true}])");
    CHECK(found->value()["value"]["titles"].at(0)["favorite"] == Json(true));

    const std::size_t sent = http.count();
    CHECK(watch("favorites.state", R"({"kind": "publication", "publicId": "harbour"})")->value()["value"].isNull());
    CHECK(http.count() == sent);

    call("favorites.setAll", R"({"kind": "publication", "publicIds": ["harbour", "garden"], "favorite": false})");
    asked("DELETE /api/user/publications/loved/harbour").answer(200, Json::object());
    asked("DELETE /api/user/publications/loved/garden").answer(200, Json::object());
    clock.settle();
    CHECK(answers.back()->value["message"] == Json("2 titles removed from Favorites."));
}
