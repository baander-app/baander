#pragma once

#include "baander/client/base/json.h"

#include <map>
#include <string>
#include <string_view>

namespace baander::client {

/** An item is an `album`, a `song` or an `artist`. The comparisons are the server's, of an item with a MusicBrainz candidate. */

/** A list of candidates as a person tells them apart: `id`, `text`, `details` with one fact or release per line, and `score`. */
Json musicCandidates(std::string_view itemType, const Json &candidates);

/** The name of every row of fields and credits, by the key of the row. One of a track names the song. */
std::map<std::string, std::string> comparisonLabels(const Json &comparison);

/** The key of the tick for a merge or a removal of an artist. */
std::string artistActionKey(const Json &action);

/**
 * The comparison as the rows of one list, each with its `kind`: `section`, `heads`, `note`, `track`,
 * `change` and `action`. A change and an action have the `key` of their tick, `ofTrack` marks what stands
 * under a track, and `ofActions` what is shown only while an action stands.
 */
Json comparisonRows(const Json &comparison);

/** Names what a match has written. */
std::string matchOutcome(std::string_view itemType, const Json &result);

} // namespace baander::client
