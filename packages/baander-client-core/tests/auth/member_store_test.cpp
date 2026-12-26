#include "baander/client/auth/member_store.h"

#include "support/print.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

const Url kServer = *Url::parse("https://music.baander.app");
const Url kOther = *Url::parse("https://other.baander.app");

Member member(std::string id)
{
    return {
        .id = id,
        .subject = "subject-" + id,
        .displayName = "Name of " + id,
        .avatar = "gradient-violet",
        .key = {.id = "key-" + id, .store = "tpm2"},
        .needsApproval = false,
    };
}

Tokens tokens(std::string name)
{
    return {.accessToken = "access-" + name, .refreshToken = "refresh-" + name, .expiresAt = std::nullopt, .scope = "library"};
}

struct Fixture
{
    test::FakeStorage storage;
    test::FakeLog log;
    std::string members() const { return storage.entries.at("members/members.json"); }
};

} // namespace

TEST_CASE("members stored by an earlier client are read and gain their server")
{
    test::FakeStorage storage = test::storedByEarlierClient();
    test::FakeLog log;
    MemberStore store(storage, log);
    REQUIRE(store.members().size() == 2);
    CHECK(*store.find("member-anna") == Member{"member-anna", "user_anna0000000000001", "Anna Sørensen", "gradient-violet",
                                               {"key-anna", "tpm2"}, false});
    CHECK(store.find("member-bo")->key == KeyRef{"member-bo", "file"});
    CHECK(store.find("member-bo")->needsApproval);
    CHECK(store.loadTokens("member-anna")->refreshToken == "refresh-anna");
    CHECK(store.loadTokens("member-anna")->expiresAt == parseIsoTime("2026-12-22T18:30:05.250Z"));
    CHECK_FALSE(store.loadTokens("member-bo")->expiresAt);

    store.setServer(kServer);
    CHECK(store.members().size() == 2);
    MemberStore elsewhere(storage, log);
    elsewhere.setServer(kOther);
    CHECK(elsewhere.members().empty());
    CHECK(log.lines.empty());
}

TEST_CASE("members are kept with their tokens and their reports until they are removed")
{
    Fixture f;
    MemberStore store(f.storage, f.log);
    int changes = 0;
    const Connection counting = store.changed.connect([&] { ++changes; });
    REQUIRE(store.add(member("a")));
    REQUIRE(store.add(member("b")));
    REQUIRE(store.saveTokens("a", tokens("a")));
    CHECK(changes == 2);

    MemberStore reloaded(f.storage, f.log);
    CHECK(reloaded.members() == std::vector{member("a"), member("b")});
    CHECK(reloaded.findBySubject("subject-b")->id == "b");
    CHECK_FALSE(reloaded.find("c"));
    CHECK(reloaded.loadTokens("a") == tokens("a"));
    CHECK(reloaded.loadTokens("b").error() == "There are no saved tokens for member b.");

    REQUIRE(reloaded.setNeedsApproval("a", true));
    REQUIRE(reloaded.setNeedsApproval("a", true));
    CHECK(reloaded.find("a")->needsApproval);
    const Json reports = Json::array({Json::object({{"path", "/api/activity/play"}, {"body", Json::object({{"songId", "song-1"}})}})});
    REQUIRE(reloaded.saveReports("a", reports));
    CHECK(reloaded.loadReports("a") == reports);
    CHECK(reloaded.loadReports("b") == Json());
    REQUIRE(reloaded.saveReports("b", reports));
    REQUIRE(reloaded.saveReports("b", Json::array()));
    CHECK_FALSE(f.storage.entries.contains(MemberStore::reportEntry("b")));
    REQUIRE(reloaded.remove("a"));
    CHECK_FALSE(f.storage.entries.contains(MemberStore::tokenEntry("a")));
    CHECK_FALSE(f.storage.entries.contains(MemberStore::reportEntry("a")));
    CHECK(reloaded.saveReports("a", reports).error() == "Member a does not exist.");
    REQUIRE(reloaded.remove("b"));
    CHECK(f.storage.entries.empty());
}

TEST_CASE("a member needs an id of their own and a subject")
{
    Fixture f;
    MemberStore store(f.storage, f.log);
    Member unnamed = member("a");
    unnamed.subject.clear();
    CHECK(store.add(unnamed).error() == "A member needs an id and a subject.");
    Member keyless = member("a");
    keyless.key.id.clear();
    REQUIRE(store.add(keyless));
    CHECK(store.find("a")->key.id == "a");
    CHECK(store.add(member("a")).error() == "A member with id a already exists.");
    CHECK(store.update(member("b")).error() == "Member b does not exist.");
    CHECK(store.remove("b").error() == "Member b does not exist.");
    CHECK(store.saveTokens("b", tokens("b")).error() == "Member b does not exist.");
}

TEST_CASE("members of another server are out of sight until its address returns")
{
    Fixture f;
    MemberStore store(f.storage, f.log);
    store.setServer(kServer);
    REQUIRE(store.add(member("a")));
    REQUIRE(store.saveTokens("a", tokens("a")));
    int changes = 0;
    const Connection counting = store.changed.connect([&] { ++changes; });

    store.setServer(kOther);
    CHECK(changes == 1);
    CHECK(store.members().empty());
    CHECK_FALSE(store.find("a"));
    CHECK_FALSE(store.saveTokens("a", tokens("x")));
    CHECK_FALSE(store.remove("a"));

    // Someone signs in at the other server and leaves again.
    Member sameSubject = member("b");
    sameSubject.subject = "subject-a";
    REQUIRE(store.add(sameSubject));
    CHECK(store.findBySubject("subject-a")->id == "b");
    CHECK(store.add(member("a")).error() == "A member with id a already exists.");
    REQUIRE(store.remove("b"));

    store.setServer(kServer);
    CHECK(store.members() == std::vector{member("a")});
    CHECK(store.loadTokens("a") == tokens("a"));
}

TEST_CASE("the same address changes nothing")
{
    Fixture f;
    MemberStore store(f.storage, f.log);
    store.setServer(kServer);
    REQUIRE(store.add(member("a")));
    const int writes = f.storage.writes;
    int changes = 0;
    const Connection counting = store.changed.connect([&] { ++changes; });
    store.setServer(*Url::parse("https://music.baander.app/"));
    CHECK(changes == 0);
    CHECK(f.storage.writes == writes);
}

TEST_CASE("members that cannot be read are reported and not replaced")
{
    Fixture f;
    {
        MemberStore store(f.storage, f.log);
        REQUIRE(store.add(member("a")));
    }
    const std::string stored = f.members();
    f.storage.readFailure = "Permission denied";
    MemberStore store(f.storage, f.log);
    CHECK(f.log.lines == std::vector<std::string>{"The members of this device cannot be read: Permission denied"});
    CHECK(store.add(member("b")).error() == f.log.lines.front());
    store.setServer(kServer);
    CHECK(store.members().empty());
    CHECK(f.members() == stored);

    f.storage.readFailure.clear();
    REQUIRE(store.reload());
    REQUIRE(store.add(member("b")));
    CHECK(store.members().size() == 2);
}

TEST_CASE("a change that cannot be stored does not happen")
{
    Fixture f;
    MemberStore store(f.storage, f.log);
    REQUIRE(store.add(member("a")));
    int changes = 0;
    const Connection counting = store.changed.connect([&] { ++changes; });
    f.storage.writeFailure = "No space left";
    CHECK(store.add(member("b")).error() == "No space left");
    CHECK(store.setNeedsApproval("a", true).error() == "No space left");
    CHECK(store.remove("a").error() == "No space left");
    CHECK(store.members() == std::vector{member("a")});
    CHECK(changes == 0);
}
