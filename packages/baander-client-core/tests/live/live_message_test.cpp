#include "baander/client/live/families.h"
#include "baander/client/live/live_message.h"

#include "support/print.h"
#include "support/repository.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json health(Json state, Json age)
{
    return Json::object({{"state", std::move(state)}, {"oldestPendingAgeMs", std::move(age)}});
}

Json authority()
{
    return Json::object({
        {"version", 1},
        {"authorizationFingerprint", "0123456789abcdef"},
        {"families", Json::array({"radio", "catalog"})},
        {"health", health("current", 0)},
    });
}

Json message()
{
    Json json = authority();
    json.set("type", "live.changed");
    json.set("subscriptionId", std::string(32, 'a'));
    json.set("authorizationGeneration", "9223372036854775807");
    return json;
}

Json with(Json json, std::string name, Json value)
{
    json.set(std::move(name), std::move(value));
    return json;
}

} // namespace

TEST_CASE("The parser follows the fixture that the server and its clients share")
{
    const auto fixture = test::repositoryFixture("LiveUpdates/protocol.json");
    if (!fixture) return;
    Json families = Json::array();
    for (const std::string &family : liveFamilies()) families.append(family);
    CHECK(families == (*fixture)["families"]);
    REQUIRE_FALSE((*fixture)["valid"].empty());
    REQUIRE_FALSE((*fixture)["invalid"].empty());
    for (const Json &valid : (*fixture)["valid"].items()) CHECK_MESSAGE(parseLiveMessage(valid), valid);
    for (const Json &invalid : (*fixture)["invalid"].items()) CHECK_MESSAGE(!parseLiveMessage(invalid), invalid);
}

TEST_CASE("A message carries its subscription and what the account may follow")
{
    const auto parsed = parseLiveMessage(message());
    REQUIRE(parsed);
    CHECK(parsed->type == LiveMessageType::Changed);
    CHECK(parsed->subscriptionId == std::string(32, 'a'));
    CHECK(parsed->generation == 9223372036854775807);
    CHECK(parsed->authority.families == std::vector<std::string>{"radio", "catalog"});
    CHECK(parsed->authority.fingerprint == "0123456789abcdef");
    CHECK(parsed->authority.healthy);

    CHECK(parseLiveMessage(with(message(), "type", "live.ready"))->type == LiveMessageType::Ready);
    CHECK(parseLiveMessage(with(message(), "type", "live.reset"))->type == LiveMessageType::Reset);
    CHECK(parseLiveMessage(with(message(), "type", "live.health"))->type == LiveMessageType::Health);
    CHECK_FALSE(parseLiveMessage(with(message(), "health", health("degraded", nullptr)))->authority.healthy);
}

TEST_CASE("A message that breaks the contract is none")
{
    CHECK_FALSE(parseLiveMessage({}));
    CHECK_FALSE(parseLiveMessage(Json::array({1, 2, 3, 4, 5, 6, 7})));
    CHECK_FALSE(parseLiveMessage(with(message(), "extra", 1)));
    CHECK_FALSE(parseLiveMessage(with(message(), "type", "disc_menu.session")));
    CHECK_FALSE(parseLiveMessage(with(message(), "authorizationGeneration", "+1")));
    CHECK_FALSE(parseLiveMessage(with(message(), "authorizationGeneration", "-1")));
    CHECK_FALSE(parseLiveMessage(with(message(), "authorizationGeneration", "1 ")));
    CHECK_FALSE(parseLiveMessage(with(message(), "authorizationGeneration", "")));
    CHECK_FALSE(parseLiveMessage(with(message(), "authorizationFingerprint", "0123456789abcde\n")));
    CHECK_FALSE(parseLiveMessage(with(message(), "families", Json::object({{"radio", 1}}))));
    CHECK_FALSE(parseLiveMessage(with(message(), "families", Json::array({"radio", 7}))));
    CHECK_FALSE(parseLiveMessage(with(message(), "health", health("current", -1))));
    CHECK_FALSE(parseLiveMessage(with(message(), "health", health("current", 0.5))));
    CHECK_FALSE(parseLiveMessage(with(message(), "health", health("current", 9007199254740992))));
    CHECK_FALSE(parseLiveMessage(with(message(), "health", health("late", 0))));
    CHECK_FALSE(parseLiveMessage(with(message(), "health", Json::object({{"state", "current"}, {"age", 0}}))));
}

TEST_CASE("A recovery answer has an authority and no subscription")
{
    const auto parsed = parseLiveRecovery(authority());
    REQUIRE(parsed);
    CHECK(parsed->families == std::vector<std::string>{"radio", "catalog"});
    CHECK_FALSE(parseLiveRecovery(message()));
    CHECK_FALSE(parseLiveRecovery(with(authority(), "version", 2)));
    CHECK_FALSE(parseLiveRecovery(Json::object({{"data", authority()}})));
}
