#include "baander/client/base/encoding.h"
#include "baander/client/base/json.h"
#include "baander/client/members/pin_store.h"

#include "support/fake_pin_hasher.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;
using Status = PinResult::Status;

namespace {

struct Fixture
{
    PinResult fail(int times)
    {
        PinResult result;
        for (int i = 0; i < times; ++i) result = pins.check("a", "0000");
        return result;
    }
    Json record() { return Json::parse(storage.entries.at(PinStore::entry("a"))).value(); }
    void setRecord(const Json &json) { storage.entries[PinStore::entry("a")] = json.dump(); }

    test::ManualLoop clock;
    test::FakeStorage storage;
    test::FakePinHasher hasher;
    PinStore pins{storage, hasher, clock.loop};
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a PIN is stored as a salted hash")
{
    std::vector<std::string> changed;
    const Connection connection = pins.changed.connect([&](const std::string &id) { changed.push_back(id); });
    CHECK_FALSE(pins.has("a"));
    CHECK(pins.check("a", "2468").status == Status::NoPin);
    REQUIRE(pins.change("a", "", "2468").ok());
    CHECK(pins.has("a"));
    CHECK(changed == std::vector<std::string>{"a"});

    const Json stored = record();
    CHECK(PinStore::entry("a") == "pins/ca978112ca1bbdcafac231b39a23dc4da786eff8147c4e72b9807785afee48bb.pin.json");
    CHECK(stored["version"].integer() == 1);
    CHECK(base64Decode(stored["salt"].string())->size() == 16);
    CHECK(base64Decode(stored["hash"].string())->size() == 32);
    CHECK(hasher.lastCost == Argon2Cost{.memoryKiB = 19456, .iterations = 2, .lanes = 1});
    CHECK(storage.entries.at(PinStore::entry("a")).find("2468") == std::string::npos);

    REQUIRE(pins.change("b", "", "2468").ok());
    CHECK(storage.entries.at(PinStore::entry("b")) != storage.entries.at(PinStore::entry("a")));
}

TEST_CASE_FIXTURE(Fixture, "a right PIN clears the wrong ones before it")
{
    REQUIRE(pins.change("a", "", "2468").ok());
    CHECK(pins.check("a", "2468").ok());
    CHECK(storage.writes == 1);

    const PinResult wrong = fail(4);
    CHECK(wrong.status == Status::Wrong);
    CHECK(wrong.attemptsLeft == 1);
    CHECK(wrong.message == "That PIN is incorrect. 1 attempt left.");
    CHECK(pins.attemptsLeft("a") == 1);
    CHECK(pins.check("a", "2468").ok());
    CHECK(pins.attemptsLeft("a") == 5);
    CHECK(fail(1).message == "That PIN is incorrect. 4 attempts left.");
}

TEST_CASE_FIXTURE(Fixture, "five wrong PINs lock one member for a minute")
{
    REQUIRE(pins.change("a", "", "2468").ok());
    REQUIRE(pins.change("b", "", "1357").ok());
    const PinResult fifth = fail(5);
    CHECK(fifth.status == Status::Locked);
    CHECK(fifth.lockedFor == 60s);
    CHECK(fifth.attemptsLeft == 0);
    CHECK(fifth.message == "Locked for 60 seconds.");
    CHECK(pins.check("b", "1357").ok());

    const int hashes = hasher.hashes;
    CHECK(pins.check("a", "2468").status == Status::Locked);
    CHECK(hasher.hashes == hashes);
    CHECK(pins.attemptsLeft("a") == 0);

    SUBCASE("which passes")
    {
        clock.advance(30s);
        CHECK(pins.check("a", "2468").lockedFor == 30s);
        clock.advance(29'500ms);
        CHECK(pins.lockedFor("a") == 1s);
        clock.advance(500ms);
        CHECK(pins.lockedFor("a") == 0s);
        CHECK(pins.attemptsLeft("a") == 5);
        CHECK(fail(1).attemptsLeft == 4);
        CHECK(pins.check("a", "2468").ok());
    }
    SUBCASE("also after a restart")
    {
        PinStore again(storage, hasher, clock.loop);
        CHECK(again.check("a", "2468").status == Status::Locked);
        CHECK(again.lockedFor("a") == 60s);
    }
    SUBCASE("which a clock that is set back does not end")
    {
        clock.host.setWallTime(clock.loop.wallNow() - 48h);
        CHECK(pins.lockedFor("a") == 60s);
        CHECK(pins.check("a", "2468").status == Status::Locked);
        clock.advance(59s);
        CHECK(pins.check("a", "2468").lockedFor == 1s);
        clock.advance(1s);
        CHECK(pins.check("a", "2468").ok());
    }
}

TEST_CASE_FIXTURE(Fixture, "a PIN is changed by who knows it")
{
    REQUIRE(pins.change("a", "", "2468").ok());
    for (const char *next : {"123", "1234567890123", "12a4", "", "１２３４"}) {
        CAPTURE(next);
        const PinResult result = pins.change("a", "2468", next);
        CHECK(result.status == Status::Invalid);
        CHECK(result.message == "A PIN is 4 to 12 digits.");
    }
    const PinResult refused = pins.change("a", "0000", "1357");
    CHECK(refused.status == Status::Wrong);
    CHECK(refused.message == "The current PIN is incorrect. 4 attempts left.");
    CHECK(refused.attemptsLeft == 4);
    REQUIRE(pins.change("a", "2468", "123456789012").ok());
    CHECK(pins.check("a", "2468").status == Status::Wrong);
    CHECK(pins.check("a", "123456789012").ok());

    fail(5);
    CHECK(pins.change("a", "123456789012", "1357").status == Status::Locked);
}

TEST_CASE_FIXTURE(Fixture, "a PIN that cannot be read guards its member")
{
    REQUIRE(pins.change("a", "", "2468").ok());
    std::string reason;
    SUBCASE("when the storage fails")
    {
        storage.readFailure = "Permission denied.";
        reason = "Permission denied.";
    }
    SUBCASE("when it is damaged")
    {
        storage.entries[PinStore::entry("a")] = "{\"version\":1,";
        reason = "The PIN file for member a is malformed.";
    }
    SUBCASE("when its salt is cut off")
    {
        Json json = record();
        setRecord(json.set("salt", "AAAA"));
        reason = "The PIN file for member a is malformed.";
    }
    SUBCASE("when its cost would stop the device")
    {
        Json json = record();
        setRecord(json.set("memoryKiB", 1'000'000'000));
        reason = "The PIN file for member a is malformed.";
    }
    SUBCASE("when a later client wrote it")
    {
        Json json = record();
        setRecord(json.set("version", 2));
        reason = "The PIN file for member a has an unknown version.";
    }
    CHECK(pins.has("a"));
    for (const PinResult &result : {pins.check("a", "2468"), pins.change("a", "", "1357"), pins.change("a", "2468", "1357")}) {
        CHECK(result.status == Status::Failed);
        CHECK(result.message == reason);
    }
    CHECK(storage.writes == 1);

    REQUIRE(pins.erase("a").has_value());
    storage.readFailure.clear();
    CHECK_FALSE(pins.has("a"));
}

TEST_CASE_FIXTURE(Fixture, "an attempt that cannot be counted does not count as right")
{
    REQUIRE(pins.change("a", "", "2468").ok());
    storage.writeFailure = "The disk is full.";
    CHECK(fail(1).status == Status::Failed);
    CHECK(pins.check("a", "2468").ok());
    CHECK(pins.change("a", "2468", "1357").message == "The disk is full.");
    CHECK(pins.erase("a").error() == "The disk is full.");
    storage.writeFailure.clear();
    hasher.failure = "No memory.";
    CHECK(pins.check("a", "2468").message == "No memory.");
}

TEST_CASE_FIXTURE(Fixture, "nobody has no PIN")
{
    CHECK_FALSE(pins.has(""));
    CHECK(pins.check("", "2468").status == Status::Failed);
    CHECK(pins.change("", "", "2468").status == Status::Failed);
    CHECK(pins.erase("").has_value());
    CHECK(pins.attemptsLeft("") == 5);
}
