#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/**
 * Sorts the inventory of log sources into `available` and `unavailable`, lists of `title` and `sources`.
 * A source gets a `label`, a `summary` and a `description`. `count` and `unavailableCount` count
 * them, and `issues` are lists of `reasons` with a `title`.
 */
void describeLogSources(Json &inventory);

} // namespace baander::client
