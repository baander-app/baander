#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>

namespace baander::client {

/**
 * The keys that sign for an app, as the server takes them: `jwksUri`, the address where the app
 * publishes them, or `jwks`, given as the text of a JSON Web Key Set. What the server would refuse is
 * refused here with the server's reason, `invalid_keys`.
 */
std::expected<Json, Failure> clientKeys(const Json &form);

/**
 * A new app that signs people in, from `name`, `type`, `redirectUris` with an address in each line,
 * `authMethod` and, for `private_key_jwt`, its clientKeys(). What does not belong to the type is left
 * out. The reason of a refusal is `invalid_registration`, as the server's.
 */
std::expected<Json, Failure> clientRegistration(const Json &form);

/**
 * Adds `typeLabel` and `authMethodLabel`, and what a super admin may do with this app: `canRotateSecret`,
 * `canReplaceKeys` and `canRevoke`.
 */
void describeOAuthClient(Json &client);

} // namespace baander::client
