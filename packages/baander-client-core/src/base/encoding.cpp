#include "baander/client/base/encoding.h"

#include <cstdint>

namespace baander::client {

namespace {

constexpr std::string_view kBase64 = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/";
constexpr std::string_view kBase64Url = "ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_";

std::string encode(std::string_view bytes, std::string_view alphabet)
{
    std::string out;
    out.reserve((bytes.size() * 4 + 2) / 3);
    std::uint32_t pending = 0;
    int bits = 0;
    for (const char byte : bytes) {
        pending = (pending << 8) | static_cast<std::uint8_t>(byte);
        bits += 8;
        while (bits >= 6) {
            bits -= 6;
            out += alphabet[(pending >> bits) & 0x3F];
        }
    }
    if (bits > 0) out += alphabet[(pending << (6 - bits)) & 0x3F];
    return out;
}

std::optional<std::string> decode(std::string_view text, std::string_view alphabet)
{
    if (text.size() % 4 == 1) return std::nullopt;
    std::string out;
    out.reserve(text.size() * 3 / 4);
    std::uint32_t pending = 0;
    int bits = 0;
    for (const char character : text) {
        const std::size_t value = alphabet.find(character);
        if (value == std::string_view::npos) return std::nullopt;
        pending = (pending << 6) | static_cast<std::uint32_t>(value);
        bits += 6;
        if (bits >= 8) {
            bits -= 8;
            out += static_cast<char>((pending >> bits) & 0xFF);
        }
    }
    return out;
}

} // namespace

std::string base64Encode(std::string_view bytes)
{
    std::string out = encode(bytes, kBase64);
    out.append((4 - out.size() % 4) % 4, '=');
    return out;
}

std::string base64UrlEncode(std::string_view bytes)
{
    return encode(bytes, kBase64Url);
}

std::optional<std::string> base64Decode(std::string_view text)
{
    if (text.size() % 4 != 0) return std::nullopt;
    for (int padding = 0; padding < 2 && text.ends_with('='); ++padding) text.remove_suffix(1);
    return decode(text, kBase64);
}

std::optional<std::string> base64UrlDecode(std::string_view text)
{
    return decode(text, kBase64Url);
}

std::string hexEncode(std::string_view bytes)
{
    constexpr std::string_view kHex = "0123456789abcdef";
    std::string out;
    out.reserve(bytes.size() * 2);
    for (const char byte : bytes) {
        out += kHex[static_cast<std::uint8_t>(byte) >> 4];
        out += kHex[static_cast<std::uint8_t>(byte) & 0xF];
    }
    return out;
}

} // namespace baander::client
