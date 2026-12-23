#include "baander/client/admin/spans.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <iterator>
#include <string>
#include <vector>

using namespace baander::client;

namespace {

Json span(const char *trace, const char *id, Json parent, std::int64_t start, std::int64_t length)
{
    Json span = Json::object({
        {"trace_id", trace}, {"span_id", id}, {"parent_span_id", std::move(parent)}, {"operation_name", std::string("work ") + id},
        {"service", "web"}, {"kind", "2"}, {"start_time_us", start}, {"duration_us", length}, {"attributes", Json::object()},
    });
    describeSpan(span);
    return span;
}

/** The spans of a trace in the order in which they are drawn, each indented by its depth. */
std::string drawn(const Json::Array &spans, const char *trace)
{
    std::vector<Json> rows;
    std::ranges::copy_if(spans, std::back_inserter(rows), [trace](const Json &row) { return row["trace_id"].string() == trace; });
    std::ranges::sort(rows, {}, [](const Json &row) { return row["trace"]["order"].integer(); });
    std::string text;
    for (const Json &row : rows) text += std::string(static_cast<std::size_t>(row["trace"]["depth"].integer()), '.') + row["span_id"].string() + ' ';
    return text;
}

const Json &named(const Json::Array &spans, const char *id)
{
    return *std::ranges::find(spans, Json(id), [](const Json &row) { return row["span_id"]; });
}

} // namespace

TEST_CASE("a trace is drawn with each span above its children")
{
    const Json::Array placed = placedInTraces({
        span("t", "query", "root", 1'500, 100), span("t", "root", nullptr, 1'000, 1'000), span("t", "parse", "root", 1'100, 200),
        span("t", "lex", "parse", 1'150, 50), span("u", "other", nullptr, 5'000, 10),
    });
    CHECK(drawn(placed, "t") == "root .parse ..lex .query ");
    CHECK(drawn(placed, "u") == "other ");

    const Json &root = named(placed, "root");
    CHECK(root["trace"]["childCount"] == Json(2));
    CHECK(root["trace"]["summary"]["spans"] == Json(4));
    CHECK(root["trace"]["summary"]["depth"] == Json(3));
    CHECK(root["trace"]["summary"]["duration"] == Json(1'000));
    CHECK_FALSE(root["trace"]["summary"]["rootMissing"].boolean());
    const Json &parse = named(placed, "parse");
    CHECK(parse["trace"]["parentKey"] == root["key"]);
    CHECK(parse["trace"]["offset"].number() == doctest::Approx(0.1));
    CHECK(parse["trace"]["length"].number() == doctest::Approx(0.2));
    CHECK_FALSE(parse["trace"].contains("summary"));
}

TEST_CASE("a span whose parent is missing becomes a root")
{
    const Json::Array placed = placedInTraces({
        span("t", "later", nullptr, 2'000, 10), span("t", "child", "gone", 1'000, 100), span("t", "below", "child", 1'010, 10),
    });
    // It keeps its place in time among the other roots.
    CHECK(drawn(placed, "t") == "child .below later ");
    CHECK(named(placed, "child")["trace"]["missingParent"].boolean());
    CHECK_FALSE(named(placed, "below")["trace"]["missingParent"].boolean());
    CHECK(named(placed, "child")["trace"]["summary"].isObject());
    CHECK_FALSE(named(placed, "child")["trace"]["summary"]["rootMissing"].boolean());

    const Json::Array alone = placedInTraces({span("t", "child", "gone", 1'000, 100)});
    CHECK(alone.front()["trace"]["summary"]["rootMissing"].boolean());
}

TEST_CASE("spans that name each other as parents are all drawn once")
{
    const Json::Array placed = placedInTraces({span("t", "a", "b", 1'000, 10), span("t", "b", "a", 1'001, 10), span("t", "c", "c", 1'002, 10), span("t", "root", nullptr, 1'003, 10)});
    CHECK(drawn(placed, "t") == "root a .b c ");
}

TEST_CASE("a span says what it is")
{
    Json failed = span("t", "a", nullptr, 1'782'122'400'000'123, 42);
    CHECK(failed["durationText"] == Json("0.042 ms"));
    CHECK(failed["shortDurationText"] == Json("42 µs"));
    CHECK(failed["startText"].string().ends_with(".000123 UTC"));
    CHECK_FALSE(failed["isError"].boolean());
    failed.set("attributes", Json::object({{"http.response.status_code", 503}}));
    describeSpan(failed);
    CHECK(failed["httpStatus"] == Json("503"));
    CHECK(failed["errorLabel"] == Json("Error 503"));
}

TEST_CASE("the limits of a duration are entered in milliseconds")
{
    Json limits = spanDurations(Json::object({{"min", " 1.5 "}, {"max", ""}}));
    CHECK(limits["min"] == Json(1500));
    CHECK(limits["max"].isNull());
    CHECK(limits["valid"].boolean());

    limits = spanDurations(Json::object({{"min", "-1"}, {"max", "long"}}));
    CHECK(limits["minError"] == Json("Enter zero or more milliseconds."));
    CHECK(limits["maxError"] == Json("Enter zero or more milliseconds."));
    CHECK_FALSE(limits["valid"].boolean());

    limits = spanDurations(Json::object({{"min", "20"}, {"max", "10"}}));
    CHECK(limits["minError"] == Json(""));
    CHECK(limits["maxError"] == Json("Less than the minimum."));
}
