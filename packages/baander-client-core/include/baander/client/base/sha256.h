#pragma once

#include <array>
#include <cstdint>
#include <string>
#include <string_view>

namespace baander::client {

/** SHA-256 (FIPS 180-4) over data that arrives in parts. */
class Sha256
{
public:
    void add(std::string_view bytes);
    /** The 32 bytes of the digest. Nothing may be added afterwards. */
    std::string finish();

private:
    void block(const std::uint8_t *data);

    std::array<std::uint32_t, 8> state_{0x6a09e667, 0xbb67ae85, 0x3c6ef372, 0xa54ff53a,
                                        0x510e527f, 0x9b05688c, 0x1f83d9ab, 0x5be0cd19};
    std::array<std::uint8_t, 64> buffer_{};
    std::uint64_t length_ = 0;
};

std::string sha256(std::string_view bytes);

} // namespace baander::client
