#include "baander/client/live/families.h"

#include <algorithm>
#include <array>

namespace baander::client {

namespace {

struct Family
{
    std::string_view name;
    /** The families that answer differently once this one has changed. */
    std::array<std::string_view, 6> dependents{};
};

constexpr auto kFamilies = std::to_array<Family>({
    {"catalog", {"activity", "marks", "playlists", "libraries", "recommendations", "lyrics"}},
    {"activity", {"recommendations"}},
    {"marks"},
    {"playlists"},
    {"libraries", {"catalog", "activity", "marks", "recommendations"}},
    {"notifications", {"admin-alerts"}},
    {"account", {"admin-users"}},
    {"preferences"},
    {"devices"},
    {"downloads"},
    {"sessions"},
    {"radio"},
    {"lyrics"},
    {"recommendations"},
    {"admin-users", {"account", "libraries"}},
    {"admin-settings"},
    {"admin-jobs"},
    {"admin-runtime"},
    {"admin-alerts", {"notifications"}},
    {"admin-security"},
    {"admin-metadata"},
    {"admin-media"},
    {"deployment-definitions"},
});

} // namespace

std::vector<std::string> liveFamilies()
{
    std::vector<std::string> names;
    for (const Family &family : kFamilies) names.emplace_back(family.name);
    return names;
}

bool isLiveFamily(std::string_view name)
{
    return std::ranges::contains(kFamilies, name, &Family::name);
}

std::vector<std::string> withDependents(const std::vector<std::string> &families)
{
    std::vector<std::string_view> reached(families.begin(), families.end());
    const auto isReached = [&reached](std::string_view name) { return std::ranges::contains(reached, name); };
    // The list grows while it is walked, so the dependents of a dependent are reached and a cycle ends.
    for (std::size_t i = 0; i < reached.size(); ++i) {
        const auto family = std::ranges::find(kFamilies, reached[i], &Family::name);
        if (family == kFamilies.end()) continue;
        for (const std::string_view dependent : family->dependents) {
            if (!dependent.empty() && !isReached(dependent)) reached.push_back(dependent);
        }
    }
    std::vector<std::string> ordered;
    for (const Family &family : kFamilies) {
        if (isReached(family.name)) ordered.emplace_back(family.name);
    }
    return ordered;
}

} // namespace baander::client
