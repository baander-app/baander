#pragma once

#include "baander/client/base/json.h"

#include <string>
#include <string_view>

namespace baander::client {

/**
 * A kind of item that a search asks for by itself, so that nobody waits for a slower one or loses the others when it
 * fails: a row of tiles in an app that is operated from across the room.
 */
struct SearchedKind
{
    const char *id;
    const char *title;
    /** What one of its items is. */
    const char *kind;
    /** Of its pictures: `square`, `poster`, or `station` for a card with the name beside a small one. */
    const char *shape;
    /** One of filledMediaTypes(), without a library of which there is nothing to find. Empty for what needs none. */
    const char *media;
    /** The state that lists such items for the words `q`. */
    const char *list;
    /** The member that the list is sorted by. Empty for one that has an order of its own. */
    const char *sort;
    /** Makes a tile of a row. Null leaves it as the pages of its kind have it. */
    void (*describe)(Json &row);
};

/** The kind with this id, or null. */
const SearchedKind *searchedKind(std::string_view id);

/** `id`, `title`, `kind` and `shape` of the kinds to search with these libraries, in the order of their rows, or of all with null. */
Json::Array searchedKinds(const Json &libraries);

/** What the list of a kind is asked for. */
Json searchedList(const SearchedKind &kind, const std::string &words);

} // namespace baander::client
