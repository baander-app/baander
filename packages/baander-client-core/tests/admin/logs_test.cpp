#include "baander/client/admin/logs.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <memory>
#include <string>
#include <string_view>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

/** A record of this second of a minute. */
Json record(std::string id, int second)
{
    const std::string at = (second < 10 ? "0" : "") + std::to_string(second);
    return Json::object({{"id", std::move(id)}, {"timestamp", "2026-12-22T11:59:" + at + ".000000Z"}, {"message", "said"}});
}

std::string ids(const Json::Array &records)
{
    std::string text;
    for (const Json &one : records) text += one["id"].string();
    return text;
}

/** What a list shows that follows the changes. */
struct Copy
{
    void apply(const LogRecords::Change &change)
    {
        if (change.reset) records.clear();
        for (const LogRecords::Insertion &insertion : change.inserted) {
            REQUIRE(insertion.at <= records.size());
            records.insert(records.begin() + static_cast<std::ptrdiff_t>(insertion.at), insertion.records.begin(), insertion.records.end());
        }
        REQUIRE(change.count <= records.size());
        records.resize(change.count);
    }
    Json::Array records;
};

struct Fixture : test::LiveDataFixture
{
    Fixture()
    {
        families = {"admin-runtime"};
        goLive();
        first = http.count();
    }

    void open(Json filter)
    {
        view = std::make_unique<LogView>(clock.loop, api, live, std::move(filter));
        view->setShown(true);
        view->reload();
    }
    void answer(Json::Array records, Json cursor = {}, Json coverage = Json::object({{"complete", true}, {"reasons", Json::array()}}))
    {
        http.last().answer(200, Json::object({{"data", Json::object({{"items", std::move(records)}, {"nextCursor", std::move(cursor)},
                                                                      {"snapshot", Json::object({{"id", "s1"}})}, {"coverage", std::move(coverage)}})}}));
    }
    std::size_t asked() const { return http.count() - first; }
    std::string address() { return http.last().target(); }
    std::string shown() const { return ids(view->records().records()); }

    std::unique_ptr<LogView> view;
    std::size_t first = 0;
};

bool has(std::string_view text, std::string_view part) { return text.find(part) != std::string_view::npos; }

} // namespace

TEST_CASE("records from the history and the tail merge in order and without doubles")
{
    LogRecords list;
    Copy copy;
    CHECK(list.merge({record("c", 30), record("a", 10)}) == 2);
    copy.apply(list.takeChange());
    CHECK(list.merge({record("b", 20), record("c", 30), record("e", 50), record("d", 40)}) == 3);
    const LogRecords::Change change = list.takeChange();
    CHECK(change.inserted.size() == 2);
    copy.apply(change);
    CHECK(ids(list.records()) == "edcba");
    CHECK(ids(copy.records) == "edcba");

    // Records of one moment have one order, whichever answer brought them.
    list.merge({record("g", 40), record("f", 40)});
    copy.apply(list.takeChange());
    CHECK(ids(list.records()) == "egfdcba");
    CHECK(ids(copy.records) == "egfdcba");

    list.dropBefore(*parseIsoTime("2026-12-22T11:59:30Z"));
    copy.apply(list.takeChange());
    CHECK(ids(copy.records) == "egfdc");
    CHECK(list.merge({record("a", 10)}) == 1);

    list.clear();
    list.merge({record("z", 1)});
    copy.apply(list.takeChange());
    CHECK(ids(copy.records) == "z");
}

TEST_CASE("the list stops at 5,000 records and drops the oldest")
{
    LogRecords list;
    Copy copy;
    Json::Array many;
    for (int at = 0; at < 6'000; ++at) {
        Json one = record(std::to_string(at), 0);
        one.set("timestamp", isoTime(*parseIsoTime("2026-12-22T10:00:00Z") + seconds(at)));
        many.push_back(std::move(one));
    }
    list.merge(Json::Array(many.begin(), many.begin() + 4'999));
    copy.apply(list.takeChange());
    CHECK_FALSE(list.isFull());
    list.merge(Json::Array(many.begin() + 4'999, many.end()));
    copy.apply(list.takeChange());
    CHECK(list.isFull());
    CHECK(list.size() == 5'000);
    CHECK(list.records().front()["id"] == Json("5999"));
    CHECK(list.records().back()["id"] == Json("1000"));
    CHECK(copy.records == list.records());
    // One that was dropped is new again.
    CHECK(list.merge({many[0]}) == 1);
    CHECK(list.size() == 5'000);
    CHECK(list.records().back()["id"] == Json("1000"));
}

TEST_CASE("a filter is sent with fixed times")
{
    const WallTime now = *parseIsoTime("2026-12-22T12:00:00Z");
    const auto resolved = [now](Json filter) { return resolvedLogFilter(filter, now); };
    CHECK(*resolved(Json::object({{"range", "1h"}, {"levels", Json::array({"error"})}, {"sources", Json::array()}, {"search", ""}}))
          == Json::object({{"since", "2026-12-22T11:00:00.000Z"}, {"until", "2026-12-22T12:00:00.000Z"}, {"levels", Json::array({"error"})}}));
    CHECK((*resolved(Json::object({{"range", "1mo"}})))["since"] == Json("2026-11-22T12:00:00.000Z"));
    CHECK((*resolvedLogFilter(Json::object({{"range", "1mo"}}), *parseIsoTime("2026-03-31T12:00:00Z")))["since"] == Json("2026-02-28T12:00:00.000Z"));
    CHECK((*resolved(Json::object({{"range", "1y"}})))["since"] == Json("2025-12-22T12:00:00.000Z"));
    CHECK(*resolved(Json::object({{"range", "custom"}, {"since", "2026-12-22T10:00:00+01:00"}, {"until", ""}}))
          == Json::object({{"since", "2026-12-22T09:00:00.000Z"}}));
    CHECK(isMovingLogRange(Json::object({{"range", "5m"}})));
    CHECK_FALSE(isMovingLogRange(Json::object({{"range", "custom"}})));

    CHECK(resolved(Json::object({{"since", "yesterday"}})).error().message == "Since must be a valid ISO date/time.");
    CHECK(resolved(Json::object({{"until", "soon"}})).error().message == "Until must be a valid ISO date/time.");
    CHECK(resolved(Json::object({{"since", "2026-12-22T10:00:00Z"}, {"until", "2026-12-22T09:00:00Z"}})).error().message
          == "Since must be before or equal to Until.");
}

TEST_CASE("a record and a table lose terminal codes")
{
    Json one = record("a", 1);
    one.set("message", "\x1b[31mfailed\x1b[0m\n  at\tline 1");
    one.set("context", Json::object({{"command", Json::array({"\x1b[1mls"})}}));
    describeLogRecord(one);
    CHECK(one["message"] == Json("failed\n  at\tline 1"));
    CHECK(one["line"] == Json("failed at line 1"));
    CHECK(one["context"]["command"].at(0) == Json("ls"));

    one.set("message", std::string(1'999, 'x') + "å and more");
    describeLogRecord(one);
    CHECK(one["line"] == Json(std::string(1'999, 'x')));

    Json table = Json::object({{"rows", Json::array({Json::array({nullptr, 3, "\x1b[1merror"})})}});
    describeLogTable(table);
    CHECK(table["rows"].at(0) == Json::array({"NULL", "3", "error"}));
}

TEST_CASE_FIXTURE(Fixture, "the history grows on request and the newest records join it")
{
    open(Json::object({{"range", "5m"}, {"sources", Json::array({"s1", "s2"})}, {"channels", Json::array({"app"})}}));
    CHECK(view->isLoading());
    CHECK(has(address(), "/api/admin/logs/entries?"));
    for (const char *part : {"limit=200", "order=desc", "sources=s1%2Cs2", "channels%5B%5D=app", "since=2026-12-22T11%3A55%3A"}) {
        CAPTURE(address());
        CAPTURE(part);
        CHECK(has(address(), part));
    }
    answer({record("d", 40), record("c", 30)}, "older");
    Json state = view->takeState();
    CHECK_FALSE(state["loading"].boolean());
    CHECK_FALSE(state["complete"].boolean());
    CHECK(state["change"]["reset"].boolean());
    CHECK(state["value"]["count"] == Json(2));

    view->more();
    CHECK(view->takeState()["loadingMore"].boolean());
    CHECK(has(address(), "cursor=older"));
    answer({record("b", 20)});
    state = view->takeState();
    CHECK(state["complete"].boolean());
    CHECK_FALSE(state["change"]["reset"].boolean());

    const std::size_t before = asked();
    pass(5200ms);
    CHECK(asked() == before + 1);
    CHECK_FALSE(has(address(), "cursor"));
    answer({record("e", 50), record("d", 40)});
    CHECK(shown() == "edcb");
    state = view->takeState();
    CHECK(state["change"]["inserted"].size() == 1);
    CHECK(state["change"]["inserted"].at(0)["at"] == Json(0));
    CHECK(state["change"]["count"] == Json(4));
}

TEST_CASE_FIXTURE(Fixture, "a moving range loses the records that have left it")
{
    open(Json::object({{"range", "5m"}}));
    answer({record("b", 59), record("a", 1)});
    pass(5200ms);
    answer({});
    CHECK(shown() == "ba");
    view->setPaused(true);
    pass(4min + 30s);
    view->setPaused(false);
    answer({});
    CHECK(shown() == "b");
}

TEST_CASE_FIXTURE(Fixture, "a paused view reads nothing until it is released")
{
    open(Json::object({{"range", "1h"}}));
    answer({record("a", 1)});
    pass(5200ms);
    auto &newest = http.last();
    const std::size_t before = asked();
    view->setPaused(true);
    CHECK(newest.cancelled);
    change("admin-runtime");
    pass(1min);
    CHECK(asked() == before);

    view->setPaused(false);
    CHECK(asked() == before + 1);
    answer({record("b", 2)});
    CHECK(shown() == "ba");
    view->setShown(false);
    pass(1min);
    CHECK(asked() == before + 1);
}

TEST_CASE_FIXTURE(Fixture, "each read says for itself why it failed")
{
    open(Json::object({{"range", "1h"}}));
    http.last().answer(503, Json::object({{"error", Json::object({{"message", "The collector is down."}})}}));
    Json state = view->takeState();
    CHECK(state["failure"]["message"] == Json("The collector is down."));
    CHECK_FALSE(state["loading"].boolean());

    view->reload();
    answer({record("b", 2)}, "older", Json::object({{"complete", false}, {"reasons", Json::array({"node2 is away", "node2 is away"})}}));
    state = view->takeState();
    CHECK(state["failure"].isNull());
    CHECK_FALSE(state["value"]["complete"].boolean());
    CHECK(state["value"]["reasons"] == Json::array({"node2 is away"}));

    view->more();
    http.last().answer(410, Json::object({{"error", Json::object({{"message", "The snapshot has expired."}})}}));
    CHECK(view->takeState()["moreFailure"]["message"] == Json("The snapshot has expired."));

    pass(5200ms);
    http.last().answer(503, Json::object({{"error", Json::object({{"message", "The collector is down."}})}}));
    state = view->takeState();
    CHECK(state["outdated"].boolean());
    CHECK(state["refreshFailure"]["message"] == Json("The collector is down."));
    CHECK(shown() == "b");
}

TEST_CASE_FIXTURE(Fixture, "a gap between two reads is told")
{
    open(Json::object({{"range", "1h"}}));
    answer({record("a", 1)});
    pass(5200ms);
    Json::Array many;
    for (int at = 0; at < 200; ++at) many.push_back(record("n" + std::to_string(at), 30));
    answer(std::move(many));
    const Json state = view->takeState();
    CHECK_FALSE(state["value"]["complete"].boolean());
    CHECK(state["value"]["reasons"] == Json::array({"Live sampling exceeded 200 records; reload history to inspect the skipped interval."}));
}
