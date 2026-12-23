#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** The accounts of a server, the apps that sign people in, and the sign-in attempts that were blocked. */
void addAdminPeopleNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
