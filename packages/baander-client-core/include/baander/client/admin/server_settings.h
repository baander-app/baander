#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>

namespace baander::client {

/** The settings of the server by group, each with a `title` and its `definitions`, in the order of the server. */
Json::Array settingGroups(const Json::Array &definitions);

/**
 * The body that saves what a person has entered as the `value` of the setting with this `definition`, or
 * what is wrong with it. An enum's value may be given as its text.
 */
std::expected<Json, Failure> settingToSave(const Json &entered);

} // namespace baander::client
