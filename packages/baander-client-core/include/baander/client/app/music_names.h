#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** The music of the library, what was played of it, suggestions, the member's favorites, and what to play. */
void addMusicNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
