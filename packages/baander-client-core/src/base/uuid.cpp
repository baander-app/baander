#include "baander/client/base/uuid.h"

#include "baander/client/base/encoding.h"

#include <array>
#include <bit>
#include <cstdint>
#include <utility>

namespace baander::client {

namespace {

/** SHA-1 (FIPS 180-4), which RFC 9562 prescribes for version 5. It is no use for anything secret. */
std::string sha1(std::string message)
{
    std::array<std::uint32_t, 5> state{0x67452301, 0xefcdab89, 0x98badcfe, 0x10325476, 0xc3d2e1f0};
    const std::uint64_t bits = std::uint64_t{message.size()} * 8;
    message += '\x80';
    message.append((120 - message.size() % 64) % 64, '\0');
    for (int shift = 56; shift >= 0; shift -= 8) message += static_cast<char>(bits >> shift);

    for (std::size_t block = 0; block < message.size(); block += 64) {
        std::array<std::uint32_t, 80> w{};
        for (std::size_t i = 0; i < 64; ++i) w[i / 4] = w[i / 4] << 8 | static_cast<std::uint8_t>(message[block + i]);
        for (std::size_t i = 16; i < 80; ++i) w[i] = std::rotl(w[i - 3] ^ w[i - 8] ^ w[i - 14] ^ w[i - 16], 1);
        auto [a, b, c, d, e] = state;
        for (std::size_t i = 0; i < 80; ++i) {
            const std::uint32_t mixed = i < 20 ? ((b & c) | (~b & d)) + 0x5a827999
                                      : i < 40 ? (b ^ c ^ d) + 0x6ed9eba1
                                      : i < 60 ? ((b & c) | (b & d) | (c & d)) + 0x8f1bbcdc
                                               : (b ^ c ^ d) + 0xca62c1d6;
            const std::uint32_t next = std::rotl(a, 5) + mixed + e + w[i];
            e = d;
            d = c;
            c = std::rotl(b, 30);
            b = a;
            a = next;
        }
        const std::array<std::uint32_t, 5> added{a, b, c, d, e};
        for (std::size_t i = 0; i < 5; ++i) state[i] += added[i];
    }
    std::string digest;
    for (const std::uint32_t word : state) {
        for (int shift = 24; shift >= 0; shift -= 8) digest += static_cast<char>(word >> shift);
    }
    return digest;
}

int hexDigit(char c)
{
    return c <= '9' ? c - '0' : (c | 0x20) - 'a' + 10;
}

std::string uuidOf(std::string bytes, int version)
{
    bytes.resize(16);
    bytes[6] = static_cast<char>((bytes[6] & 0x0F) | version << 4);
    bytes[8] = static_cast<char>((bytes[8] & 0x3F) | 0x80);
    std::string text = hexEncode(bytes);
    for (const std::size_t position : {20uz, 16uz, 12uz, 8uz}) text.insert(position, 1, '-');
    return text;
}

} // namespace

std::string uuidFromRandom(std::string bytes)
{
    return uuidOf(std::move(bytes), 4);
}

std::string uuidFromName(std::string_view space, std::string_view name)
{
    std::string hashed;
    for (std::size_t i = 0; i + 1 < space.size(); i += 2) {
        if (space[i] == '-') ++i;
        hashed += static_cast<char>(hexDigit(space[i]) << 4 | hexDigit(space[i + 1]));
    }
    return uuidOf(sha1(hashed.append(name)), 5);
}

bool isUuid(std::string_view text)
{
    if (text.size() != 36) return false;
    for (std::size_t i = 0; i < text.size(); ++i) {
        const char c = text[i];
        const bool hyphen = i == 8 || i == 13 || i == 18 || i == 23;
        const bool digit = (c >= '0' && c <= '9') || (c >= 'a' && c <= 'f') || (c >= 'A' && c <= 'F');
        if (hyphen ? c != '-' : !digit) return false;
    }
    return true;
}

} // namespace baander::client
