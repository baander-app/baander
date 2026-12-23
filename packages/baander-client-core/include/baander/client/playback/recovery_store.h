#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/platform/installation_lock.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * What this installation needs to release its own playback after a crash: per account, the
 * incarnation it last registered, the credential that proves it, and the last checkpoint.
 *
 * The installation is one "tab" to the server. Only the process that holds the installation's lock is
 * that tab; another one gets an identity for its lifetime and keeps no records, because a registration
 * under the shared identity would end the first one's playback.
 */
class RecoveryStore
{
public:
    /** The device ID is a UUID. */
    RecoveryStore(Loop &loop, Storage &storage, Log &log, InstallationLock &lock, std::string_view deviceId);

    /** The same in every run of the installation, unless another process has it. */
    const std::string &tabId() const { return tabId_; }
    bool isPersistent() const { return persistent_; }

    /** The record of an account; null without one. */
    Json load(std::string_view account) const;
    void save(std::string_view account, const Json &record) const;
    /** Forgets an incarnation's record; a later registration's record stays. */
    void remove(std::string_view account, std::string_view incarnationId) const;

private:
    Storage &storage_;
    Log &log_;
    bool persistent_;
    std::string tabId_;
};

} // namespace baander::client
