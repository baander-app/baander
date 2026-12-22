#pragma once

#include "baander/client/base/time.h"
#include "baander/client/base/url.h"
#include "baander/client/platform/keys.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

struct DpopClaims
{
    std::string_view method;
    Url url;
    /** Empty for a request without a token. */
    std::string_view accessToken;
    /** Empty until the server has given one. */
    std::string_view nonce;
    /** Unique for each proof. */
    std::string id;
    WallTime issuedAt;
};

/** The proof of RFC 9449 for one request, or the reason the key signed nothing. */
std::expected<std::string, std::string> dpopProof(DpopKey &key, const DpopClaims &claims);

} // namespace baander::client
