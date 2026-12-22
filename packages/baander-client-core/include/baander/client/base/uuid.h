#pragma once

#include <string>
#include <string_view>

namespace baander::client {

/** The version 4 UUID (RFC 9562) made of 16 random bytes. */
std::string uuidFromRandom(std::string bytes);
/** Whether the text is a UUID in its usual form with four hyphens. */
bool isUuid(std::string_view text);

} // namespace baander::client
