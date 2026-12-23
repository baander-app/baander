#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * `library.albums`, `library.artists` and `library.genres`: lists with the parameters of the server's.
 *
 * `library.image`: the bytes of the picture at `address`, which a row of the server gave.
 */
void addLibraryNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
