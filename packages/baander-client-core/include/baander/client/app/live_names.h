#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

#include <functional>

namespace baander::client {

/**
 * The state `live`: whether changes on the server are heard of, as LiveState has it.
 *
 * The state `live.changes`: `families` of data to read again, with every change and nothing before the first.
 */
void addLiveStates(Registry &names, Loop &loop, LiveUpdates &updates);

/** `live.pause` and `live.resume`, for an app that is suspended. The first one answers when `pause` calls what it gets. */
void addPauseNames(Registry &names, std::function<void(std::function<void()> done)> pause, std::function<void()> resume);

} // namespace baander::client
