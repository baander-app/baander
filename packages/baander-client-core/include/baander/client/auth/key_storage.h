#pragma once

#include "baander/client/base/json.h"
#include "baander/client/platform/keys.h"

#include <expected>
#include <memory>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** Names a stored key: its id and the name of the store that holds it. */
struct KeyRef
{
    std::string id;
    std::string store;

    friend bool operator==(const KeyRef &, const KeyRef &) = default;
};

/** Reads `keyId` and `keyBackend`, as every stored entry names its key. */
KeyRef keyRefFromJson(const Json &entry);

/** Chooses the store for a new key, and finds a key again in the store it was created in. */
class KeyStorage
{
public:
    /** In the order they are preferred for new keys. The last one takes a key that no other can. */
    explicit KeyStorage(std::vector<KeyStore *> stores);

    struct Status
    {
        /** The name of the store that takes new keys. */
        std::string store;
        /** For a settings page: `Files (no TPM found)`. */
        std::string summary;
        /** A better store should work here and does not. */
        bool faulty = false;

        friend bool operator==(const Status &, const Status &) = default;
    };
    /** Asks the stores again. */
    const Status &probe();
    const Status &status() const { return status_; }

    struct NewKey
    {
        std::shared_ptr<DpopKey> key;
        KeyRef ref;
    };
    std::expected<NewKey, std::string> create(std::string_view id);
    std::expected<std::shared_ptr<DpopKey>, std::string> load(const KeyRef &ref);
    std::expected<void, std::string> remove(const KeyRef &ref);

private:
    KeyStore &storeNamed(std::string_view name) const;

    std::vector<KeyStore *> stores_;
    KeyStore *chosen_ = nullptr;
    Status status_;
};

} // namespace baander::client
