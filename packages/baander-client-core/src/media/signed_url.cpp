#include "baander/client/media/signed_url.h"

#include "baander/client/base/text.h"
#include "baander/client/base/url.h"

#include <charconv>
#include <cstdint>

namespace baander::client {

namespace {

/** `name` ends with the `=`. */
std::optional<std::int64_t> positiveNumber(std::string_view url, std::string_view name)
{
    const auto address = Url::parse(url);
    if (!address || !address->query()) return std::nullopt;
    for (std::string_view parameter : split(*address->query(), '&')) {
        if (!parameter.starts_with(name)) continue;
        parameter.remove_prefix(name.size());
        std::int64_t count = 0;
        const char *const end = parameter.data() + parameter.size();
        const auto [stop, error] = std::from_chars(parameter.data(), end, count);
        if (error != std::errc() || stop != end || count <= 0) return std::nullopt;
        return count;
    }
    return std::nullopt;
}

} // namespace

std::optional<WallTime> signedUrlExpiry(std::string_view url)
{
    const auto expires = positiveNumber(url, "exp=");
    return expires ? std::optional(WallTime(seconds(*expires + 1))) : std::nullopt;
}

std::optional<std::int64_t> keptBitrate(std::string_view url)
{
    return positiveNumber(url, "bitrate=");
}

} // namespace baander::client
