#pragma once

#include "baander/client/auth/key_storage.h"
#include "baander/client/base/loop.h"

#include <expected>
#include <memory>
#include <string>

namespace baander::client {

/** The new key of a sign-in. It is removed from its store again unless the sign-in succeeds and keeps it. */
class PendingKey
{
public:
    static std::expected<PendingKey, std::string> create(KeyStorage &keys, Loop &loop);
    ~PendingKey();
    PendingKey(PendingKey &&other) noexcept = default;
    PendingKey &operator=(PendingKey &&other) = delete;

    const std::shared_ptr<DpopKey> &key() const { return key_.key; }
    const KeyRef &ref() const { return key_.ref; }
    /** The account that signed in owns the key from here on. */
    KeyRef keep();

private:
    PendingKey(KeyStorage &keys, KeyStorage::NewKey key) : keys_(keys), key_(std::move(key)) {}

    KeyStorage &keys_;
    /** Without a key once it is kept or moved. */
    KeyStorage::NewKey key_;
};

} // namespace baander::client
