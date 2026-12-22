#pragma once

#include "baander/client/base/json.h"

#include <expected>
#include <memory>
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

struct KeyStoreState
{
    /** New keys can be created here. */
    bool usable = true;
    /** Something is wrong that a person can mend, unlike on a device without such a store. */
    bool faulty = false;
    /** What a settings page calls the store, or the reason why it is not usable. */
    std::string summary;
};

/** One of the places where the app can keep private keys. */
class KeyStore
{
public:
    virtual ~KeyStore() = default;

    /** `file`, `tpm2` or `macos-keychain` for example. Stored entries name the store of their key by it. */
    virtual std::string name() const = 0;
    virtual KeyStoreState probe() = 0;
    virtual std::expected<std::shared_ptr<DpopKey>, std::string> create(std::string_view id) = 0;
    virtual std::expected<std::shared_ptr<DpopKey>, std::string> load(std::string_view id) = 0;
    /** A key that does not exist counts as removed. */
    virtual std::expected<void, std::string> remove(std::string_view id) = 0;
};

} // namespace baander::client
