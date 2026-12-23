#include "baander/client/admin/scheduler.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <optional>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

constexpr std::array<std::string_view, 8> kWeekdays{"Sunday", "Monday", "Tuesday", "Wednesday", "Thursday", "Friday", "Saturday", "Sunday"};

std::vector<std::string_view> cronFields(std::string_view expression)
{
    std::vector<std::string_view> fields;
    for (const std::string_view part : split(expression, ' ')) {
        if (const std::string_view field = trimmed(part); !field.empty()) fields.push_back(field);
    }
    return fields;
}

bool isDigits(std::string_view text)
{
    return !text.empty() && std::ranges::all_of(text, [](char c) { return c >= '0' && c <= '9'; });
}

/** `5` of the field that says every fifth. */
std::optional<std::string> stepOf(std::string_view field)
{
    if (!field.starts_with("*/") || !isDigits(field.substr(2))) return std::nullopt;
    return std::string(field.substr(2));
}

std::string twoDigits(std::string_view number)
{
    return (number.size() < 2 ? "0" : "") + std::string(number);
}

std::unexpected<Failure> refused(std::string reason)
{
    return std::unexpected(failure("invalid_job", std::move(reason)));
}

/** Nothing for a text that is no value of the type. */
std::optional<Json> parameterValue(const std::string &type, std::string_view text)
{
    if (type == "boolean") return Json(text == "true" || text == "1");
    if (type != "integer" && type != "number") return Json(text);
    const auto number = enteredNumber(text);
    if (!number || (type == "integer" && !number->isInteger())) return std::nullopt;
    return number;
}

Json parameterList(const Json &parameters)
{
    Json list = Json::array();
    for (const auto &[key, parameter] : parameters.members()) {
        list.append(Json::object({
            {"key", key},
            {"type", parameter["type"].maybeString().value_or("string")},
            {"description", parameter["description"].string()},
            {"default", parameter["default"]},
            {"required", parameter["required"].boolean()},
        }));
    }
    return list;
}

} // namespace

std::string scheduleText(std::string_view expression)
{
    const std::vector<std::string_view> fields = cronFields(expression);
    const std::string unexplained(expression);
    if (fields.size() != 5) return unexplained;
    const std::string_view minute = fields[0];
    const std::string_view hour = fields[1];
    const std::string_view day = fields[2];
    const std::string_view weekday = fields[4];
    if (fields[3] != "*") return unexplained;
    if (day == "*" && weekday == "*") {
        const auto minutes = stepOf(minute);
        const auto hours = stepOf(hour);
        if (hour == "*" && minute == "*") return "Runs every minute";
        if (hour == "*" && minutes) return "Runs every " + *minutes + " minutes";
        if (hour == "*" && minute == "0") return "Runs at the start of every hour";
        if (minute == "0" && hours) return "Runs every " + *hours + " hours";
    }
    if (!isDigits(minute) || !isDigits(hour)) return unexplained;
    const std::string at = " at " + twoDigits(hour) + ':' + twoDigits(minute);
    if (weekday == "*" && day == "*") return "Runs daily" + at;
    if (weekday == "*" && day == "1") return "Runs on the 1st of every month" + at;
    if (weekday == "*" && isDigits(day)) return "Runs on day " + std::string(day) + " of every month" + at;
    if (day == "*" && weekday.size() == 1 && weekday[0] >= '0' && weekday[0] <= '7') {
        return "Runs every " + std::string(kWeekdays[static_cast<std::size_t>(weekday[0] - '0')]) + at;
    }
    return unexplained;
}

void describeScheduledJob(Json &job)
{
    const std::string status = job["status"].string();
    const auto description = job["description"].maybeString();
    Json actions = Json::array();
    if (status == "active") actions.append("pause");
    if (status == "paused") actions.append("resume");
    if (status == "active" || status == "paused") actions.append("disable");
    if (status == "disabled") actions.append("enable");
    actions.append("trigger");
    job.set("actions", std::move(actions));
    job.set("summary", job["expression"].string() + " · " + job["jobType"].string() + ' ' + job["command"].string()
        + (description ? " · " + *description : std::string()));
}

void describeScheduleCommands(Json &commands)
{
    for (const char *type : {"messenger", "console"}) {
        Json list = Json::array();
        const Json group = commands[type];
        for (const auto &[name, command] : group.members()) {
            list.append(Json::object({
                {"name", name},
                {"description", command["description"].string()},
                {"parameters", parameterList(command["parameters"])},
            }));
        }
        commands.set(type, std::move(list));
    }
}

std::expected<Json, Failure> scheduledJobToSave(const Json &entered)
{
    const std::string name(trimmed(entered["name"].string()));
    const std::string expression(trimmed(entered["expression"].string()));
    const std::string description(trimmed(entered["description"].string()));
    if (name.empty()) return refused("Name is required.");
    if (expression.empty()) return refused("Schedule expression is required.");
    if (entered["command"].string().empty()) return refused("Command is required.");

    Json parameters = Json::object();
    for (const Json &parameter : entered["parameters"].items()) {
        const std::string text(trimmed(parameter["text"].string()));
        if (text.empty()) continue;
        auto value = parameterValue(parameter["type"].string(), text);
        if (!value) return refused("Parameters must match their declared integer or number types.");
        parameters.set(parameter["key"].string(), std::move(*value));
    }

    Json job = Json::object({
        {"name", name},
        {"expression", expression},
        {"jobType", entered["jobType"]},
        {"command", entered["command"]},
        {"description", description.empty() ? Json() : Json(description)},
    });
    if (!parameters.empty()) job.set("parameters", std::move(parameters));
    return job;
}

} // namespace baander::client
