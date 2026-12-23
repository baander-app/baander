#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** `Runs daily at 06:00`, or the cron expression itself where no short sentence says it. */
std::string scheduleText(std::string_view expression);

/** Adds `summary`, and `actions`, the names of the changes of its status that are possible now. */
void describeScheduledJob(Json &job);

/**
 * Makes lists of the `messenger` and `console` commands, sorted by `name`, and of the parameters of each
 * command by `key`.
 */
void describeScheduleCommands(Json &commands);

/**
 * The body that saves what a person has entered, or what is wrong with it. Each of the `parameters` has
 * the `key` and the `type` of the command's parameter and its `text`; one without a text is left out.
 */
std::expected<Json, Failure> scheduledJobToSave(const Json &entered);

} // namespace baander::client
