#pragma once

#include "baander/client/base/json.h"

#include <string>
#include <vector>

namespace baander::client {

/** The width and height of a page in any unit. */
struct PageSize
{
    double width = 0;
    double height = 0;
};

/** The sizes of the pages from the first on, out of a list of `[width, height]`. */
std::vector<PageSize> readPageSizes(const Json &list);

/** The width of a page divided by its height, that of A4 upright for a page whose size nobody knows. */
double pageAspect(const std::vector<PageSize> &sizes, int page);

/** The pages that are shown together, in reading order. */
using Spread = std::vector<int>;

struct SpreadLayout
{
    int pageCount = 0;
    const std::vector<PageSize> &pageSizes;
    bool twoPages = false;
    /** The pairs begin with the cover instead of after it. */
    bool shifted = false;
};

/** Every spread of an issue. A page that is wider than high always stands alone, and so does the cover unless shifted. */
std::vector<Spread> pageSpreads(const SpreadLayout &layout);

/**
 * The pages in a grid with two places for each spread, and 0 for a place that stays empty. The cover is the second page of
 * its sheet, so one that stands alone has the empty place before it, and any other page after it.
 */
std::vector<int> spreadPlaces(const std::vector<Spread> &spreads);

/** `20`, or `20–21` for a pair */
std::string spreadNumbers(const Spread &spread);

/** `Page 1 of 7` or `Pages 2 and 3 of 7` */
std::string spreadName(const Spread &spread, int pageCount);

} // namespace baander::client
