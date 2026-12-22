#pragma once

#include "baander/client/base/json.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** A private key that DPoP proofs are signed with. It stays where the app keeps it. */
class DpopKey
{
public:
    virtual ~DpopKey() = default;

    /** The JWS name of the algorithm: `EdDSA` or `ES256`. */
    virtual std::string algorithm() const = 0;
    virtual Json publicJwk() const = 0;
    /** The raw JWS signature, for ES256 the 64 bytes of r and s, or the reason there is none. */
    virtual std::expected<std::string, std::string> sign(std::string_view input) = 0;
};

} // namespace baander::client
