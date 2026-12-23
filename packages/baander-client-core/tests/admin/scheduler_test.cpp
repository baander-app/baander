#include "baander/client/admin/scheduler.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <utility>

using namespace baander::client;

TEST_CASE("a schedule is explained in a sentence")
{
    constexpr std::pair<const char *, const char *> kSchedules[]{
        {"* * * * *", "Runs every minute"},
        {"*/15 * * * *", "Runs every 15 minutes"},
        {"0 * * * *", "Runs at the start of every hour"},
        {"0 */6 * * *", "Runs every 6 hours"},
        {"5 6 * * *", "Runs daily at 06:05"},
        {"0  0 * * 1", "Runs every Monday at 00:00"},
        {"0 0 * * 7", "Runs every Sunday at 00:00"},
        {"30 12 1 * *", "Runs on the 1st of every month at 12:30"},
        {"30 12 15 * *", "Runs on day 15 of every month at 12:30"},
        // What no short sentence says stays as it is.
        {"0 0 1 1 *", "0 0 1 1 *"},
        {"0 0 * * 1-5", "0 0 * * 1-5"},
        {"0 0 * * 8", "0 0 * * 8"},
        {"5 * * * *", "5 * * * *"},
        {"@daily", "@daily"},
        {"", ""},
    };
    for (const auto &[expression, text] : kSchedules) CHECK(scheduleText(expression) == text);
}

TEST_CASE("a job offers the changes that its status allows")
{
    const auto actions = [](const char *status) {
        Json job = Json::object({{"status", status}, {"expression", "0 6 * * *"}, {"jobType", "console"}, {"command", "app:clean"}});
        describeScheduledJob(job);
        CHECK(job["summary"] == Json("0 6 * * * · console app:clean"));
        return job["actions"];
    };
    CHECK(actions("active") == Json::array({"pause", "disable", "trigger"}));
    CHECK(actions("paused") == Json::array({"resume", "disable", "trigger"}));
    CHECK(actions("disabled") == Json::array({"enable", "trigger"}));
}

TEST_CASE("commands are lists with their parameters")
{
    Json commands = Json::object({
        {"messenger", Json::object({{"Scan", Json::object({{"description", "Scans"}, {"parameters", Json::object({{"depth", Json::object({{"type", "integer"}, {"default", 2}, {"required", true}})}})}})},
                                    {"Clean", Json::object()}})},
        {"console", Json::array()},
    });
    describeScheduleCommands(commands);
    REQUIRE(commands["messenger"].size() == 2);
    CHECK(commands["messenger"].at(0)["name"] == Json("Clean"));
    CHECK(commands["messenger"].at(0)["parameters"] == Json::array());
    CHECK(commands["messenger"].at(1)["parameters"].at(0)
          == Json::object({{"key", "depth"}, {"type", "integer"}, {"description", ""}, {"default", 2}, {"required", true}}));
    CHECK(commands["console"] == Json::array());
}

TEST_CASE("a job is saved with parameters of their declared types")
{
    const auto parameter = [](const char *key, const char *type, const char *text) {
        return Json::object({{"key", key}, {"type", type}, {"text", text}});
    };
    Json form = Json::object({{"name", " Clean "}, {"expression", "0 6 * * *"}, {"jobType", "console"}, {"command", "app:clean"}, {"description", " "}});
    CHECK(*scheduledJobToSave(form) == Json::object({{"name", "Clean"}, {"expression", "0 6 * * *"}, {"jobType", "console"}, {"command", "app:clean"}, {"description", nullptr}}));

    form.set("parameters", Json::array({parameter("days", "integer", "7"), parameter("share", "number", "0.5"), parameter("dry", "boolean", "true"),
                                        parameter("path", "string", "/tmp"), parameter("none", "integer", " ")}));
    CHECK((*scheduledJobToSave(form))["parameters"] == Json::object({{"days", 7}, {"share", 0.5}, {"dry", true}, {"path", "/tmp"}}));

    form.set("parameters", Json::array({parameter("days", "integer", "7.5")}));
    CHECK(scheduledJobToSave(form).error().message == "Parameters must match their declared integer or number types.");
    form.set("command", "");
    CHECK(scheduledJobToSave(form).error().message == "Command is required.");
    form.set("expression", " ");
    CHECK(scheduledJobToSave(form).error().message == "Schedule expression is required.");
    form.set("name", " ");
    CHECK(scheduledJobToSave(form).error().message == "Name is required.");
}
