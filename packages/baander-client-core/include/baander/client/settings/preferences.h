#pragma once

#include "baander/client/base/json.h"

namespace baander::client {

/** The payload of `/api/user/audio-preferences/` with every value, in range. */
Json completeAudioSettings(const Json &payload);
/** The payload of `/api/user/player-preferences/` with every value the server keeps. */
Json completePlayerSettings(const Json &payload);

} // namespace baander::client
