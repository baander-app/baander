#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

namespace baander::client {

class PartyClient;

/**
 * Adds every name for the server's data and for changes to it, as the signed-in account has them. The storage
 * keeps what belongs to an account on this device. `party` is the client that follows the account's party, for an
 * app that plays in one. All of them have to outlive the names.
 */
void addServerNames(Registry &names, Loop &loop, SignedInAccount &session, LiveUpdates &live, Storage &storage, Log &log,
                    PartyClient *party = nullptr);

} // namespace baander::client
