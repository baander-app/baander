#pragma once

#include <expected>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The modules of a QR code row by row, dark ones true, with the four light ones around them that scanners need. */
using QrCode = std::vector<std::vector<bool>>;

/** Fails when the text is too long for a QR code. */
std::expected<QrCode, std::string> qrCode(std::string_view text);

} // namespace baander::client
