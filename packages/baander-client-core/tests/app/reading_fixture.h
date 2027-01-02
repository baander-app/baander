#pragma once

#include "baander/client/app/favorite_names.h"
#include "baander/client/app/reading_names.h"

#include "app/signed_in_member.h"
#include "library/live_data_fixture.h"
#include "support/fake_storage.h"
#include "support/print.h"

#include <memory>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client::test {

inline constexpr const char *kNarrow = R"({"width": 600, "height": 800})";
inline constexpr const char *kWide = R"({"width": 1200, "height": 800})";
/** A bookmark on page 40 and one with a note on page 12, as the server answers. */
inline constexpr const char *kMark40 = R"({"publicId": "m40", "kind": "bookmark", "page": 40, "note": null})";
inline constexpr const char *kMark12 = R"({"publicId": "m12", "kind": "bookmark", "page": 12, "note": "Ghita Nørby at the harbour"})";

/** The harbour library / opens again, and in another paragraph: Ghita was there. */
inline constexpr const char *kWords = R"({"page": 12, "matches": 1, "words": [
    {"text": "The", "box": [1000, 1000, 1900, 1200], "line": 0, "block": 0, "continues": false, "match": null},
    {"text": "harbour", "box": [2000, 1000, 2900, 1200], "line": 0, "block": 0, "continues": false, "match": 1},
    {"text": "library", "box": [3000, 1000, 3900, 1200], "line": 0, "block": 0, "continues": false, "match": 1},
    {"text": "opens", "box": [1000, 1300, 1900, 1500], "line": 1, "block": 0, "continues": false, "match": null},
    {"text": "again", "box": [2000, 1300, 2900, 1500], "line": 1, "block": 0, "continues": false, "match": null},
    {"text": "Ghita", "box": [1000, 2200, 1900, 2400], "line": 2, "block": 1, "continues": false, "match": null},
    {"text": "was", "box": [2000, 2200, 2900, 2400], "line": 2, "block": 1, "continues": false, "match": null},
    {"text": "there", "box": [3000, 2200, 3900, 2400], "line": 2, "block": 1, "continues": false, "match": null}]})";
inline constexpr const char *kNoWords = R"({"page": 12, "matches": 0, "words": []})";
/** "harbour library" in yellow, as the server answers. */
inline constexpr const char *kHighlight = R"({"publicId": "h1", "kind": "highlight", "page": 12, "note": null, "text": "harbour library", "color": "yellow",
    "lines": [[2000, 1000, 3900, 1200]]})";

/** The names of magazines and comics, with an issue that a test opens at a page. */
struct ReadingFixture : LiveDataFixture
{
    ReadingFixture()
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
        habits = addReaderNames(names, clock.loop, member, storage, log);
        addReadingNames(names, clock.loop, member, live, storage, log, favorites, habits);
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
    static std::string askedBy(const FakeHttp::Exchange &call)
    {
        return call.request.method + ' ' + call.target().substr(std::string_view("https://music.baander.app").size());
    }
    FakeHttp::Exchange &asked(std::string_view request)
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
        answer("GET /api/reading/issues/winter", (R"({"publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly", "language": "da", "rightToLeft": )" + std::string(rightToLeft)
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
    SignedInMember member{api};
    FakeStorage storage;
    FakeLog log;
    std::shared_ptr<ReaderHabits> habits;
    Registry names;
    std::vector<Connection> calls;
    std::vector<NamedOutcome> answers;
    const NamedOutcome waiting = std::unexpected(failure("waiting", ""));
};

inline constexpr const char *kIssue = R"({"publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly", "language": "da"},
    "designation": {"date": "2026-12-31", "year": 2026}, "state": "readable", "pageCount": 64, "reading": {"page": 12, "readAt": null}})";

} // namespace baander::client::test
