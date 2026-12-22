#include "baander/client/live/live_message.h"

#include "baander/client/live/families.h"

#include <algorithm>
#include <charconv>
#include <utility>

namespace baander::client {

namespace {

/** The largest integer that every JSON reader keeps exact. */
constexpr std::int64_t kMaxSafeInteger = 9007199254740991;

std::optional<LiveMessageType> messageType(std::string_view name)
{
    if (name == "live.ready") return LiveMessageType::Ready;
    if (name == "live.changed") return LiveMessageType::Changed;
    if (name == "live.reset") return LiveMessageType::Reset;
    if (name == "live.health") return LiveMessageType::Health;
    return std::nullopt;
}

/** A positive 64-bit number, which the server writes as text without leading zeros. */
std::optional<std::int64_t> parseGeneration(std::string_view text)
{
    if (text.empty() || text.front() < '1' || text.front() > '9') return std::nullopt;
    std::int64_t value = 0;
    const auto [end, error] = std::from_chars(text.data(), text.data() + text.size(), value);
    if (error != std::errc() || end != text.data() + text.size()) return std::nullopt;
    return value;
}

std::optional<std::vector<std::string>> parseFamilies(const Json &names)
{
    if (!names.isArray()) return std::nullopt;
    std::vector<std::string> families;
    for (const Json &item : names.items()) {
        std::string name = item.string();
        if (!isLiveFamily(name) || std::ranges::find(families, name) != families.end()) return std::nullopt;
        families.push_back(std::move(name));
    }
    return families;
}

std::optional<bool> parseHealthy(const Json &health)
{
    if (health.size() != 2 || !health.contains("oldestPendingAgeMs")) return std::nullopt;
    const Json &age = health["oldestPendingAgeMs"];
    const std::int64_t milliseconds = age.integer(-1);
    if (!age.isNull() && (milliseconds < 0 || milliseconds > kMaxSafeInteger)) return std::nullopt;
    const std::string state = health["state"].string();
    if (state == "current") return true;
    if (state == "degraded") return false;
    return std::nullopt;
}

std::optional<LiveAuthority> parseAuthority(const Json &json)
{
    auto families = parseFamilies(json["families"]);
    const auto healthy = parseHealthy(json["health"]);
    std::string fingerprint = json["authorizationFingerprint"].string();
    if (json["version"].integer() != 1 || !families || !healthy || !isHexId(fingerprint, 16)) return std::nullopt;
    return LiveAuthority{.families = std::move(*families), .fingerprint = std::move(fingerprint), .healthy = *healthy};
}

} // namespace

std::optional<LiveMessage> parseLiveMessage(const Json &message)
{
    if (message.size() != 7) return std::nullopt;
    const auto type = messageType(message["type"].string());
    const auto generation = parseGeneration(message["authorizationGeneration"].string());
    std::string subscriptionId = message["subscriptionId"].string();
    if (!type || !generation || !isHexId(subscriptionId, 32)) return std::nullopt;
    auto authority = parseAuthority(message);
    if (!authority) return std::nullopt;
    return LiveMessage{
        .type = *type,
        .subscriptionId = std::move(subscriptionId),
        .generation = *generation,
        .authority = std::move(*authority),
    };
}

std::optional<LiveAuthority> parseLiveRecovery(const Json &answer)
{
    return answer.size() == 4 ? parseAuthority(answer) : std::nullopt;
}

bool isHexId(std::string_view text, std::size_t digits)
{
    return text.size() == digits && text.find_first_not_of("0123456789abcdef") == std::string_view::npos;
}

} // namespace baander::client
