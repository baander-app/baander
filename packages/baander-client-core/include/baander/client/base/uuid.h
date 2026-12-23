#pragma once

#include <string>
#include <string_view>

namespace baander::client {

/** The version 4 UUID (RFC 9562) made of 16 random bytes. */
std::string uuidFromRandom(std::string bytes);
/** The version 5 UUID (RFC 9562) of a name within another UUID: the same two always give the same one. */
std::string uuidFromName(std::string_view space, std::string_view name);
/** Whether the text is a UUID in its usual form with four hyphens. */
bool isUuid(std::string_view text);

} // namespace baander::client
