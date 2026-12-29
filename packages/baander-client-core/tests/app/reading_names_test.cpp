#include "baander/client/app/reading_names.h"

#include "library/live_data_fixture.h"
#include "support/fake_files.h"
#include "support/print.h"

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Member final : SignedInAccount
{
    explicit Member(ApiClient &client) : client_(client) { account_.id = "user_anna"; }

    ApiClient &api() override { return client_; }
    bool isAuthenticated() const override { return signedIn; }
    const Account &account() const override { return account_; }
    void refreshProfile() override {}
    void become(std::string id) { account_.id = std::move(id); }

    bool signedIn = true;

private:
    ApiClient &client_;
    Account account_;
};

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"catalog", "activity"};
        addReadingNames(names, clock.loop, member, live);
        goLive();
        clock.settle();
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
        answer("GET /api/reading/issues/winter", (R"({"publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly"},
            "designation": {"date": "2026-12-31"}, "state": "readable", "hasText": )" + std::string(hasText) + R"(, "pageSizes": [], "canDownload": true,
            "reading": {"page": )" + std::string(page) + R"(, "readAt": null}, "pageCount": )" + std::to_string(pageCount) + "}").c_str());
        CHECK(reader->value()["status"] == Json("reading"));
        return reader;
    }
    /** What was reported of the position last. */
    Json position() { return asked("PUT /api/reading/issues/winter/position").json(); }

    /** Of the issue that open() opens. */
    const char *hasText = "false";
    Member member{api};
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
    call("reading.retryPage", R"({"page": 1})");
    CHECK(page()["problemText"] == Json(""));
    asked("GET /api/reading/issues/winter/pages/1?width=1600").answer(409, Json::object({{"reason", "damaged"}}));
    CHECK(page()["problemText"] == Json("Damaged file"));
    CHECK(page()["mayRetry"] == Json(false));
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
    CHECK(asking().size() == 3);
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
    CHECK(found->value()["value"]["message"] == Json("No page has these words. Issues without searchable text are never found."));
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
        CHECK(message() == "Add a date, a week or a number to find an issue.");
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

    // They are there when the list opens again, and the same words are not asked for again.
    CHECK(watch("reading.readerSearch")->value()["pages"].size() == 3);
    call("reading.find", R"({"q": "harbour"})");
    CHECK(std::ranges::none_of(asking(), [](const std::string &request) { return request.contains("search"); }));

    call("reading.find", R"({"q": "ferry"})");
    auto &old = asked("GET /api/reading/issues/winter/search?q=ferry");
    call("reading.find", R"({"q": "quay"})");
    CHECK(old.cancelled);
    CHECK(search->value()["pages"].empty());
    answer("GET /api/reading/issues/winter/search?q=quay", R"({"total": 0, "pages": []})");
    CHECK(search->value()["message"] == Json("No page has these words."));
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
    CHECK(search->value()["message"] == Json("This issue has no searchable text."));
}
