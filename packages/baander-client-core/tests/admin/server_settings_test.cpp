#include "baander/client/admin/server_settings.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

const Json kDays = Json::object({{"key", "logs.days"}, {"type", "integer"}, {"min", 1}, {"max", 90}});

std::expected<Json, Failure> saved(const Json &definition, Json value)
{
    return settingToSave(Json::object({{"definition", definition}, {"value", std::move(value)}}));
}

} // namespace

TEST_CASE("a number outside the range of its setting names the range")
{
    CHECK(saved(kDays, "0").error().message == "Value must be at least 1.");
    CHECK(saved(kDays, "91").error().message == "Value must be at most 90.");
    CHECK(*saved(kDays, " 90 ") == Json::object({{"settings", Json::object({{"logs.days", 90}})}}));
    for (const char *text : {"", "1.5", "seven", "1 2"}) {
        CAPTURE(text);
        CHECK(saved(kDays, text).error().message == "Enter a whole number.");
    }
    const Json open = Json::object({{"key", "k"}, {"type", "integer"}, {"min", nullptr}});
    CHECK((*saved(open, "-5"))["settings"]["k"] == Json(-5));
}

TEST_CASE("a value keeps the type that its setting has")
{
    const Json mode = Json::object({{"key", "mode"}, {"type", "enum"}, {"options", Json::array({
        Json::object({{"label", "Two"}, {"value", 2}}), Json::object({{"label", "Auto"}, {"value", "auto"}})})}});
    CHECK((*saved(mode, "2"))["settings"]["mode"] == Json(2));
    CHECK((*saved(mode, "auto"))["settings"]["mode"] == Json("auto"));
    CHECK((*saved(Json::object({{"key", "on"}, {"type", "boolean"}}), false))["settings"]["on"] == Json(false));
    CHECK((*saved(Json::object({{"key", "name"}, {"type", "string"}}), " Home "))["settings"]["name"] == Json(" Home "));
}

TEST_CASE("the settings of the server are shown by group in its order")
{
    const auto definition = [](const char *key, const char *scope, Json group) {
        return Json::object({{"key", key}, {"scope", scope}, {"group", std::move(group)}});
    };
    const Json::Array groups = settingGroups({definition("a", "system", "Logs"), definition("b", "user", "Player"), definition("c", "system", nullptr), definition("d", "system", "Logs")});
    REQUIRE(groups.size() == 2);
    CHECK(groups[0]["title"] == Json("Logs"));
    CHECK(groups[0]["definitions"].size() == 2);
    CHECK(groups[1]["title"] == Json("General"));
}
