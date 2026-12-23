#pragma once

#include "baander/client/base/json.h"

#include <string>

namespace baander::client {

/** What the answer to saving a recap as a playlist means to the person who saved it. */
std::string savedRecapMessage(const Json &saved);

} // namespace baander::client
