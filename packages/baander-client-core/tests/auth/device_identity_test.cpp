#include "baander/client/auth/device_identity.h"

#include "baander/client/base/uuid.h"

#include "support/manual_host.h"
#include "support/stored_entries.h"

#include <doctest/doctest.h>

using namespace baander::client;

TEST_CASE("the device ID is made once and kept")
{
    test::ManualLoop clock;
    test::FakeStorage storage;
    test::FakeLog log;
    const std::string id = deviceId(storage, clock.loop, log);
    CHECK(isUuid(id));
    CHECK(deviceId(storage, clock.loop, log) == id);

    storage.entries["device-id"] = "not an id";
    const std::string next = deviceId(storage, clock.loop, log);
    CHECK(isUuid(next));
    CHECK(next != id);
    CHECK(deviceId(storage, clock.loop, log) == next);
    CHECK(log.lines.empty());
}

TEST_CASE("the ID an earlier client made stays")
{
    test::ManualLoop clock;
    test::FakeStorage storage = test::storedByEarlierClient();
    test::FakeLog log;
    CHECK(deviceId(storage, clock.loop, log) == "618f6691-9cdc-42b9-952a-ade227b8b697");
}

TEST_CASE("a device ID that cannot be stored is reported")
{
    test::ManualLoop clock;
    test::FakeStorage storage;
    test::FakeLog log;
    storage.writeFailure = "No space left";
    CHECK(isUuid(deviceId(storage, clock.loop, log)));
    CHECK(log.lines == std::vector<std::string>{"Could not save the device ID: No space left"});
}
