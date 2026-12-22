#pragma once

#include "baander/client/base/time.h"

#include <optional>
#include <string_view>

namespace baander::client {

/** The first moment the server refuses a signed address: one second after its `exp`. */
std::optional<WallTime> signedUrlExpiry(std::string_view url);

} // namespace baander::client
