#pragma once

#include "baander/client/base/json.h"

#include <cstdint>
#include <optional>
#include <string>

namespace baander::client {

/** The finds of a search in an open issue or book, in the order of its pages. */
struct FoundPlaces
{
    int count = 0;
    /** The one that somebody has stepped to, until they read on or jump elsewhere. */
    std::optional<int> chosen{};
    /** The first one in sight or behind it, or `count` when all of them lie before. */
    int nextInSight = 0;
};

/**
 * Where a step leads, 1 onward and -1 back: from the chosen one, or from what is in sight without one. Behind the last one the
 * first follows, and before the first one the last. Nothing without a find.
 */
std::optional<int> findAfter(const FoundPlaces &found, int step);

/** What leads through the finds, with the words in its middle: `text`, `hasPrevious` and `hasNext`. Null without a find. */
Json findStrip(const FoundPlaces &found, const std::string &text);

} // namespace baander::client
