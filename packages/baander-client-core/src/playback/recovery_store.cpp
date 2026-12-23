#include "baander/client/playback/recovery_store.h"

#include "baander/client/base/encoding.h"
#include "baander/client/base/sha256.h"
#include "baander/client/base/uuid.h"

namespace baander::client {

namespace {

std::string entryOf(std::string_view account)
{
    return "playback-recovery/" + hexEncode(sha256(account)) + ".json";
}

} // namespace

RecoveryStore::RecoveryStore(Loop &loop, Storage &storage, Log &log, InstallationLock &lock, std::string_view deviceId)
    : storage_(storage)
    , log_(log)
    , persistent_(lock.hold())
    , tabId_(persistent_ ? uuidFromName(deviceId, "playback-tab") : loop.uuid())
{
}

Json RecoveryStore::load(std::string_view account) const
{
    if (!persistent_) return {};
    const auto stored = storage_.read(entryOf(account));
    if (!stored) log_.warning("The playback recovery record could not be read: " + stored.error());
    return stored && *stored ? Json::parse(**stored).value_or(Json()) : Json();
}

void RecoveryStore::save(std::string_view account, const Json &record) const
{
    if (!persistent_) return;
    if (const auto written = storage_.write(entryOf(account), record.dump()); !written) {
        log_.warning("The playback recovery record could not be saved: " + written.error());
    }
}

void RecoveryStore::remove(std::string_view account, std::string_view incarnationId) const
{
    if (load(account)["incarnationId"].string() != incarnationId) return;
    if (const auto removed = storage_.remove(entryOf(account)); !removed) {
        log_.warning("The playback recovery record could not be removed: " + removed.error());
    }
}

} // namespace baander::client
