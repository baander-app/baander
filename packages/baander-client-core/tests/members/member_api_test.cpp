#include "baander/client/members/member_api.h"

#include "support/fake_http.h"
#include "support/household.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture : test::Household
{
    std::unique_ptr<MemberApi> open(const std::string &id)
    {
        auto api = MemberApi::open(access(http), id, address);
        REQUIRE(api);
        return std::move(*api);
    }

    /** Sends a request with a token that the server no longer takes, up to the refresh. */
    void refresh(MemberApi &api)
    {
        api.client().send(ApiRequest{.path = "/api/albums/"}, [this](const ApiAnswer &answer) { statuses.push_back(answer.status); });
        http.last().answer(401);
        REQUIRE(http.last().request.url.path() == "/api/oauth/token");
    }

    static Json oauthError(const char *code) { return Json::object({{"error", code}}); }

    test::FakeHttp http;
    std::vector<int> statuses;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a member's requests carry their own token, and new tokens are stored before one is sent with them")
{
    add("a");
    add("b");
    const auto api = open("b");
    refresh(*api);
    CHECK(http.at(0).header("Authorization") == "DPoP access-b");
    CHECK_FALSE(http.at(0).header("DPoP").empty());
    CHECK(http.last().json() == Json::object({{"grant_type", "refresh_token"}, {"refresh_token", "refresh-b"}, {"client_id", "tv"}}));

    std::string storedFirst;
    const Connection connection = api->client().tokensChanged.connect([&] { storedFirst = members.loadTokens("b")->accessToken; });
    http.last().answer(200, Json::object({{"access_token", "new"}, {"refresh_token", "next"}, {"expires_in", 3600}, {"token_type", "DPoP"}}));
    CHECK(storedFirst == "new");
    CHECK(http.last().header("Authorization") == "DPoP new");
    CHECK(members.loadTokens("b")->refreshToken == "next");
    CHECK(members.loadTokens("a")->refreshToken == "refresh-a");
}

TEST_CASE_FIXTURE(Fixture, "a sign-in that the server has ended marks its member alone")
{
    add("a");
    add("b");
    const auto api = open("a");
    int ended = 0;
    const Connection connection = api->signInEnded.connect([&] {
        ++ended;
        CHECK(members.find("a")->needsApproval);
    });
    refresh(*api);
    http.last().answer(400, oauthError("invalid_client"));
    CHECK_FALSE(members.find("a")->needsApproval);
    CHECK(ended == 0);

    refresh(*api);
    http.last().answer(400, oauthError("invalid_grant"));
    CHECK(members.find("a")->needsApproval);
    CHECK_FALSE(members.find("b")->needsApproval);
    CHECK(members.loadTokens("a")->refreshToken == "refresh-a");
    CHECK(ended == 1);
    CHECK(statuses == std::vector{400, 400});
}

TEST_CASE_FIXTURE(Fixture, "a late answer for an earlier sign-in does not touch the one that replaced it")
{
    add("a");
    const auto renewed = open("a");
    const auto ended = open("a");
    refresh(*renewed);
    refresh(*ended);
    REQUIRE(files.create("next"));
    Member member = *members.find("a");
    member.key = {"next", "file"};
    REQUIRE(members.saveTokens("a", {.accessToken = "next", .refreshToken = "next", .expiresAt = {}, .scope = {}}));
    REQUIRE(members.update(member));

    http.at(1).answer(200, Json::object({{"access_token", "old"}, {"refresh_token", "old"}, {"expires_in", 3600}, {"token_type", "DPoP"}}));
    http.at(3).answer(400, oauthError("invalid_grant"));
    CHECK(members.loadTokens("a")->refreshToken == "next");
    CHECK_FALSE(members.find("a")->needsApproval);
    CHECK(log.lines.empty());
}

TEST_CASE_FIXTURE(Fixture, "the client may be dropped as soon as its member is marked")
{
    add("a");
    auto api = open("a");
    bool ended = false;
    const Connection connection = api->signInEnded.connect([&] { ended = true; });
    const Connection store = members.changed.connect([&] { api.reset(); });
    refresh(*api);
    http.last().answer(400, oauthError("invalid_grant"));
    CHECK(api == nullptr);
    CHECK(members.find("a")->needsApproval);
    CHECK_FALSE(ended);
    CHECK(statuses.empty());
}

TEST_CASE_FIXTURE(Fixture, "a member without an entry, tokens or a key has no client")
{
    const auto codeOf = [&](const std::string &id) { return MemberApi::open(access(http), id, address).error().code; };
    CHECK(codeOf("a") == "member_not_found");
    add("a");
    storage.entries.erase(MemberStore::tokenEntry("a"));
    CHECK(codeOf("a") == "signed_out");
    add("b");
    files.keys.clear();
    CHECK(codeOf("b") == "key_failed");
    CHECK(MemberApi::open(access(http), "b", address).error().message == "There is no key key-b.");
}

TEST_CASE_FIXTURE(Fixture, "tokens that cannot be stored are used and named in the log without their text")
{
    add("a");
    const auto api = open("a");
    refresh(*api);
    storage.writeFailure = "The disk is full.";
    http.last().answer(200, Json::object({{"access_token", "new"}, {"refresh_token", "next"}, {"expires_in", 3600}, {"token_type", "DPoP"}}));
    CHECK(http.last().header("Authorization") == "DPoP new");
    CHECK(log.lines == std::vector<std::string>{"Could not store a member's new tokens: The disk is full."});
}
