#include "support/print.h"

#include <doctest/doctest.h>

#include <limits>

using namespace baander::client;

TEST_CASE("reading a json value")
{
    const Json json = *Json::parse(R"({"a":1,"half":0.5,"on":true,"text":"æ","list":[1,"two",null],"none":null})");

    SUBCASE("the right type gives the value")
    {
        CHECK(json["a"].integer() == 1);
        CHECK(json["a"].number() == 1.0);
        CHECK(json["half"].number() == 0.5);
        CHECK(json["on"].boolean());
        CHECK(json["text"].string() == "æ");
        CHECK(json["list"].size() == 3);
        CHECK(json["list"].at(1).string() == "two");
    }
    SUBCASE("another type gives the default")
    {
        CHECK(json["a"].string().empty());
        CHECK(json["a"].string("none") == "none");
        CHECK(json["text"].integer(7) == 7);
        CHECK(json["half"].integer(7) == 7);
        CHECK_FALSE(json["text"].boolean());
        CHECK_FALSE(json["a"].maybeString());
        CHECK(json["a"].items().empty());
    }
    SUBCASE("what is missing is null, however deep")
    {
        CHECK(json["b"]["c"].at(4)["d"].isNull());
        CHECK_FALSE(json.contains("b"));
        CHECK(json.contains("none"));
        CHECK(json["list"].at(3).isNull());
    }
}

TEST_CASE("numbers survive")
{
    CHECK(Json::parse("9007199254740993")->dump() == "9007199254740993");
    CHECK(Json::parse("-9223372036854775808")->integer() == std::numeric_limits<std::int64_t>::min());
    CHECK(Json::parse("18446744073709551615")->number() == doctest::Approx(1.8446744073709552e19));
    CHECK(Json::parse("0.1")->dump() == "0.1");
    CHECK(Json::parse("1e-7")->dump() == "1e-07");
    CHECK(Json(3.0).isInteger());
    CHECK(Json::parse("3.0") == Json(3));
    CHECK(Json(std::numeric_limits<double>::infinity()).dump() == "null");
}

TEST_CASE("objects are equal whatever the order of their members")
{
    CHECK(Json::parse(R"({"a":1,"b":{"c":[1,2],"d":null}})") == Json::parse(R"({"b":{"d":null,"c":[1,2]},"a":1})"));
    CHECK(Json::parse(R"({"a":[1,2]})") != Json::parse(R"({"a":[2,1]})"));
    CHECK(Json::parse(R"({"a":null})") != Json::object());
}

TEST_CASE("objects stay whole while their array grows")
{
    Json list = Json::array();
    for (int index = 0; index < 20; ++index) list.append(Json::object({{"index", index}, {"name", "entry"}}));
    for (int index = 0; index < 20; ++index) {
        CHECK(list.at(static_cast<std::size_t>(index)) == Json::object({{"index", index}, {"name", "entry"}}));
    }
}

TEST_CASE("writing json")
{
    CHECK(Json::object({{"b", 1}, {"a", Json::array({true, nullptr, "x"})}}).dump() == R"({"a":[true,null,"x"],"b":1})");
    CHECK(Json("quote \" back \\ line \n unit \x1f slash / æ").dump() == "\"quote \\\" back \\\\ line \\n unit \\u001f slash / æ\"");
    CHECK(Json(std::string("a\xFF\xC3")).dump() == "\"a\xEF\xBF\xBD\xEF\xBF\xBD\"");
    CHECK(Json(std::string("nul\0byte", 8)).dump() == R"("nul\u0000byte")");
    CHECK(Json::parse(R"("😀")")->string() == "😀");
}

TEST_CASE("text that is not json is refused")
{
    for (const char *text : {"", " ", "{", "[1,]", "{\"a\":1,}", "{a:1}", "nul", "1 2", "\"\\x\"", "[1", "01", "\"\xFF\""}) {
        CAPTURE(text);
        CHECK_FALSE(Json::parse(text));
    }
    const std::string deep(10'000, '[');
    CHECK_FALSE(Json::parse(deep));
    CHECK_FALSE(Json::parse(deep + std::string(10'000, ']')));
    CHECK(Json::parse(std::string(Json::kMaxDepth, '[') + std::string(Json::kMaxDepth, ']')));
}

TEST_CASE("a part of a temporary outlives it")
{
    const auto answer = [] {
        return Json::object({{"rows", Json::array({Json::object({{"name", "a name too long to be kept in the string itself"}})})}});
    };
    std::vector<std::string> names;
    for (const Json &row : answer()["rows"].items()) names.push_back(row["name"].string());
    for (const auto &[name, value] : answer().members()) names.push_back(name + std::to_string(value.size()));
    const Json &row = answer()["rows"].at(0);
    CHECK(names == std::vector<std::string>{"a name too long to be kept in the string itself", "rows1"});
    CHECK(row["name"].string() == names.front());
    CHECK(answer()["other"].isNull());
    CHECK(Json("text").items().empty());
    CHECK(Json("text")["rows"].isNull());
    CHECK(answer().at(0).isNull());
}

TEST_CASE("any json value as text")
{
    CHECK(asText("a") == "a");
    CHECK(asText(1.5) == "1.5");
    CHECK(asText(Json()).empty());
    CHECK(dumpedText("a") == "a");
    CHECK(dumpedText(Json()) == "null");
    CHECK(textsOf(Json::array({"a", 1, "b"})) == std::vector<std::string>{"a", "", "b"});
}

TEST_CASE("changing json")
{
    Json json;
    json.set("a", 1).set("b", Json::array()).setPresent("c", Json()).setPresent("d", "x");
    json.member("b").append(2);
    json.remove("a");
    json.remove("unknown");
    CHECK(json.dump() == R"({"b":[2],"d":"x"})");
    CHECK(Json(std::optional<std::string>()).isNull());
    CHECK(Json(std::optional(5)).integer() == 5);
}
