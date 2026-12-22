#pragma once

#include "baander/client/platform/keys.h"

namespace baander::client::test {

/** Signs with a fixed text and keeps what it was asked to sign. */
class FakeKey final : public DpopKey
{
public:
    std::string algorithm() const override { return "ES256"; }
    Json publicJwk() const override { return Json::object({{"kty", "EC"}, {"crv", "P-256"}, {"x", "eA"}, {"y", "eQ"}}); }
    std::expected<std::string, std::string> sign(std::string_view input) override
    {
        if (!failure.empty()) return std::unexpected(failure);
        signedInput = input;
        return "signature";
    }

    std::string failure;
    std::string signedInput;
};

} // namespace baander::client::test
