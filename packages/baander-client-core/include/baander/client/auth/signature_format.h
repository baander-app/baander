#pragma once

#include <cstddef>
#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The fixed-width r and s that JWS asks for, from an ECDSA signature in DER, as key stores give it.
 * The width is that of one coordinate of the curve: 32 bytes for ES256.
 */
std::expected<std::string, std::string> ecdsaDerToRaw(std::string_view der, std::size_t width);

} // namespace baander::client
