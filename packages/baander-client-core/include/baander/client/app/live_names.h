#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/media/delivery.h"

#include <functional>

namespace baander::client {

/**
 * The state `live`: whether changes on the server are heard of, as LiveState has it.
 *
 * The state `live.changes`: `families` of data to read again, with every change and nothing before the first.
 */
void addLiveStates(Registry &names, Loop &loop, LiveUpdates &updates);

/**
 * `live.pause` and `live.resume`, for an app that is suspended. The first one answers when `pause` calls what it gets,
 * and `standby` says that the whole device is switched off.
 */
void addPauseNames(Registry &names, std::function<void(bool standby, std::function<void()> done)> pause, std::function<void()> resume);

/** `live.picture`, for an app with a player that goes on while nobody sees it: whether a film can be `shown`. */
void addPictureName(Registry &names, std::function<void(bool shown)> show);

/** `device.changed`, for an app with a player: what it plays of `video` with another screen or sound output. */
void addDeviceName(Registry &names, std::function<void(DestinationCapabilities video)> changed);

/**
 * `network.changed`: the device has got a connection or moved to another one, or the use of the present one costs
 * something now, or no longer does. `metered` says whether it does.
 */
void addNetworkName(Registry &names, std::function<void(bool metered)> changed);

} // namespace baander::client
