#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>

namespace baander::client {

/** Adds `playsText`, `tracksText`, `artistsText` and `listeningText`. */
void describeActivitySummary(Json &summary);
/** Adds `usersText`, `playsPerUserText` and `sessionText`. */
void describeEngagement(Json &engagement);

/** The first and last day of a report as `from` and `to`, of which both are required. */
std::expected<Json, Failure> activityRange(const Json &entered);

/** Adds `text` and `share` from 0 to 1 of the tracks that have recommendations, and texts of the numbers. */
void describeCoverage(Json &coverage);
/** Adds `confidenceText`, and `sources` of a `type` and its `count`. */
void describeSourceQuality(Json &quality);
/** Adds `ageText`, `averageText` in hours, and `stale` when the recommendations are more than a day old. */
void describeFreshness(Json &freshness);
/**
 * Adds to a run that makes recommendations `modeText`, `songsText`, `percentText`, `share` from 0 to 1,
 * `canCancel` and `canRequeue`.
 */
void describeRecommendationJob(Json &job);

} // namespace baander::client
