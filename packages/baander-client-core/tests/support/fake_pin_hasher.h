#pragma once

#include "baander/client/platform/pin_hasher.h"

#include "baander/client/base/sha256.h"

#include <string>

namespace baander::client::test {

/** Stands in for Argon2id with a fast hash of the same inputs. */
class FakePinHasher final : public PinHasher
{
public:
    std::expected<std::string, std::string> argon2id(std::string_view pin, std::string_view salt, const Argon2Cost &cost, std::size_t bytes) override
    {
        if (!failure.empty()) return std::unexpected(failure);
        ++hashes;
        lastCost = cost;
        return sha256(std::string(pin) + "|" + std::string(salt) + "|" + std::to_string(cost.memoryKiB)).substr(0, bytes);
    }

    std::string failure;
    Argon2Cost lastCost;
    int hashes = 0;
};

} // namespace baander::client::test
