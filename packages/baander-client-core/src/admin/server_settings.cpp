#include "baander/client/admin/server_settings.h"

#include "baander/client/admin/figures.h"

#include <algorithm>
#include <string>
#include <utility>

namespace baander::client {

namespace {

std::unexpected<Failure> refused(std::string reason)
{
    return std::unexpected(failure("invalid_setting", std::move(reason)));
}

std::string textOf(const Json &value) { return value.isString() ? value.string() : value.dump(); }

std::expected<Json, Failure> wholeNumber(const Json &definition, const Json &entered)
{
    const auto number = entered.isString() ? enteredNumber(entered.string()) : std::optional(entered);
    if (!number || !number->isInteger()) return refused("Enter a whole number.");
    const Json &least = definition["min"];
    const Json &most = definition["max"];
    if (least.isNumber() && number->number() < least.number()) return refused("Value must be at least " + figureText(least) + '.');
    if (most.isNumber() && number->number() > most.number()) return refused("Value must be at most " + figureText(most) + '.');
    return *number;
}

Json chosenOption(const Json &definition, const Json &entered)
{
    const Json::Array &options = definition["options"].items();
    const auto option = std::ranges::find_if(options, [&entered](const Json &candidate) { return textOf(candidate["value"]) == textOf(entered); });
    return option == options.end() ? entered : (*option)["value"];
}

} // namespace

Json::Array settingGroups(const Json::Array &definitions)
{
    Json::Array groups;
    for (const Json &definition : definitions) {
        if (definition["scope"].string() != "system") continue;
        const std::string title = definition["group"].maybeString().value_or("General");
        auto group = std::ranges::find_if(groups, [&title](const Json &candidate) { return candidate["title"].string() == title; });
        if (group == groups.end()) group = groups.insert(groups.end(), Json::object({{"title", title}, {"definitions", Json::array()}}));
        group->member("definitions").append(definition);
    }
    return groups;
}

std::expected<Json, Failure> settingToSave(const Json &entered)
{
    const Json &definition = entered["definition"];
    const std::string type = definition["type"].string();
    Json value = entered["value"];
    if (type == "integer") {
        auto number = wholeNumber(definition, value);
        if (!number) return std::unexpected(std::move(number.error()));
        value = std::move(*number);
    } else if (type == "enum") {
        value = chosenOption(definition, value);
    }
    return Json::object({{"settings", Json::object({{definition["key"].string(), std::move(value)}})}});
}

} // namespace baander::client
