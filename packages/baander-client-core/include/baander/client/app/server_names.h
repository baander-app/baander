#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

class PartyClient;

/**
 * Adds every name for the server's data and for changes to it, as the signed-in account has them. `party`
 * is the client that follows the account's party, for an app that plays in one; it has to outlive the names.
 */
void addServerNames(Registry &names, Loop &loop, SignedInAccount &session, LiveUpdates &live, PartyClient *party = nullptr);

} // namespace baander::client
