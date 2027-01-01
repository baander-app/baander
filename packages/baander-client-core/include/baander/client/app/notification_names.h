#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * The member's notifications and how many of them are unread. A notification says with `openKind` (`party`, `podcastShow` or
 * `podcastEpisode`) and `openId` what it leads to. Both are empty for every other one. Beside them stand the kinds of
 * notifications, with the channels by which the member gets each.
 */
void addNotificationNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
