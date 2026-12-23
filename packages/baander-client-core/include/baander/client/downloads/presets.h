#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/downloads/requests.h"
#include "baander/client/library/resource.h"

#include <string>

namespace baander::client {

/** The list with a preset that was saved or changed. A device has one default preset at most. */
Json::Array withPreset(Json::Array presets, const Json &preset);

/**
 * The download presets of one device. What this client changes of them is shown at once, and nothing else
 * reads them again: the server does not announce other changes.
 */
class DownloadPresets
{
public:
    /** Both have to outlive it. */
    DownloadPresets(ApiClient &api, DownloadRequests &requests);

    /**
     * Reads the presets of the device with this public id, or of this one. For this one it reads the
     * account's devices first, unless it may take what it knows of them. One that is not registered has none.
     */
    void open(std::string deviceId, bool mayBeKnown = false);
    void retry() { open(deviceId_); }

    /** The value has the `devices` of the account and the `defaultPreset`, or null. */
    ResourceState state() const;
    Signal<> changed;

private:
    void read(const std::string &deviceId);
    void fail(Failure failure);
    /** Whether the list shows the presets of this device. */
    bool shows(const std::string &deviceId) const;

    ApiClient &api_;
    DownloadRequests &requests_;
    /** Empty for this device. */
    std::string deviceId_;
    ResourceState state_;
    /** Counts the reads: only the newest is answered. */
    int read_ = 0;
    Scope scope_;
};

} // namespace baander::client
