#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** The class name of a job's message as words: `ScanLibraryCommand` is "Scan library". */
std::string jobNameText(std::string_view className);

/** Adds `total` of the `counts` and `active`, those that are queued or running; and to each of the `running` jobs its `text`. */
void describeJobCounts(Json &status);

/**
 * Adds to a job its `title`, `elapsedText`, `summary`, `durationText`, `canRetry`, `canCancel`, and
 * `progressText` while it runs.
 */
void describeJob(Json &job, WallTime now);

/**
 * Adds `shares` of the `statusCounts`, each with `status`, `label`, `count`, `share` from 0 to 1 and `text`, then
 * `successText`, `throughputText` and `empty`, whether nothing ran.
 */
void describeJobSummary(Json &summary);

/** Adds a `title`, the texts of the times and, for bars, their `averageShare`, `medianShare` and `p95Share` of the longest. */
void describeJobTiming(Json &timing);

/**
 * Adds `retryText`, to each of the `topExceptionClasses` its `label` and its `share` of the most frequent one, and
 * to each of the `recentFailures` its `title`.
 */
void describeJobFailures(Json &failures);

/** Adds `consumerText` and `failedCount`. */
void describeQueue(Json &queue);

/** Adds `title` and `errorText` to a message that could not be handled. */
void describeFailedMessage(Json &message);

/**
 * The time range of a report as `from` and `to`: the last `hours`, in whole seconds so that it is exactly
 * as long as it says, or what was entered, of which both are required.
 */
std::expected<Json, Failure> jobRange(const Json &entered, WallTime now);

} // namespace baander::client
