#include "baander/client/auth/pending_logouts.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/manual_host.h"
#include "support/print.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

struct Fixture
{
    PendingLogout logout(std::string id, milliseconds lifetime = 1h)
    {
        REQUIRE(files.create(id));
        return {
            .createdAt = clock.loop.wallNow(),
            .server = *Url::parse("https://music.baander.app"),
            .key = {.id = id, .store = "file"},
            .tokens = {.accessToken = "access-" + id, .refreshToken = "refresh-" + id,
                       .expiresAt = clock.loop.wallNow() + lifetime, .scope = {}},
        };
    }

    bool isStored(std::string_view id) const { return storage.entries.contains("logouts/" + std::string(id) + ".json"); }
    bool isGone(std::string_view id) const { return !isStored(id) && !files.keys.contains(id); }

    test::ManualLoop clock;
    test::FakeHttp http;
    test::FakeStorage storage;
    test::FakeLog log;
    test::FakeKeyStore files{"file"};
    KeyStorage keys{{&files}};
    std::unique_ptr<PendingLogouts> logouts = std::make_unique<PendingLogouts>(clock.loop, http, storage, keys, log);
};

const Json kEnded = Json::object({{"data", Json::object({{"message", "Token revoked."}})}});
const Json kRenewed = Json::object(
    {{"data", Json::object({{"accessToken", "access-new"}, {"refreshToken", "refresh-new"}, {"expiresIn", 900}})}});

} // namespace

TEST_CASE("a logout is stored until its server confirms it")
{
    Fixture f;
    f.logouts->add(f.logout("a"));
    CHECK(f.isStored("a"));
    REQUIRE(f.http.count() == 1);
    CHECK(f.http.last().request.method == "POST");
    CHECK(f.http.last().target() == "https://music.baander.app/api/auth/logout");
    CHECK(f.http.last().header("Authorization") == "DPoP access-a");
    CHECK(f.http.last().request.inactivityTimeout == 10s);
    f.http.last().answer(200, kEnded);
    CHECK(f.isGone("a"));
    CHECK(f.log.lines.empty());
    f.clock.advance(1h);
    CHECK(f.http.count() == 1);
}

TEST_CASE("a logout an earlier client stored is sent")
{
    Fixture f;
    f.storage = test::storedByEarlierClient();
    REQUIRE(f.files.create("0d2f3c1a-8b7e-4c55-a0d4-3e9b7c6d5f41"));
    f.logouts->deliver();
    REQUIRE(f.http.count() == 1);
    CHECK(f.http.last().target() == "https://music.baander.app/api/auth/logout");
    CHECK(f.http.last().header("Authorization") == "DPoP access-anna");
    f.http.last().answer(200, kEnded);
    CHECK(f.isGone("0d2f3c1a-8b7e-4c55-a0d4-3e9b7c6d5f41"));
}

TEST_CASE("renewed tokens are stored before the logout uses them")
{
    Fixture f;
    f.logouts->add(f.logout("a", 1s));
    CHECK(f.http.last().target() == "https://music.baander.app/api/auth/refresh");
    CHECK(f.http.last().request.inactivityTimeout == 10s);
    f.http.last().answer(200, kRenewed);
    REQUIRE(f.http.count() == 2);
    CHECK(f.http.last().header("Authorization") == "DPoP access-new");
    CHECK((*Json::parse(f.storage.entries.at("logouts/a.json")))["tokens"]["refreshToken"].string() == "refresh-new");
    CHECK(f.files.keys.contains("a"));
    f.http.last().answer(200, kEnded);
    CHECK(f.isGone("a"));
}

TEST_CASE("a page that something else at the server's address has for everything ends no logout")
{
    Fixture f;
    f.logouts->add(f.logout("a"));
    f.http.last().answer(200, Json("Welcome"));
    CHECK(f.isStored("a"));
    f.clock.advance(5s);
    REQUIRE(f.http.count() == 2);
    f.http.last().answer(200, kEnded);
    CHECK(f.isGone("a"));
}

TEST_CASE("a refused refresh ends the logout")
{
    Fixture f;
    f.logouts->add(f.logout("a", 1s));
    SUBCASE("which the server refuses")
    {
        f.http.last().answer(401, Json::object({{"error", Json::object({{"message", "Invalid token."}, {"code", 401}})}}));
        CHECK(f.isGone("a"));
    }
    SUBCASE("and not one that something else at the server's address refuses")
    {
        f.http.last().answer(401);
        CHECK(f.isStored("a"));
    }
    CHECK(f.http.count() == 1);
}

TEST_CASE("a logout without an answer is tried again, later each time")
{
    Fixture f;
    f.logouts->add(f.logout("a"));
    for (const seconds delay : {2s, 4s, 8s, 16s, 32s, 64s, 128s, 256s, 300s, 300s}) {
        CAPTURE(delay.count());
        const std::size_t sent = f.http.count();
        f.http.last().fail(HttpError::Unreachable);
        CHECK(f.isStored("a"));
        // Up to as much again is added by chance, but never more than five minutes in all.
        f.clock.advance(delay - 1ms);
        CHECK(f.http.count() == sent);
        f.clock.advance(std::min<milliseconds>(delay, 300s - delay) + 1ms);
        CHECK(f.http.count() == sent + 1);
    }
}

TEST_CASE("a server that names a time is asked again at that time")
{
    Fixture f;
    f.logouts->add(f.logout("a"));
    f.http.last().answer(503, {}, {{"Retry-After", "60"}});
    f.clock.advance(59s);
    CHECK(f.http.count() == 1);
    f.clock.advance(1s);
    CHECK(f.http.count() == 2);

    f.http.last().answer(503, {}, {{"Retry-After", "86400"}});
    f.clock.advance(300s);
    CHECK(f.http.count() == 3);
}

TEST_CASE("a new logout does not wait for the delay of the others")
{
    Fixture f;
    f.logouts->add(f.logout("a"));
    f.http.last().fail(HttpError::Unreachable);
    f.clock.advance(1s);
    f.logouts->add(f.logout("b"));
    CHECK(f.http.last().header("Authorization") == "DPoP access-a");
    // One that comes while a request is on its way gets the pass after it.
    f.logouts->add(f.logout("c"));
    CHECK(f.http.count() == 2);
    for (int i = 0; i < 3; ++i) f.http.last().answer(200, kEnded);
    CHECK(f.storage.entries.empty());
    CHECK(f.files.keys.empty());
}

TEST_CASE("a logout whose key is gone or cannot sign is dropped unsent")
{
    Fixture f;
    const PendingLogout gone = f.logout("a");
    f.files.keys.clear();
    f.logouts->add(gone);
    CHECK(f.isGone("a"));

    const PendingLogout broken = f.logout("b");
    f.files.keys.at("b")->failure = "The TPM was cleared.";
    f.logouts->add(broken);
    CHECK(f.isGone("b"));
    CHECK(f.http.count() == 0);
}

TEST_CASE("a logout that cannot be stored is sent once")
{
    Fixture f;
    f.storage.writeFailure = "No space left";
    f.logouts->add(f.logout("a"));
    CHECK(f.log.lines == std::vector<std::string>{"Could not store a pending logout: No space left"});
    f.storage.writeFailure.clear();
    REQUIRE(f.http.count() == 1);
    f.http.last().answer(503);
    CHECK(f.isGone("a"));
    f.clock.advance(1h);
    CHECK(f.http.count() == 1);
}

TEST_CASE("the oldest of more than twenty get one last attempt")
{
    Fixture f;
    // Nothing is sent while the first request waits for its answer.
    for (int i = 0; i < 22; ++i) {
        f.logouts->add(f.logout("key-" + std::to_string(100 + i)));
        f.clock.advance(1ms);
    }
    CHECK(f.storage.entries.size() == 22);
    f.http.last().answer(503);
    for (int i = 0; i < 22; ++i) f.http.last().answer(503);
    CHECK(f.storage.entries.size() == 20);
    CHECK(f.isGone("key-100"));
    CHECK(f.isGone("key-101"));
    CHECK(f.isStored("key-102"));
}

TEST_CASE("an entry that cannot be read is skipped and kept")
{
    Fixture f;
    f.storage.entries["logouts/a.json"] = "{";
    f.storage.entries["logouts/b.json"] = R"({"keyId":"c","server":"https://music.baander.app"})";
    f.storage.entries["logouts/a.json.tmp-1"] = "{";
    f.logouts->deliver();
    CHECK(f.http.count() == 0);
    CHECK(f.storage.entries.size() == 3);
    CHECK(f.log.lines == std::vector<std::string>{"Skipping an unreadable pending logout: logouts/a.json",
                                                  "Skipping an unreadable pending logout: logouts/b.json"});
}

TEST_CASE("a client that closes keeps its logouts for the next start")
{
    Fixture f;
    f.logouts->add(f.logout("a"));
    f.logouts.reset();
    CHECK(f.http.last().cancelled);
    CHECK(f.isStored("a"));
    f.clock.advance(1h);
    CHECK(f.http.count() == 1);
}
