#pragma once

#include "baander/client/platform/keys.h"

#include <map>
#include <memory>
#include <utility>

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

/** Keeps keys in memory under a name of the test's choice. */
class FakeKeyStore final : public KeyStore
{
public:
    explicit FakeKeyStore(std::string name, KeyStoreState state = {}) : state(std::move(state)), name_(std::move(name)) {}

    std::string name() const override { return name_; }
    KeyStoreState probe() override { return state; }
    std::expected<std::shared_ptr<DpopKey>, std::string> create(std::string_view id) override
    {
        if (!createFailure.empty()) return std::unexpected(createFailure);
        return keys[std::string(id)] = std::make_shared<FakeKey>();
    }
    std::expected<std::shared_ptr<DpopKey>, std::string> load(std::string_view id) override
    {
        const auto found = keys.find(id);
        if (found == keys.end()) return std::unexpected("There is no key " + std::string(id) + ".");
        return found->second;
    }
    std::expected<void, std::string> remove(std::string_view id) override
    {
        if (const auto found = keys.find(id); found != keys.end()) keys.erase(found);
        return {};
    }

    KeyStoreState state;
    std::string createFailure;
    std::map<std::string, std::shared_ptr<FakeKey>, std::less<>> keys;

private:
    std::string name_;
};

} // namespace baander::client::test
