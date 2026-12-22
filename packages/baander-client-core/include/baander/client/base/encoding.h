#pragma once

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

std::string base64Encode(std::string_view bytes);
/** Nothing when a character is outside the alphabet or the padding is not complete. */
std::optional<std::string> base64Decode(std::string_view text);
/** RFC 4648 section 5 without padding, the form JWS uses. */
std::string base64UrlEncode(std::string_view bytes);
/** Nothing when the text holds padding or another character outside the alphabet. */
std::optional<std::string> base64UrlDecode(std::string_view text);

std::string hexEncode(std::string_view bytes);

} // namespace baander::client
