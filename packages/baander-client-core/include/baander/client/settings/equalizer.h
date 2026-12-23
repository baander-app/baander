#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/media/music_preferences.h"

#include <optional>

namespace baander::client {

/** The settings an editor begins with: whole and in range, with a preset and a picture that exist. */
AudioPreferences editableSettings(const Json &payload);

/**
 * The settings after one step of an editor. A member of the payload takes the new value, or the
 * nearest one in range; an unknown value changes nothing. `preset` sets the gains of the preset too.
 * Members that are no part of a payload:
 * - `band` with `index` and `gain`, which leaves the preset, or `q`;
 * - `filter` with `index` and what it changes, `addFilter`, and `removeFilter` with an index;
 * - `moveStep` with `index` and `by`, which trades places in the order of the processing;
 * - `reset`: `equalizer`, or `all`.
 */
AudioPreferences changedSettings(AudioPreferences settings, const Json &change);

/** Why settings cannot be saved. */
std::optional<Failure> settingsProblem(const Json &settings);

/**
 * The settings that a stored profile means, or nothing when this client cannot apply them. A profile
 * from before the parametric equalizer has some settings only; the account's fill in the rest.
 */
std::optional<AudioPreferences> profileSettings(const Json &payload, const AudioPreferences &account);

} // namespace baander::client
