#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"

#include <functional>
#include <string_view>
#include <vector>

namespace baander::client {

enum class RepeatMode { Off, All, One };

std::string_view repeatModeName(RepeatMode mode);
/** `off`, `all` or `one`; anything else is Off. */
RepeatMode repeatModeFromName(std::string_view name);

/** False only for a track marked unavailable; a track without the field is taken as available. */
bool isAvailable(const Json &track);

/** A random order of a queue's indices, with `first` at the front when it is one of them. */
std::vector<int> shuffledOrder(int length, int first, const Loop &loop);

/** Whether the track at an index of the queue is available. */
using AvailableAt = std::function<bool(int index)>;

/**
 * The available track that follows `current` in queue order, or in `order` when that is not empty.
 * -1 when the queue ends there. Repeat all continues at the start and ends with `current` itself.
 */
int nextIndex(int length, int current, RepeatMode repeat, const std::vector<int> &order, const AvailableAt &available);
/** The available track before `current` in queue order, continuing at the end; -1 without one. */
int previousIndex(int length, int current, const AvailableAt &available);

} // namespace baander::client
