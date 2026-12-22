#include "baander/client/media/signed_url.h"

#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <charconv>
#include <cstdint>

namespace baander::client {

std::optional<WallTime> signedUrlExpiry(std::string_view url)
{
    constexpr std::string_view kName = "exp=";
    const auto address = Url::parse(url);
    if (!address || !address->query()) return std::nullopt;
    for (std::string_view parameter : split(*address->query(), '&')) {
        if (!parameter.starts_with(kName)) continue;
        parameter.remove_prefix(kName.size());
        std::int64_t count = 0;
        const char *const end = parameter.data() + parameter.size();
        const auto [stop, error] = std::from_chars(parameter.data(), end, count);
        if (error != std::errc() || stop != end || count <= 0) return std::nullopt;
        return WallTime(seconds(count + 1));
    }
    return std::nullopt;
}

} // namespace baander::client
