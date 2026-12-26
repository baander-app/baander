#pragma once

#include "baander/client/base/time.h"

#include <cstdint>
#include <optional>
#include <string_view>

namespace baander::client {

/** The first moment the server refuses a signed address: one second after its `exp`. */
std::optional<WallTime> signedUrlExpiry(std::string_view url);

/** The bits in a second of an encode that the server has kept; nothing in any other address. */
std::optional<std::int64_t> keptBitrate(std::string_view url);

} // namespace baander::client
