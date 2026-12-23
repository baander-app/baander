#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/**
 * Adds to a recorded span its `key`, which no other span has, `httpStatus`, `isError`, `errorLabel`, `kindName`,
 * `durationText`, always in milliseconds, `shortDurationText`, `startText` in UTC and `sourceText`, the place in
 * the code.
 */
void describeSpan(Json &span);

/**
 * Places every span in the waterfall of its trace, as `trace`: `order` from 0 on, with each span
 * directly before its children, `depth`, `childCount`, the `parentKey` of the one above it, `offset` and
 * `length` as shares of the time that the trace takes, and `offsetText`. A span whose parent was not
 * retained is a root with `missingParent`; spans that name each other as parents follow the roots.
 *
 * The first span of a trace has its `summary`: `title`, `startText`, `durationText`, `duration` in
 * microseconds, `services`, `depth`, `spans` and `rootMissing`.
 */
Json::Array placedInTraces(const Json::Array &spans);

/**
 * The shortest and the longest duration to show, which a person enters in milliseconds as `min` and `max`:
 * both in microseconds or null for no limit, `minError` and `maxError`, and whether both are `valid`.
 */
Json spanDurations(const Json &entered);

} // namespace baander::client
