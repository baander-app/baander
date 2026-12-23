#include "baander/client/members/member_manager.h"

#include "support/fake_http.h"
#include "support/fake_pin_hasher.h"
#include "support/household.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Fixture : test::Household
{
    Fixture()
    {
        manager.setServer(address);
        manager.setPinStore(&pins);
        add("a");
        add("b");
        for (const char *id : {"a", "b"}) REQUIRE(pins.change(id, "", "2468").ok());
    }

    void remove(const std::string &id)
    {
        manager.remove(id, [this](const std::optional<Failure> &failure) { answers.push_back(failure ? failure->code : "removed"); });
    }

    bool isStored(const std::string &id)
    {
        return members.find(id) && members.loadTokens(id) && files.keys.contains("key-" + id) && pins.has(id);
    }
    bool isGone(const std::string &id)
    {
        return !members.find(id) && !members.loadTokens(id) && !files.keys.contains("key-" + id) && !pins.has(id);
    }

    test::FakeHttp http;
    test::FakePinHasher hasher;
    PinStore pins{storage, hasher, clock.loop};
    MemberManager manager{access(http)};
    std::vector<std::string> answers;
    std::vector<std::string> removed;
    Connection connection = manager.removed.connect([this](const std::string &id) { removed.push_back(id); });
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "removing a member ends their sign-in and leaves nothing of them")
{
    remove("a");
    CHECK(http.last().request.url.text() == "https://music.baander.app/api/oauth/revoke");
    CHECK(http.last().json() == Json::object({{"token", "refresh-a"}}));
    CHECK(http.last().header("Authorization") == "DPoP access-a");
    CHECK_FALSE(http.last().header("DPoP").empty());
    CHECK(isStored("a"));

    http.last().answer(200);
    CHECK(answers == std::vector<std::string>{"removed"});
    CHECK(removed == std::vector<std::string>{"a"});
    CHECK(isGone("a"));
    CHECK(isStored("b"));
}

TEST_CASE_FIXTURE(Fixture, "a member stays while the server cannot end their sign-in")
{
    remove("a");
    http.last().answer(503, Json::object({{"error", "temporarily_unavailable"}}));
    remove("a");
    http.last().fail(HttpError::Unreachable);
    CHECK(answers == std::vector<std::string>{"temporarily_unavailable", "server_unreachable"});
    CHECK(removed.empty());
    CHECK(isStored("a"));
}

TEST_CASE_FIXTURE(Fixture, "a sign-in that has already ended is no reason to keep the member")
{
    remove("a");
    http.last().answer(401);
    REQUIRE(http.last().request.url.path() == "/api/oauth/token");
    http.last().answer(400, Json::object({{"error", "invalid_grant"}}));
    CHECK(answers == std::vector<std::string>{"removed"});
    CHECK(isGone("a"));
}

TEST_CASE_FIXTURE(Fixture, "tokens that were renewed for a removal that failed are kept")
{
    remove("a");
    http.last().answer(401);
    http.last().answer(200, Json::object({{"access_token", "new"}, {"refresh_token", "next"}, {"expires_in", 3600}, {"token_type", "DPoP"}}));
    REQUIRE(http.last().request.url.path() == "/api/oauth/revoke");
    http.last().answer(500);
    CHECK(isStored("a"));
    CHECK(members.loadTokens("a")->refreshToken == "next");
}

TEST_CASE_FIXTURE(Fixture, "a member whose key or tokens are gone is removed without the server")
{
    files.keys.erase("key-a");
    storage.entries.erase(MemberStore::tokenEntry("b"));
    remove("a");
    remove("b");
    CHECK(answers.empty());
    CHECK(http.count() == 0);
    clock.settle();
    CHECK(answers == std::vector<std::string>{"removed", "removed"});
    CHECK(isGone("a"));
    CHECK(isGone("b"));
}

TEST_CASE_FIXTURE(Fixture, "a removal that storage stopped half way can be asked for again")
{
    remove("a");
    storage.writeFailure = "The disk is read-only.";
    http.last().answer(200);
    CHECK(answers == std::vector<std::string>{"not_removed"});
    CHECK(members.find("a"));
    CHECK_FALSE(files.keys.contains("key-a"));

    storage.writeFailure.clear();
    remove("a");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"not_removed", "removed"});
    CHECK(isGone("a"));
}

TEST_CASE_FIXTURE(Fixture, "a member is removed once, and only at their own server")
{
    remove("a");
    remove("a");
    remove("c");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"member_leaving", "member_not_found"});
    CHECK(http.count() == 1);

    manager.setServer(*Url::parse("https://other.baander.app"));
    remove("b");
    clock.settle();
    CHECK(answers.back() == "member_not_found");
    CHECK(http.count() == 1);
    CHECK(isStored("b"));
}
