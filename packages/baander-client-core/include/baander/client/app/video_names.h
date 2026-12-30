#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/signal.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** `movies.*`, `series.*`, `people.*` and `viewing.*`: the movies and series of the server and the people in them. */
void addVideoNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

/**
 * Reads the episodes beside a described one: `previous`, or null, and a list of those `following` it. Both have a video.
 * The specials and the episodes without a season stand in no order with the seasons.
 */
[[nodiscard]] Connection readEpisodesBeside(Loop &loop, ApiClient &api, const Json &episode, Registry::Report report);

} // namespace baander::client
