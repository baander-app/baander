#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/base/json.h"

#include <optional>
#include <string>

namespace baander::client {

/** A trimmed text of 1 to 255 characters. */
bool isShortText(const std::string &text);

/**
 * Checks what a person enters to confirm a change of their account, `currentPassword` and `totpCode`,
 * and leaves out the code where the account has no authenticator. An account without a password needs
 * a passkey for it, which these clients cannot ask for; `withoutPassword` says so.
 */
std::optional<Failure> confirmationProblem(const Account &account, Json &parameters, const char *withoutPassword);

/** `email` for a new address, with the confirmation. */
std::optional<Failure> newEmailProblem(const Account &account, Json &parameters);
/** `newPassword` and `repeatedPassword`, which the server does not get, with the confirmation. */
std::optional<Failure> newPasswordProblem(const Account &account, Json &parameters);

/** `code`, the first of an authenticator app. Apps show it in two groups, so white space in it is left out. */
std::optional<Failure> firstCodeProblem(Json &parameters);

/**
 * What an authenticator app needs, made of the server's `secret` and `provisioningUri`: adds `key`, the
 * secret in groups of four for typing, and `qr`, the rows of the QR code as lists of booleans, dark ones true.
 */
void describeAuthenticatorSetup(Json &setup);

/** The server refuses to delete the only way an account without a password can sign in. */
bool isOnlyWayIn(const Account &account, std::size_t passkeys);

} // namespace baander::client
