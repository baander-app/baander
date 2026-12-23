#pragma once

#include "baander/client/base/json.h"

#include <string>

namespace baander::client {

/** Adds to an item of an ended party a `mark` for one that did not play or is gone, and an `addedByLine`. */
void describeRecapItem(Json &item);

/** What the answer to saving a recap as a playlist means to the person who saved it. */
std::string savedRecapMessage(const Json &saved);

} // namespace baander::client
