#pragma once

#include <cstddef>
#include <cstdint>
#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** The cost of a hash (RFC 9106). */
struct Argon2Cost
{
    std::uint32_t memoryKiB = 19456;
    std::uint32_t iterations = 2;
    std::uint32_t lanes = 1;

    friend bool operator==(const Argon2Cost &, const Argon2Cost &) = default;
};

/** The app's Argon2id. Only a client that several members share needs it. */
class PinHasher
{
public:
    virtual ~PinHasher() = default;

    /** This many bytes of the hash, or the reason there are none. */
    virtual std::expected<std::string, std::string> argon2id(std::string_view pin, std::string_view salt,
                                                             const Argon2Cost &cost, std::size_t bytes) = 0;
};

} // namespace baander::client
