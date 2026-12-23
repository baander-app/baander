#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/party/party_client.h"

namespace baander::client {

/**
 * Parties, their members, queues and invitations, and party rooms. `followed` is the client that keeps to
 * the party the account takes part in, or null; it has to outlive the names.
 *
 * An operation with a rule about who may do it refuses here as far as the state of the party is known. Its
 * value has a `message` for the person. After each of them the states about parties are read again.
 */
void addPartyNames(Registry &names, Loop &loop, SignedInAccount &session, LiveUpdates &live, PartyClient *followed);

} // namespace baander::client
