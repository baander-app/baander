#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** Adds every name for the server's data and for changes to it, as the signed-in account has them. */
void addServerNames(Registry &names, Loop &loop, AccountSession &session, LiveUpdates &live);

} // namespace baander::client
