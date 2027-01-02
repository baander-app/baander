#pragma once

#include "baander/client/base/json.h"

#include <string_view>

namespace baander::client {

/**
 * What a finger does on the pages of an issue of this kind, of a `book`, or of a `pictureBook`, which has no words: a `title`
 * and `rows`, the most frequent first, each with the `hand` and its `effect`. Each of `twoPages` side by side takes a bookmark
 * at its corner, and for a page alone the upper bar is enough.
 */
Json gesturesOn(std::string_view kind, bool twoPages);

} // namespace baander::client
