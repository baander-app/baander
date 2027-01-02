#include "baander/client/library/page_spreads.h"

#include <cstddef>

namespace baander::client {

std::vector<PageSize> readPageSizes(const Json &list)
{
    std::vector<PageSize> sizes;
    for (const Json &size : list.items()) sizes.push_back({.width = size.at(0).number(), .height = size.at(1).number()});
    return sizes;
}

double pageAspect(const std::vector<PageSize> &sizes, int page)
{
    constexpr double kUsual = 210.0 / 297.0;
    const auto index = static_cast<std::size_t>(page - 1);
    if (page < 1 || index >= sizes.size() || sizes[index].width <= 0 || sizes[index].height <= 0) return kUsual;
    return sizes[index].width / sizes[index].height;
}

std::vector<Spread> pageSpreads(const SpreadLayout &layout)
{
    const auto standsAlone = [&layout](int page) {
        return !layout.twoPages || page > layout.pageCount || (page == 1 && !layout.shifted) || pageAspect(layout.pageSizes, page) > 1;
    };
    std::vector<Spread> spreads;
    for (int page = 1; page <= layout.pageCount; page += static_cast<int>(spreads.back().size())) {
        const bool alone = standsAlone(page) || standsAlone(page + 1);
        spreads.push_back(alone ? Spread{page} : Spread{page, page + 1});
    }
    return spreads;
}

std::vector<int> spreadPlaces(const std::vector<Spread> &spreads)
{
    std::vector<int> places;
    for (const Spread &spread : spreads) {
        const bool isCoverAlone = spread == Spread{1};
        places.push_back(isCoverAlone ? 0 : spread.front());
        places.push_back(isCoverAlone ? 1 : spread.size() > 1 ? spread.back() : 0);
    }
    return places;
}

std::string spreadNumbers(const Spread &spread)
{
    const std::string first = std::to_string(spread.front());
    return spread.size() > 1 ? first + "–" + std::to_string(spread.back()) : first;
}

std::string spreadName(const Spread &spread, int pageCount)
{
    const std::string of = " of " + std::to_string(pageCount);
    if (spread.size() == 1) return "Page " + std::to_string(spread.front()) + of;
    return "Pages " + std::to_string(spread.front()) + " and " + std::to_string(spread.back()) + of;
}

} // namespace baander::client
