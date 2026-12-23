#include "baander/client/members/member_picker.h"
#include "baander/client/members/member_settings.h"

#include "support/fake_http.h"
#include "support/fake_pin_hasher.h"
#include "support/household.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <optional>

using namespace baander::client;

namespace {

struct Fixture : test::Household
{
    Fixture()
    {
        add("a");
        add("b");
        REQUIRE(pins.change("a", "", "2468").ok());
    }

    test::FakeHttp http;
    test::FakePinHasher hasher;
    ApiClient api{clock.loop, http};
    PinStore pins{storage, hasher, clock.loop};
    DeviceFlow flow{clock.loop, api, keys, members, DeviceFlow::Client{.id = "tv", .scopes = "profile", .deviceName = "Hall"}};
    PinService service{clock.loop, pins, flow};
    ActiveMember active{clock.loop, members, nullptr};
    MemberPicker picker{members, pins, active};
    std::optional<MemberSettings> settings{std::in_place, members, pins, service};
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "the choice shows who is active, who has a PIN and how long it is locked")
{
    int changes = 0;
    const Connection connection = picker.changed.connect([&] { ++changes; });
    active.switchTo("b", {});
    CHECK(changes == 1);
    for (int i = 0; i < 5; ++i) CHECK_FALSE(pins.check("a", "1111").ok());
    const auto entries = picker.entries();
    REQUIRE(entries.size() == 2);
    CHECK(entries[0] == PickerEntry{.member = *members.find("a"), .hasPin = true, .isActive = false, .lockedFor = seconds(60)});
    CHECK(entries[1] == PickerEntry{.member = *members.find("b"), .hasPin = false, .isActive = true, .lockedFor = seconds(0)});

    changes = 0;
    REQUIRE(members.remove("b"));
    CHECK(changes >= 1);
    CHECK(picker.entries().size() == 1);
}

TEST_CASE_FIXTURE(Fixture, "the choice hears that a PIN is locked")
{
    int changes = 0;
    const Connection connection = picker.changed.connect([&] { ++changes; });
    for (int i = 0; i < 4; ++i) CHECK_FALSE(pins.check("a", "1111").ok());
    CHECK(changes == 0);
    CHECK_FALSE(pins.check("a", "1111").ok());
    CHECK(changes == 1);
    // Another try while it is locked makes it no longer.
    CHECK_FALSE(pins.check("a", "1111").ok());
    CHECK(changes == 1);
}

TEST_CASE_FIXTURE(Fixture, "choosing a member asks for the approval before the PIN")
{
    CHECK(picker.actionFor("a") == PickAction::AskPin);
    CHECK(picker.actionFor("b") == PickAction::Select);
    CHECK(picker.actionFor("c") == PickAction::Missing);
    REQUIRE(members.setNeedsApproval("a", true));
    CHECK(picker.actionFor("a") == PickAction::ApproveAgain);
}

TEST_CASE_FIXTURE(Fixture, "the settings change the PIN of the selected member and say why it failed")
{
    CHECK_FALSE(settings->changePin("", "1357"));
    CHECK(settings->message() == "No member is selected.");
    settings->select("a");
    CHECK(settings->message().empty());
    CHECK_FALSE(settings->changePin("1111", "1357"));
    CHECK_FALSE(settings->message().empty());
    CHECK(settings->changePin("2468", "1357"));
    CHECK(settings->message().empty());
    CHECK(pins.check("a", "1357").ok());

    settings->select("b");
    CHECK(settings->changePin("", "8642"));
    CHECK(pins.has("b"));
}

TEST_CASE_FIXTURE(Fixture, "the settings close when their member goes")
{
    settings->select("a");
    int changes = 0;
    const Connection connection = settings->changed.connect([&] { ++changes; });
    settings->select("a");
    CHECK(changes == 0);
    REQUIRE(members.remove("a"));
    CHECK(changes == 1);
    CHECK(settings->memberId().empty());
    CHECK_FALSE(settings->member());
}

TEST_CASE_FIXTURE(Fixture, "clearing a PIN is shown until the approval has ended")
{
    std::vector<std::string> cleared;
    const Connection connection = settings->pinCleared.connect([&](const std::optional<Failure> &failure) {
        CHECK_FALSE(settings->isClearingPin());
        cleared.push_back(failure ? failure->code : "cleared");
    });
    settings->clearPin();
    CHECK(settings->message() == "No member is selected.");
    settings->select("b");
    settings->clearPin();
    CHECK(settings->message() == "This member has no PIN to clear.");
    CHECK(cleared.empty());

    api.setServer(address);
    settings->select("a");
    settings->clearPin();
    CHECK(settings->isClearingPin());
    CHECK(service.awaited() == "a");
    settings->clearPin();
    CHECK(settings->message().empty());
    service.cancel();
    CHECK(cleared == std::vector<std::string>{"cancelled"});
    CHECK(settings->message() == "The PIN clear approval was cancelled.");
    CHECK(pins.has("a"));
}

TEST_CASE_FIXTURE(Fixture, "a listener may close the settings when the clearing ends")
{
    const Connection connection = settings->changed.connect([&] {
        if (settings && !settings->isClearingPin() && !settings->message().empty()) settings.reset();
    });
    api.setServer(address);
    settings->select("a");
    settings->clearPin();
    service.cancel();
    CHECK_FALSE(settings);
}
