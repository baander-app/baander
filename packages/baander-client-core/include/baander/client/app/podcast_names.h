#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * `podcasts.*`: the shows and episodes of the server, the subscriptions to feeds, what a member chose for a show, the
 * finished marks and the corrections of an administrator. `search.podcasts` finds shows and episodes. The names have to
 * outlive the account.
 */
void addPodcastNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
