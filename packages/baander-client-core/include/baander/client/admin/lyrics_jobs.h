#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/**
 * Adds `percentageText`, a `level` of `good`, `fair` or `poor`, `facts` with `code`, `label` and `value`,
 * and `sources` with the `source` and `countText` of the lyrics.
 */
void describeLyricsCoverage(Json &coverage);
/** Adds `facts` about the jobs of the past week, and to the `latestRun` those about it. */
void describeLyricsSync(Json &status);
/** Adds a `message` with how many songs the server will look for lyrics of. */
void describeLyricsFetch(Json &fetch);

} // namespace baander::client
