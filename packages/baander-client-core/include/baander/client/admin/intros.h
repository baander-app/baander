#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>

namespace baander::client {

/** Adds the `label` of each of the `seasons`. */
void describeIntroSettings(Json &settings);
/** Adds to the intro of one edition of an episode its `key`, `title` and `statusText`. */
void describeIntro(Json &intro);
/**
 * What to save of a correction: `noIntro`, or else `startSeconds` and `endSeconds`, which may be given as
 * text.
 */
std::expected<Json, Failure> introCorrection(const Json &form);
/** The intro with the `episodeId` and `placementId` of the form among those of a season, or null. */
Json introIn(const Json &season, const Json &form);

} // namespace baander::client
