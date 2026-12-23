#include "baander/client/playback/recovery_store.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

namespace {

constexpr const char *kDevice = "618f6691-9cdc-42b9-952a-ade227b8b697";

struct Lock final : InstallationLock
{
    explicit Lock(bool is) : free(is) {}
    bool hold() override { return free; }
    bool free;
};

struct Fixture
{
    RecoveryStore open(bool first = true)
    {
        Lock lock(first);
        return {clock.loop, storage, log, lock, kDevice};
    }

    test::ManualLoop clock;
    test::FakeStorage storage;
    test::FakeLog log;
};

Json record(const char *incarnation)
{
    return Json::object({{"incarnationId", incarnation}, {"checkpoint", Json::object({{"position", 71.25}})}});
}

} // namespace

TEST_CASE("the recovery record of an account")
{
    Fixture f;
    const RecoveryStore store = f.open();
    CHECK(store.load("anna").isNull());
    store.save("anna", record("first"));
    store.save("bo", record("second"));
    CHECK(store.load("anna") == record("first"));
    CHECK(f.open().load("bo") == record("second"));

    // A registration that came later keeps its record.
    store.remove("anna", "earlier");
    CHECK(store.load("anna") == record("first"));
    store.remove("anna", "first");
    CHECK(store.load("anna").isNull());
    CHECK(store.load("bo") == record("second"));
    CHECK(f.log.lines.empty());
}

TEST_CASE("the installation is one tab, and another process of it is one of its own")
{
    Fixture f;
    const RecoveryStore first = f.open();
    first.save("anna", record("first"));
    CHECK(first.isPersistent());
    CHECK(first.tabId() == "0504c2cd-edff-58e7-9b9c-8db6f09e2077");
    CHECK(f.open().tabId() == first.tabId());

    const RecoveryStore second = f.open(false);
    CHECK_FALSE(second.isPersistent());
    CHECK(second.tabId() != first.tabId());
    CHECK(second.tabId() != f.open(false).tabId());
    CHECK(second.load("anna").isNull());
    second.save("anna", record("second"));
    second.remove("anna", "first");
    CHECK(first.load("anna") == record("first"));
}

TEST_CASE("a storage that fails is logged")
{
    Fixture f;
    const RecoveryStore store = f.open();
    store.save("anna", record("first"));
    f.storage.writeFailure = "The disk is full.";
    store.save("anna", record("second"));
    store.remove("anna", "first");
    f.storage.readFailure = "No permission.";
    CHECK(store.load("anna").isNull());
    CHECK(f.log.lines == std::vector<std::string>{
        "The playback recovery record could not be saved: The disk is full.",
        "The playback recovery record could not be removed: The disk is full.",
        "The playback recovery record could not be read: No permission.",
    });
}
