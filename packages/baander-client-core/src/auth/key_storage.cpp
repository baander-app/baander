#include "baander/client/auth/key_storage.h"

#include <algorithm>
#include <utility>

namespace baander::client {

KeyRef keyRefFromJson(const Json &entry)
{
    return {.id = entry["keyId"].string(), .store = entry["keyBackend"].string()};
}

KeyStorage::KeyStorage(std::vector<KeyStore *> stores) : stores_(std::move(stores))
{
    probe();
}

const KeyStorage::Status &KeyStorage::probe()
{
    std::string reason;
    status_ = {};
    for (KeyStore *store : stores_) {
        const KeyStoreState state = store->probe();
        status_.faulty = status_.faulty || state.faulty;
        if (state.usable || store == stores_.back()) {
            chosen_ = store;
            status_.store = store->name();
            status_.summary = reason.empty() ? state.summary : state.summary + " (" + reason + ")";
            break;
        }
        if (reason.empty()) reason = state.summary;
    }
    return status_;
}

std::expected<KeyStorage::NewKey, std::string> KeyStorage::create(std::string_view id)
{
    auto key = chosen_->create(id);
    if (key) return NewKey{std::move(*key), {std::string(id), chosen_->name()}};
    KeyStore *last = stores_.back();
    if (chosen_ == last) return std::unexpected(std::move(key.error()));

    auto fallback = last->create(id);
    if (!fallback) return std::unexpected(key.error() + " " + fallback.error());
    const std::string reason = chosen_->name() + " unavailable" + (key.error().empty() ? "" : ": " + key.error());
    chosen_ = last;
    status_ = {.store = last->name(), .summary = last->probe().summary + " (" + reason + ")", .faulty = true};
    return NewKey{std::move(*fallback), {std::string(id), last->name()}};
}

std::expected<std::shared_ptr<DpopKey>, std::string> KeyStorage::load(const KeyRef &ref)
{
    return storeNamed(ref.store).load(ref.id);
}

std::expected<void, std::string> KeyStorage::remove(const KeyRef &ref)
{
    return storeNamed(ref.store).remove(ref.id);
}

KeyStore &KeyStorage::storeNamed(std::string_view name) const
{
    // Early clients stored the TPM's name without its version.
    if (name == "tpm") name = "tpm2";
    const auto found = std::ranges::find_if(stores_, [name](const KeyStore *store) { return store->name() == name; });
    return found == stores_.end() ? *stores_.back() : **found;
}

} // namespace baander::client
