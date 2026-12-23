#include "baander/client/api/tokens.h"

#include <doctest/doctest.h>

#include <cstdint>
#include <limits>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

const WallTime kNow = std::chrono::sys_days(std::chrono::year(2026) / 12 / 22) + 12h;

} // namespace

TEST_CASE("an OAuth answer has snake case names")
{
    const auto tokens = tokensFromAnswer(TokenShape::OAuth, Json::object({{"access_token", "a"}, {"refresh_token", "r"},
                                                                          {"expires_in", 900}, {"scope", "library"}}), kNow);
    REQUIRE(tokens);
    CHECK(*tokens == Tokens{"a", "r", kNow + 15min, "library"});
}

TEST_CASE("a first-party answer is wrapped in data or not")
{
    const Json data = Json::object({{"accessToken", "a"}, {"refreshToken", "r"}, {"expiresIn", 60}});
    const auto wrapped = tokensFromAnswer(TokenShape::FirstParty, Json::object({{"data", data}}), kNow);
    const auto bare = tokensFromAnswer(TokenShape::FirstParty, data, kNow);
    REQUIRE(wrapped);
    REQUIRE(bare);
    CHECK(*wrapped == Tokens{"a", "r", kNow + 1min, ""});
    CHECK(*wrapped == *bare);
}

TEST_CASE("an answer without a refresh token keeps the previous one")
{
    const Json answer = Json::object({{"access_token", "a"}, {"expires_in", 60}});
    CHECK(tokensFromAnswer(TokenShape::OAuth, answer, kNow, "earlier")->refreshToken == "earlier");
}

TEST_CASE("a lifetime that no clock reaches ends far in the future")
{
    const Json answer = Json::object({{"access_token", "a"}, {"expires_in", std::numeric_limits<std::int64_t>::max()}});
    const auto tokens = tokensFromAnswer(TokenShape::OAuth, answer, kNow);
    REQUIRE(tokens);
    CHECK(*tokens->expiresAt > kNow + std::chrono::years(1));
}

TEST_CASE("an answer without a token or a lifetime is refused")
{
    CHECK(tokensFromAnswer(TokenShape::OAuth, Json::object({{"expires_in", 60}}), kNow).error()
          == "The token response has no access_token.");
    for (const Json &lifetime : {Json(), Json(0), Json(-5), Json("60")}) {
        CHECK(tokensFromAnswer(TokenShape::FirstParty, Json::object({{"accessToken", "a"}, {"expiresIn", lifetime}}), kNow).error()
              == "The token response has no valid expiresIn.");
    }
    CHECK_FALSE(tokensFromAnswer(TokenShape::OAuth, Json("text"), kNow));
}
