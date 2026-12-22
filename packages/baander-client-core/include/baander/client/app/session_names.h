#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/auth/server_address.h"
#include "baander/client/base/loop.h"

namespace baander::client {

/**
 * The state `session`: the server, the signed-in account and how far each of the operations below is.
 *
 * `server.set` with `address`, and `session.` followed by:
 * - `login` with `email`, `password` and `secondFactor`, `logout`, `refresh`;
 * - `register` with `name`, `email` and `password`, `checkRegistration`;
 * - `requestPasswordReset` with `email`, `resetPassword` with `token` and `password`;
 * - `verifyEmail` with `token`, `resendVerificationEmail`;
 * - `inspectGuestSetup` with `token`, `finishGuestSetup` with `token`, `email` and `password`;
 * - `verifyDevice` with `userCode`, `decideDevice` with `userCode` and `approve`, `resetDevice`;
 * - `inspectAccess` with `clientId` and `requestUri`, `decideAccess` with these and `approve`, `resetAccess`;
 * - `retry`, which repeats what failed last, and `dismiss`, which removes its failure and the notice.
 *
 * An operation answers with `message`, the server's sentence for a person, when it has ended. It fails
 * with `busy` while another one runs that reports `loading`, and with `abandoned` when a logout,
 * another account, another server or a newer call of the same name has ended it.
 */
void addSessionNames(Registry &names, Loop &loop, AccountSession &session, StoredServerAddress &server);

} // namespace baander::client
