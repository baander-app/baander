#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/app/registry.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/resource.h"
#include "baander/client/live/live_updates.h"

#include <functional>
#include <list>
#include <string>
#include <utility>
#include <vector>

namespace baander::client {

/** One list of a search: the member of the value that gets its rows, and how they are read. */
struct SearchedList
{
    std::string name;
    ResourceRequest request;
};

/**
 * Several lists for the same words, as one answer. It is loading until all of them are there. When one of
 * them fails, the others are shown beside its failure.
 */
class SearchedLists
{
public:
    /** The first three have to outlive it. It is shown from the beginning. */
    SearchedLists(Loop &loop, ApiClient &api, LiveUpdates &live, std::vector<SearchedList> lists);

    void tell(WatchCommand command);
    /** Calls it with each of the lists. */
    void each(const std::function<void(Resource &list)> &call);

    /** The value has the rows of each list under its name, and as `<name>Total` how many the server has of them. */
    ResourceState state() const;
    Signal<> changed;

private:
    struct Part
    {
        Part(std::string member, Loop &loop, ApiClient &api, LiveUpdates &live) : name(std::move(member)), resource(loop, api, live) {}

        std::string name;
        Resource resource;
    };

    std::list<Part> parts_;
    Scope scope_;
};

/**
 * The artists, albums and songs for the words `q`, as `artists`, `albums` and `songs`. The parameters of
 * these names say how many at most, each 20 when it is left out. No words find nothing.
 */
std::vector<SearchedList> musicSearch(const Json &parameters);

/**
 * The magazines and newspapers whose names have the words `q`, as `titles`, and the issues that the words
 * name, as `issues`. The parameters of these names say how many at most, each 12 when it is left out.
 */
std::vector<SearchedList> readingSearch(const Json &parameters);
/** What to say in the place of the issues that such a search has not found, or an empty text. */
std::string readingSearchMessage(const ResourceState &state, const Json &parameters);

/**
 * The audiobooks that the words `q` find by their title, series, authors and narrators, as `books`, and the authors and the
 * series with these words, as `authors` and `series`. The parameters of these names say how many at most, each 12 when it is
 * left out.
 */
std::vector<SearchedList> audiobookSearch(const Json &parameters);

/**
 * The books that the words `q` find by their title, their series and the names of their authors, as `books`, and the authors
 * and the series with these words, as `authors` and `series`. The parameters of these names say how many at most, each 12
 * when it is left out.
 */
std::vector<SearchedList> bookSearch(const Json &parameters);

/**
 * The podcast shows and episodes for the words `q`, as `shows` and `episodes`. The parameters of these names say how many
 * at most, 12 and 50 when they are left out.
 */
std::vector<SearchedList> podcastSearch(const Json &parameters);
/** What to say below the episodes when there are more than such a search shows, or an empty text. */
std::string podcastSearchMessage(const ResourceState &state);

/**
 * What a search for movies found. The value has `movies`, `people`, `franchises` and `collections`; all but
 * the movies have `countText`, how many movies there are of it.
 */
ResourceRequest movieSearch();

} // namespace baander::client
