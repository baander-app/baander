#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** The lyrics of a song, and the search for some that are missing. */
void addLyricsNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
