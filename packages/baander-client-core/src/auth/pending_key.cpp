#include "baander/client/auth/pending_key.h"

#include <tuple>
#include <utility>

namespace baander::client {

std::expected<PendingKey, std::string> PendingKey::create(KeyStorage &keys, Loop &loop)
{
    auto key = keys.create(loop.uuid());
    if (!key) return std::unexpected(std::move(key.error()));
    return PendingKey(keys, std::move(*key));
}

PendingKey::~PendingKey()
{
    // A key that stays behind opens nothing: no server has accepted it.
    if (key_.key) std::ignore = keys_.remove(key_.ref);
}

KeyRef PendingKey::keep()
{
    key_.key.reset();
    return std::move(key_.ref);
}

} // namespace baander::client
