#include "baander/client/library/images.h"

#include "baander/client/base/url.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

/** The widths that the server keeps, by their names. */
constexpr std::array<std::pair<int, std::string_view>, 4> kPresets{{{150, "thumb"}, {300, "small"}, {600, "medium"}, {1200, "large"}}};

bool isCover(const std::string &path)
{
    return (path.starts_with("/api/images/") && path.ends_with("/file"))
        || (path.starts_with("/api/albums/") && path.ends_with("/cover"));
}

} // namespace

bool isMemberImage(std::string_view address)
{
    const auto url = Url::parse(address);
    if (!url || !(url->isHttp() || address.starts_with('/'))) return false;
    const std::string &path = url->path();
    return path.starts_with("/api/images/") || isCover(path)
        || (path.starts_with("/api/videos/") && path.ends_with("/timeline-preview"));
}

std::string sizedImage(std::string_view address, int pixels)
{
    std::string sized(address);
    const auto url = Url::parse(address);
    const auto preset = std::ranges::find_if(kPresets, [pixels](const auto &each) { return each.first >= pixels; });
    if (pixels <= 0 || preset == kPresets.end() || !isMemberImage(address) || !isCover(url->path()) || url->fragment()) return sized;
    const std::string query = url->query().value_or("");
    if (query.starts_with("preset=") || query.contains("&preset=")) return sized;
    return sized.append(url->query() ? "&" : "?").append("preset=").append(preset->second);
}

} // namespace baander::client
