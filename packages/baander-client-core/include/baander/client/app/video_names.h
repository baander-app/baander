#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** `movies.*`, `series.*`, `people.*` and `viewing.*`: the movies and series of the server and the people in them. */
void addVideoNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
