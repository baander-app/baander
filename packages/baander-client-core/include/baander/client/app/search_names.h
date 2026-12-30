#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/library/search.h"
#include "baander/client/live/live_updates.h"

#include <functional>
#include <string>
#include <vector>

namespace baander::client {

/** A search that several lists answer. All of it gets the parameters of the watch. */
struct NamedSearch
{
    std::function<std::vector<SearchedList>(const Json &parameters)> lists;
    /** Connects each list with what changes it besides the server. The scope ends with the watch. */
    std::function<void(const Json &parameters, Resource &list, Scope &scope)> follow{};
    /** Completes every state that is reported. */
    std::function<void(ResourceState &state, const Json &parameters)> complete{};
};

/** Its value is the ResourceState of SearchedLists. */
void addSearch(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live, std::string name, NamedSearch search);

/**
 * `search.music` and `search.movies`, and for one row of each kind `search.kinds` and `search.found`. The last two read the
 * states of the names that list each kind.
 */
void addSearchNames(Registry &names, Loop &loop, ApiClient &api, LiveUpdates &live);

} // namespace baander::client
