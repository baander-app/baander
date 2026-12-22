#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <string>

namespace baander::client {

/**
 * The random UUID by which servers know this installation as a device or a playback destination. It is
 * the same for every account and server, and is made and stored when there is none.
 */
std::string deviceId(Storage &storage, Loop &loop, Log &log);

} // namespace baander::client
