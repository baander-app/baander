#include "baander/client/app/server_names.h"

#include "baander/client/app/admin_people_names.h"
#include "baander/client/app/library_names.h"
#include "baander/client/app/music_names.h"
#include "baander/client/app/search_names.h"

namespace baander::client {

void addServerNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live)
{
    addLibraryNames(names, loop, api, live);
    addMusicNames(names, loop, api, live);
    addSearchNames(names, loop, api, live);
    addAdminPeopleNames(names, loop, api, live);
}

} // namespace baander::client
