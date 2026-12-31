#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/library/favorites.h"
#include "baander/client/live/live_updates.h"

#include <memory>

namespace baander::client {

/**
 * The songs, albums, artists, movies and titles of magazines the member likes. A change reaches every state that shows the
 * item, and what else follows these `favorites`.
 */
void addFavoriteNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live, const std::shared_ptr<Favorites> &favorites);

} // namespace baander::client
