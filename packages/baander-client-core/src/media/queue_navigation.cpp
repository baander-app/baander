#include "baander/client/media/queue_navigation.h"

#include <algorithm>
#include <numeric>
#include <string>
#include <utility>

namespace baander::client {

std::string_view repeatModeName(RepeatMode mode)
{
    switch (mode) {
    case RepeatMode::All: return "all";
    case RepeatMode::One: return "one";
    case RepeatMode::Off: break;
    }
    return "off";
}

RepeatMode repeatModeFromName(std::string_view name)
{
    if (name == "all") return RepeatMode::All;
    if (name == "one") return RepeatMode::One;
    return RepeatMode::Off;
}

bool isAvailable(const Json &track)
{
    return track["available"].boolean(true);
}

std::vector<int> shuffledOrder(int length, int first, const Loop &loop)
{
    // Every index draws a key; the empty key of the first one sorts before the others.
    std::vector<std::pair<std::string, int>> drawn;
    for (int index = 0; index < length; ++index) drawn.emplace_back(index == first ? std::string() : loop.randomBytes(8), index);
    std::ranges::sort(drawn);
    std::vector<int> order;
    for (const auto &[key, index] : drawn) order.push_back(index);
    return order;
}

int nextIndex(int length, int current, RepeatMode repeat, const std::vector<int> &order, const AvailableAt &available)
{
    std::vector<int> candidates = order;
    if (candidates.empty()) {
        candidates.resize(static_cast<std::size_t>(length));
        std::iota(candidates.begin(), candidates.end(), 0);
    }
    const auto found = std::ranges::find(candidates, current);
    const auto following = found == candidates.end() ? candidates.begin() : found + 1;
    if (repeat == RepeatMode::All) std::ranges::rotate(candidates, following);
    else candidates.erase(candidates.begin(), following);
    const auto next = std::ranges::find_if(candidates, [&](int index) { return index >= 0 && index < length && available(index); });
    return next == candidates.end() ? -1 : *next;
}

int previousIndex(int length, int current, const AvailableAt &available)
{
    for (int offset = 1; offset <= length; ++offset) {
        const int index = (std::max(current, 0) - offset + length) % length;
        if (available(index)) return index;
    }
    return -1;
}

} // namespace baander::client
