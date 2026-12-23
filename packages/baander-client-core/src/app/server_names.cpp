#include "baander/client/app/server_names.h"

#include "baander/client/app/library_names.h"

namespace baander::client {

void addServerNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    addLibraryNames(names, loop, api, live);
}

} // namespace baander::client
