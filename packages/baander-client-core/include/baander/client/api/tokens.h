#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/time.h"

#include <expected>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

struct Tokens
{
    std::string accessToken;
    std::string refreshToken;
    std::optional<WallTime> expiresAt;
    std::string scope;

    bool empty() const { return accessToken.empty() && refreshToken.empty(); }

    friend bool operator==(const Tokens &, const Tokens &) = default;
};

/** The two shapes a token answer has: `{access_token, …}` of OAuth and `{data: {accessToken, …}}`. */
enum class TokenShape { OAuth, FirstParty };

/**
 * The tokens of an answer that arrived now, or the reason it has none. An answer without a refresh
 * token keeps the previous one.
 */
std::expected<Tokens, std::string> tokensFromAnswer(TokenShape shape, const Json &answer, WallTime now,
                                                    std::string_view previousRefreshToken = {});

/** The form in which clients store tokens. */
Json tokensToJson(const Tokens &tokens);
Tokens tokensFromJson(const Json &json);

} // namespace baander::client
