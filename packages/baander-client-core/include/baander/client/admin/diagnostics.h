#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/**
 * Adds to the statistics of the server `uptimeText`, `memoryText` and `memoryPeakText` of all workers
 * together, `redisConnected`, `redisText` and `workerFailures`; and to each of the `workers` its
 * `uptimeText`, `memoryText`, `realMemoryText` and `coroutineText`.
 */
void describeServerStats(Json &stats);

/** Adds `workerFailures`, and to each of the `workers` its `count`, `peak`, `activeCount` and `channelCount`. */
void describeCoroutines(Json &statistics);

/** Adds `text`, how many workers there are and what they do. */
void describeWorkerPools(Json &pools);

/** Adds `passed`, `failing`, the components that are not healthy, and `message`. */
void describeHealth(Json &health);

/** Makes a list of the `limiters`, sorted by `name`, each with `policyText`, `limitText`, `intervalText` and `description`. */
void describeRateLimiters(Json &limiters);

/** Adds `allPassed`, and `categories` of a `title` and `results`, each with an `outcome`: `OK`, `FAIL`, `WARN` or `N/A`. */
void describeConfigurationCheck(Json &check);

} // namespace baander::client
