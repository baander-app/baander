#pragma once

#include "baander/client/base/json.h"

#include <string_view>

namespace baander::client {

/** Adds to a group of albums that look alike its `key`, how sure the server is as `confidenceLevel` and `confidenceText`, and the words of its albums. */
void describeDuplicates(Json &group);

/**
 * What a merge of two of these albums would do when `keptId` stays: the `albums` in words, the
 * `mergedId` of the first other one, which is null without a choice, and the `outcome` as a sentence.
 */
Json mergeChoice(const Json &albums, std::string_view keptId);

} // namespace baander::client
