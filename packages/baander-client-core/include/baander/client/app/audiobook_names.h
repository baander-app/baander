#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * `audiobooks.*`: the audiobooks of the server with their authors and series, the finished marks and the corrections of an
 * administrator. `search.audiobooks` finds books, authors and series.
 */
void addAudiobookNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
