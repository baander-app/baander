#include "baander/client/library/images.h"

#include "baander/client/base/url.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

/** The widths that the server keeps, by their names. */
using Preset = std::pair<int, std::string_view>;
constexpr std::array<Preset, 4> kPresets{{{150, "thumb"}, {300, "small"}, {600, "medium"}, {1200, "large"}}};
constexpr std::string_view kParameter = "preset=";

bool isCover(const std::string &path)
{
    return (path.starts_with("/api/images/") && path.ends_with("/file"))
        || (path.starts_with("/api/albums/") && path.ends_with("/cover"));
}

/** Where an address names its size, or `npos`. */
std::size_t presetIn(std::string_view address)
{
    std::size_t at = address.find(kParameter);
    while (at != std::string_view::npos && address[at - 1] != '?' && address[at - 1] != '&') at = address.find(kParameter, at + 1);
    return at;
}

} // namespace

bool isMemberImage(std::string_view address)
{
    const auto url = Url::parse(address);
    if (!url || !(url->isHttp() || address.starts_with('/'))) return false;
    const std::string &path = url->path();
    return path.starts_with("/api/images/") || isCover(path) || (path.starts_with("/api/reading/issues/") && path.find("/pages/") != std::string::npos)
        || (path.starts_with("/api/videos/") && path.ends_with("/timeline-preview"));
}

std::string sizedImage(std::string_view address, int pixels)
{
    std::string sized(address);
    const auto url = Url::parse(address);
    if (pixels <= 0 || !isMemberImage(address) || !isCover(url->path()) || url->fragment()) return sized;
    const auto preset = std::ranges::find_if(kPresets, [pixels](const Preset &each) { return each.first >= pixels; });
    const std::size_t at = presetIn(address);
    if (at == std::string_view::npos) {
        return preset == kPresets.end() ? sized : sized.append(url->query() ? "&" : "?").append(kParameter).append(preset->second);
    }
    const std::size_t name = at + kParameter.size();
    const std::size_t end = std::min(address.find('&', at), address.size());
    const auto named = std::ranges::find(kPresets, address.substr(name, end - name), &Preset::second);
    if (named == kPresets.end() || named->first >= pixels) return sized;
    if (preset != kPresets.end()) return sized.replace(name, end - name, preset->second);
    // The parameter goes with the sign that separates it from the next one, or else with the one before it.
    return end < address.size() ? sized.erase(at, end + 1 - at) : sized.erase(at - 1);
}

} // namespace baander::client
