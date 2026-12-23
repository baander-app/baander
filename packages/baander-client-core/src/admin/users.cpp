#include "baander/client/admin/users.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <charconv>
#include <cstdint>
#include <string>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kShortestPassword = 8;

std::unexpected<Failure> refused(std::string message)
{
    return std::unexpected(failure("invalid_input", std::move(message)));
}

std::string entered(const Json &form, std::string_view field)
{
    return std::string(trimmed(form[field].string()));
}

bool hasRole(const Json &user, const char *role)
{
    return std::ranges::contains(user["roles"].items(), Json(role));
}

std::string textOf(const Json &value)
{
    return value.isString() ? value.string() : value.dump();
}

/** `7`, `007`, `7.0` and `7e1`, but not `7.5`. */
std::optional<std::int64_t> wholeNumber(std::string_view text)
{
    text = trimmed(text);
    std::int64_t number = 0;
    const auto [end, error] = std::from_chars(text.data(), text.data() + text.size(), number);
    if (error == std::errc() && end == text.data() + text.size()) return number;
    return Json::parse(text).value_or(Json()).maybeInteger();
}

/** The user's own valid choice as text, or null. */
Json choiceOf(const Json &setting)
{
    const Json &stored = setting["storedValue"];
    return !stored.isNull() && setting["storedValueValid"].boolean() ? Json(textOf(stored)) : Json();
}

/** The value of the option that this text stands for, or null. */
Json optionOf(const Json &setting, const std::string &text)
{
    for (const Json &option : setting["options"].items()) {
        if (textOf(option["value"]) == text) return option["value"];
    }
    return {};
}

} // namespace

std::expected<Json, Failure> newUser(const Json &form)
{
    const std::string email = entered(form, "email");
    const std::string name = entered(form, "name");
    const std::string password = form["password"].string();
    if (email.empty() || name.empty() || characterCount(password) < kShortestPassword) {
        return refused("Email, name and a password of at least 8 characters are required.");
    }
    const Json roles = form["roles"].empty() ? Json::array({"ROLE_USER"}) : form["roles"];
    return Json::object({{"email", email}, {"name", name}, {"password", password}, {"roles", roles}});
}

std::expected<Json, Failure> newGuest(const Json &form)
{
    const std::string name = entered(form, "name");
    if (name.empty()) return refused("Enter the guest's name.");
    return Json::object({{"name", name}, {"expiry", form["expiry"]}, {"libraries", form["libraries"].items()}});
}

std::expected<Json, Failure> changedUser(const Json &form)
{
    const std::string name = entered(form, "name");
    const std::string email = entered(form, "email");
    if (name.empty()) return refused("Name is required.");
    if (email.empty() && form["user"]["email"].isString()) return refused("Email is required for this user.");
    Json changed = Json::object({{"name", name}});
    if (!email.empty()) changed.set("email", email);
    return changed;
}

Json assignedRoles(const Json &form)
{
    Json roles = Json::array({"ROLE_USER"});
    const bool superAdmin = form["superAdmin"].boolean();
    if (superAdmin || form["admin"].boolean()) roles.append("ROLE_ADMIN");
    if (superAdmin) roles.append("ROLE_SUPER_ADMIN");
    return Json::object({{"roles", std::move(roles)}});
}

std::expected<Json, Failure> newPassword(const Json &form)
{
    const std::string password = form["password"].string();
    if (characterCount(password) < kShortestPassword) return refused("Password must be at least 8 characters.");
    if (password != form["confirmation"].string()) return refused("Passwords do not match.");
    return Json::object({{"password", password}});
}

std::expected<Json, Failure> settingValue(const Json &form)
{
    Json value = form["value"];
    if (value.isString() && form["type"] == Json("integer")) {
        value = wholeNumber(value.string());
        if (value.isNull()) return refused("Enter a whole number for " + form["label"].string(form["key"].string()) + ".");
    } else if (value.isString() && form["type"] == Json("enum")) {
        if (Json option = optionOf(form, value.string()); !option.isNull()) value = std::move(option);
    }
    return Json::object({{"value", std::move(value)}});
}

std::optional<SettingChoice> settingChoice(const Json &setting, const Json &picked)
{
    if (picked.isNull()) return setting["storedValue"].isNull() ? std::nullopt : std::optional(SettingChoice());
    if (choiceOf(setting) == picked) return std::nullopt;
    Json value = optionOf(setting, picked.string());
    return value.isNull() ? std::nullopt : std::optional(SettingChoice{std::move(value)});
}

void describeUser(Json &user)
{
    Json labels = Json::array();
    for (const Json &role : user["roles"].items()) {
        const std::string name = role.string();
        labels.append(name.starts_with("ROLE_") ? name.substr(5) : name);
    }
    user.set("roleLabels", std::move(labels));
    user.set("label", user["email"].string(user["name"].string()));
    user.set("admin", hasRole(user, "ROLE_ADMIN"));
    user.set("superAdmin", hasRole(user, "ROLE_SUPER_ADMIN"));
}

void describeUserSetting(Json &setting)
{
    setting.set("choice", choiceOf(setting));
}

} // namespace baander::client
