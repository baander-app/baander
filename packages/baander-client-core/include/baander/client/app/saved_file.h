#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/platform/files.h"

#include <string>

namespace baander::client {

/**
 * An operation that stores the file at `address` of the server under the `path` that the person has chosen. The braces of the
 * address are filled with the other parameters. `sentence` is for a failure without a reason. The first four have to outlive it.
 */
void addSavedFile(Registry &names, Loop &loop, ApiClient &api, Files &files, std::string name, std::string address, std::string sentence);

} // namespace baander::client
