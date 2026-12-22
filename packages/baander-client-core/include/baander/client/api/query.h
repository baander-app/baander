#pragma once

#include "baander/client/base/json.h"

#include <string>
#include <string_view>

namespace baander::client {

/** The path with an object's members as parameters: a list repeats its name and null is left out. */
std::string withQuery(std::string_view path, const Json &parameters);

} // namespace baander::client
