#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"

#include <expected>

namespace baander::client {

/** `name`, `slug`, `parentId` and `mbid` of a genre, of which the last two are null when nothing is entered. */
std::expected<Json, Failure> genreEntry(const Json &form);

/**
 * Adds to each genre of the whole list `detailText` with its slug, MusicBrainz ID and parent, and its
 * `depth` and `treePlace` in a tree that has every genre directly before its children. Genres that name
 * only each other as parents come last.
 */
Json::Array describeGenres(const Json::Array &genres);

} // namespace baander::client
