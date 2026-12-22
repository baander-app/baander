#include "baander/client/auth/session_store.h"

#include "support/print.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

const Url kServer = *Url::parse("https://music.baander.app");

} // namespace

TEST_CASE("a session stored by an earlier client is read and gains its server")
{
    test::FakeStorage storage = test::storedByEarlierClient();
    SessionStore store(storage);
    const auto loaded = store.load(kServer);
    REQUIRE(loaded);
    REQUIRE(*loaded);
    const StoredSession &session = **loaded;
    CHECK(session.key == KeyRef{"5f0c6f0e-2b6c-4a53-9d1a-7a1f0a0b1c2d", "tpm2"});
    CHECK(session.tokens == Tokens{"access-anna", "refresh-anna", parseIsoTime("2026-12-22T18:30:05.250Z"), "profile library"});
    CHECK(session.profile["name"].string() == "Anna Sørensen");
    CHECK(session.profile.contains("pendingEmail"));
    CHECK(session.nonce == "nonce-7");
    CHECK(session.server == "https://music.baander.app");

    // From now on the session is of that server, whatever address is configured.
    CHECK((*store.load(*Url::parse("https://other.baander.app")))->server == "https://music.baander.app");
}

TEST_CASE("a session is read as it was saved")
{
    test::FakeStorage storage;
    SessionStore store(storage);
    CHECK_FALSE(store.load(kServer)->has_value());
    const StoredSession session{
        .key = {"key-1", "file"},
        .tokens = {.accessToken = "access", .refreshToken = "refresh", .expiresAt = std::nullopt, .scope = {}},
        .profile = Json::object({{"name", "Bo"}}),
        .nonce = "nonce",
        .server = kServer.origin(),
    };
    REQUIRE(store.save(session));
    CHECK(*store.load(kServer) == session);
    REQUIRE(store.clear());
    CHECK_FALSE(store.load(kServer)->has_value());
}

TEST_CASE("a session that cannot be read is reported and kept")
{
    test::FakeStorage storage = test::storedByEarlierClient();
    const std::string before = storage.entries["session.json"];
    SessionStore store(storage);
    storage.readFailure = "Permission denied";
    CHECK(store.load(kServer).error() == "Permission denied");
    CHECK(storage.entries["session.json"] == before);

    storage.readFailure.clear();
    storage.entries["session.json"] = "{";
    CHECK(store.load(kServer).error() == "The saved session file is malformed.");
    storage.entries["session.json"] = R"({"keyId":"key-1"})";
    CHECK(store.load(kServer).error() == "The saved session file does not hold a complete session.");
    CHECK(storage.entries["session.json"] == R"({"keyId":"key-1"})");
}

TEST_CASE("a session that cannot be saved is reported, and the earlier one stays")
{
    test::FakeStorage storage = test::storedByEarlierClient();
    SessionStore store(storage);
    StoredSession session = **store.load(kServer);
    session.nonce = "nonce-8";
    storage.writeFailure = "No space left";
    CHECK(store.save(session).error() == "No space left");
    CHECK((*store.load(kServer))->nonce == "nonce-7");
}
