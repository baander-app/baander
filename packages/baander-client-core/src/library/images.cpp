#include "baander/client/library/images.h"

#include "baander/client/base/url.h"

namespace baander::client {

bool isMemberImage(std::string_view address)
{
    const auto url = Url::parse(address);
    if (!url || !(url->isHttp() || address.starts_with('/'))) return false;
    const std::string &path = url->path();
    return path.starts_with("/api/images/") || (path.starts_with("/api/albums/") && path.ends_with("/cover"))
        || (path.starts_with("/api/videos/") && path.ends_with("/timeline-preview"));
}

} // namespace baander::client
