#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/account_live.h"

namespace baander::client {

/**
 * The state `live`: whether changes on the server are heard of, as LiveState has it.
 *
 * The state `live.changes`: `families` of data to read again, with every change and nothing before the first.
 *
 * `live.pause` and `live.resume`, for an app that is suspended.
 */
void addLiveNames(Registry &names, Loop &loop, AccountLive &live);

} // namespace baander::client
