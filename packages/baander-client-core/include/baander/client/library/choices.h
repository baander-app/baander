#pragma once

#include "baander/client/base/json.h"

#include <algorithm>
#include <array>
#include <cstddef>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** One of the values that a person chooses from, with the name that a client sends and the word in the menu. */
template<class Value>
struct Choice
{
    Value value;
    const char *name;
    const char *label;
};

template<class Value, std::size_t Count>
const char *nameOf(const std::array<Choice<Value>, Count> &choices, Value value)
{
    return std::ranges::find(choices, value, &Choice<Value>::value)->name;
}

template<class Value, std::size_t Count>
std::optional<Value> valueOf(const std::array<Choice<Value>, Count> &choices, std::string_view name)
{
    const auto choice = std::ranges::find_if(choices, [name](const Choice<Value> &one) { return one.name == name; });
    return choice == choices.end() ? std::nullopt : std::optional(choice->value);
}

/** False for a name that is no choice. Without one the field stays. */
template<class Value, std::size_t Count>
bool take(Value &field, const std::array<Choice<Value>, Count> &choices, const Json &given)
{
    if (given.isNull()) return true;
    const auto value = valueOf(choices, given.string());
    field = value.value_or(field);
    return value.has_value();
}

/** The entries of a menu, each with `value` and `label`. */
template<class Value, std::size_t Count>
Json entries(const std::array<Choice<Value>, Count> &choices)
{
    Json entries = Json::array();
    for (const auto &choice : choices) entries.append(Json::object({{"value", choice.name}, {"label", choice.label}}));
    return entries;
}

} // namespace baander::client
