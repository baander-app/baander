#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/downloads/local_downloads.h"
#include "baander/client/downloads/requests.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * The downloads of the account and their presets. An app that keeps files adds them itself with its
 * AccountDownloads, because a client without a place for files has no downloads.
 */
void addDownloadNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live, LocalDownloads &local, DownloadDevice device);

} // namespace baander::client
