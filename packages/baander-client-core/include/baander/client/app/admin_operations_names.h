#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * Adds what an administrator reads and changes to operate the server: logs, spans, settings, diagnostics,
 * jobs, the scheduler, media, analytics, parties and radio. All of it has to outlive the names.
 */
void addAdminOperationsNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
