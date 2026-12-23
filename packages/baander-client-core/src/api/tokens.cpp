#include "baander/client/api/tokens.h"

#include <algorithm>
#include <cstdint>

namespace baander::client {

namespace {

struct Names
{
    const char *accessToken;
    const char *refreshToken;
    const char *expiresIn;
};

constexpr Names kOAuth{"access_token", "refresh_token", "expires_in"};
/** More than any token lasts, and few enough to add to a time. */
constexpr std::int64_t kLongestLifetime = 10LL * 366 * 86'400;

constexpr Names kFirstParty{"accessToken", "refreshToken", "expiresIn"};

} // namespace

std::expected<Tokens, std::string> tokensFromAnswer(TokenShape shape, const Json &answer, WallTime now,
                                                    std::string_view previousRefreshToken)
{
    const bool firstParty = shape == TokenShape::FirstParty;
    const Names &names = firstParty ? kFirstParty : kOAuth;
    const Json &data = firstParty && !answer["data"].empty() ? answer["data"] : answer;

    Tokens tokens;
    tokens.accessToken = data[names.accessToken].string();
    if (tokens.accessToken.empty()) return std::unexpected(std::string("The token response has no ") + names.accessToken + '.');
    const std::int64_t lifetime = data[names.expiresIn].integer();
    if (lifetime <= 0) return std::unexpected(std::string("The token response has no valid ") + names.expiresIn + '.');
    tokens.expiresAt = now + seconds(std::min(lifetime, kLongestLifetime));
    tokens.refreshToken = data[names.refreshToken].string();
    if (tokens.refreshToken.empty()) tokens.refreshToken = previousRefreshToken;
    tokens.scope = data["scope"].string();
    return tokens;
}

Json tokensToJson(const Tokens &tokens)
{
    return Json::object({
        {"accessToken", tokens.accessToken},
        {"refreshToken", tokens.refreshToken},
        {"expiresAt", tokens.expiresAt ? isoTime(*tokens.expiresAt) : std::string()},
        {"scope", tokens.scope},
    });
}

Tokens tokensFromJson(const Json &json)
{
    return {
        .accessToken = json["accessToken"].string(),
        .refreshToken = json["refreshToken"].string(),
        .expiresAt = parseIsoTime(json["expiresAt"].string()),
        .scope = json["scope"].string(),
    };
}

} // namespace baander::client
