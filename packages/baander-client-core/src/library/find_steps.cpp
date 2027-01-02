#include "baander/client/library/find_steps.h"

namespace baander::client {

std::optional<int> findAfter(const FoundPlaces &found, int step)
{
    if (found.count == 0) return std::nullopt;
    const int next = found.chosen ? *found.chosen + step : step > 0 ? found.nextInSight : found.nextInSight - 1;
    return (next + found.count) % found.count;
}

Json findStrip(const FoundPlaces &found, const std::string &text)
{
    if (found.count == 0) return {};
    return Json::object({{"text", text}, {"hasPrevious", findAfter(found, -1).has_value()}, {"hasNext", findAfter(found, 1).has_value()}});
}

} // namespace baander::client
