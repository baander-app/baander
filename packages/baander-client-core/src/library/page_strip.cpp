#include "baander/client/library/page_strip.h"

#include <algorithm>
#include <cmath>
#include <cstddef>

namespace baander::client {

double PageStrip::heightOf(int page) const
{
    const auto next = static_cast<std::size_t>(page);
    return (next < tops.size() ? tops[next] : height + kStripGap) - kStripGap - tops[next - 1];
}

int PageStrip::pageAt(double height) const
{
    return std::max(1, static_cast<int>(std::ranges::upper_bound(tops, height) - tops.begin()));
}

PageStrip pageStrip(const std::vector<PageSize> &sizes, int pageCount, double room, double zoom)
{
    PageStrip strip{.width = std::min(room, kWidestStripPage) * zoom, .height = 0, .tops = {}};
    double below = 0;
    for (int page = 1; page <= pageCount; ++page) {
        strip.tops.push_back(below);
        below += std::round(strip.width / pageAspect(sizes, page)) + kStripGap;
    }
    strip.height = std::max(0.0, below - kStripGap);
    return strip;
}

} // namespace baander::client
