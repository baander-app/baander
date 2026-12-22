#pragma once

#include "baander/client/platform/pin_hasher.h"

namespace baander::core {

/** Argon2id from OpenSSL 3.2 or newer. */
class OpenSslPinHasher final : public client::PinHasher
{
public:
    std::expected<std::string, std::string> argon2id(std::string_view pin, std::string_view salt, const client::Argon2Cost &cost,
                                                     std::size_t bytes) override;
};

} // namespace baander::core
