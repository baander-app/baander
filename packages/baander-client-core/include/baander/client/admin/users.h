#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <optional>

namespace baander::client {

/** `email`, `name`, `password` and `roles` of a new account, an ordinary user's without `roles`. */
std::expected<Json, Failure> newUser(const Json &form);
/** `name`, `expiry` and `libraries` of a new guest. */
std::expected<Json, Failure> newGuest(const Json &form);
/**
 * The new `name` and `email` of `user`, a row of the list. A guest without an address keeps none while
 * the field is empty.
 */
std::expected<Json, Failure> changedUser(const Json &form);
/** The `roles` of an account that is an administrator when `admin` or `superAdmin` is true. */
Json assignedRoles(const Json &form);
/** `password`, which `confirmation` repeats. */
std::expected<Json, Failure> newPassword(const Json &form);

/**
 * The `value` to save for a setting of one user, whose row the form is otherwise. An integer and the
 * option of an enum may be given as text.
 */
std::expected<Json, Failure> settingValue(const Json &form);

/** What to do with a setting when the person picks this option, given as text, or null for the default. */
struct SettingChoice
{
    /** Null takes the user's own choice away. */
    Json value;
};
/** Nothing when the user's choice stays as it is, or when the option does not exist. */
std::optional<SettingChoice> settingChoice(const Json &setting, const Json &picked);

/** Adds `label`, which names the person, a list of `roleLabels` for the `roles`, `admin` and `superAdmin`. */
void describeUser(Json &user);
/** Adds `choice`, the user's own valid choice as text, or null while the setting follows its default. */
void describeUserSetting(Json &setting);

} // namespace baander::client
