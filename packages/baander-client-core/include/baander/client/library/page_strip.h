#pragma once

#include "baander/client/library/page_spreads.h"

#include <vector>

namespace baander::client {

/** Between two pages that follow each other without a turn. */
inline constexpr double kStripGap = 8;
/** A page is no wider than this on a wide stage, because a line of print would be too long to follow. */
inline constexpr double kWidestStripPage = 960;

/** All pages one below the other. They keep their places while their pictures come, since the issue names their sizes. */
struct PageStrip
{
    double width = 0;
    double height = 0;
    /** Where each page begins, that of page 1 at the front. */
    std::vector<double> tops;

    double heightOf(int page) const;
    /** The page at a height of the strip. The gap below a page belongs to it. */
    int pageAt(double height) const;
};

/** `room` is the width of the stage, and `zoom` how much larger than that the pages are. Every page has whole points. */
PageStrip pageStrip(const std::vector<PageSize> &sizes, int pageCount, double room, double zoom);

} // namespace baander::client
