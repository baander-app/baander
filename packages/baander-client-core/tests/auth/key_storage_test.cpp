#include "baander/client/auth/key_storage.h"

#include "support/fake_keys.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

struct Stores
{
    test::FakeKeyStore tpm{"tpm2", {.usable = true, .faulty = false, .summary = "TPM"}};
    test::FakeKeyStore files{"file", {.usable = true, .faulty = false, .summary = "Files"}};
};

} // namespace

TEST_CASE("a new key goes to the preferred store that works")
{
    Stores stores;
    KeyStorage storage({&stores.tpm, &stores.files});
    CHECK(storage.status().store == "tpm2");
    CHECK(storage.status().summary == "TPM");
    CHECK_FALSE(storage.status().faulty);

    const auto created = storage.create("key-1");
    REQUIRE(created);
    CHECK(created->ref == KeyRef{"key-1", "tpm2"});
    CHECK(stores.tpm.keys.contains("key-1"));
    CHECK(stores.files.keys.empty());
}

TEST_CASE("the last store takes new keys when the preferred one fails its probe")
{
    Stores stores;
    stores.tpm.state = {.usable = false, .faulty = false, .summary = "no TPM found"};
    KeyStorage storage({&stores.tpm, &stores.files});
    CHECK(storage.status().store == "file");
    CHECK(storage.status().summary == "Files (no TPM found)");
    CHECK_FALSE(storage.status().faulty);
    CHECK(storage.create("key-1")->ref.store == "file");

    stores.tpm.state = {.usable = false, .faulty = true, .summary = "TPM present but could not be opened"};
    CHECK(storage.probe().faulty);

    stores.tpm.state = {.usable = true, .faulty = false, .summary = "TPM"};
    CHECK(storage.probe().store == "tpm2");
}

TEST_CASE("a store that cannot create a key is replaced by the last one")
{
    Stores stores;
    stores.tpm.createFailure = "The TPM is full.";
    KeyStorage storage({&stores.tpm, &stores.files});
    const auto created = storage.create("key-1");
    REQUIRE(created);
    CHECK(created->ref == KeyRef{"key-1", "file"});
    CHECK(storage.status().store == "file");
    CHECK(storage.status().summary == "Files (tpm2 unavailable: The TPM is full.)");
    CHECK(storage.status().faulty);
    CHECK(storage.create("key-2")->ref.store == "file");

    storage.probe();
    stores.files.createFailure = "The disk is full.";
    CHECK(storage.create("key-3").error() == "The TPM is full. The disk is full.");
}

TEST_CASE("a stored key is found in the store it was created in")
{
    Stores stores;
    REQUIRE(stores.tpm.create("old"));
    stores.tpm.state.usable = false;
    KeyStorage storage({&stores.tpm, &stores.files});
    CHECK(storage.load({"old", "tpm2"}).has_value());
    CHECK(storage.load({"old", "tpm"}).has_value());
    CHECK_FALSE(storage.load({"old", "file"}).has_value());
    CHECK(storage.remove({"old", "tpm2"}).has_value());
    CHECK(stores.tpm.keys.empty());

    // An entry without the name of a store is of a client that only had files.
    REQUIRE(stores.files.create("older"));
    CHECK(storage.load({"older", ""}).has_value());
}
