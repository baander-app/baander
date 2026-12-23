#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/**
 * The artists, albums and songs for the same words, as one answer. It is loading until all three are
 * there. When one of them fails, the others are shown beside its failure.
 */
class MusicSearch
{
public:
    /** All three have to outlive it. */
    MusicSearch(Loop &loop, ApiClient &api, LiveUpdates &live);

    /** `q`, and how many `artists`, `albums` and `songs` at most, each 20 when it is left out. No words find nothing. */
    void open(const Json &parameters);
    void tell(WatchCommand command);

    /** The value has the rows as `artists`, `albums` and `songs`. */
    ResourceState state() const;
    Signal<> changed;

private:
    Resource artists_;
    Resource albums_;
    Resource songs_;
    Scope scope_;
};

/**
 * What a search for movies found. The value has `movies`, `people`, `franchises` and `collections`; all but
 * the movies have `countText`, how many movies there are of it.
 */
ResourceRequest movieSearch();

} // namespace baander::client
