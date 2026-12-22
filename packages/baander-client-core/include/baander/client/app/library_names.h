#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"

namespace baander::client {

/**
 * `library.albums`: one page of albums, with the parameters of the server's list, `page`, `limit`, `q`,
 * `sort`, `order`, `genre` and `artistId`.
 *
 * `library.image`: the bytes of the picture at `address`, which a row of the server gave.
 */
void addLibraryNames(Registry &names, Loop &loop, ApiClient &api);

} // namespace baander::client
