#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/loop.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * The settings of the signed-in account, its devices and connections, what its passwords and passkeys
 * allow, the sidebar, and the equalizer with its profiles.
 *
 * `settings.audio`, `settings.player` and `settings.layout` are documents, which forget everything when
 * another account signs in. A save that meets a newer version waits in `conflict` for the person's choice.
 */
void addSettingsNames(Registry &names, Loop &loop, SignedInAccount &session, LiveUpdates &live);

} // namespace baander::client
