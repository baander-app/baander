#include "baander/client/members/pin_service.h"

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
        api.setServer(address);
        add("a");
        add("b");
        REQUIRE(pins.change("a", "", "2468").ok());
    }

    void clear(const std::string &id)
    {
        service.clear(id, [this](const std::optional<Failure> &failure) { answers.push_back(failure ? failure->code : "cleared"); });
    }

    /** Somebody approves the code that the device shows. */
    void approve(const std::string &subject)
    {
        REQUIRE(http.last().request.url.path() == "/api/oauth/device/authorize");
        http.last().answer(200, Json::object({{"device_code", "device"}, {"user_code", "BCDF-GHJK"}, {"expires_in", 900}, {"interval", 5},
                                              {"verification_uri", "https://music.baander.app/device"}}));
        clock.advance(flow.interval());
        http.last().answer(200, Json::object({{"access_token", "new"}, {"refresh_token", "next"}, {"expires_in", 3600}, {"token_type", "DPoP"}}));
        REQUIRE(http.last().request.url.path() == "/api/auth/me");
        http.last().answer(200, Json::object({{"data", Json::object({{"publicId", subject}, {"name", "Anna"}})}}));
    }

    test::FakeHttp http;
    test::FakePinHasher hasher;
    ApiClient api{clock.loop, http};
    PinStore pins{storage, hasher, clock.loop};
    DeviceFlow flow{clock.loop, api, keys, members, DeviceFlow::Client{.id = "tv", .scopes = "profile", .deviceName = "Hall"}};
    PinService service{clock.loop, pins, flow};
    std::vector<std::string> answers;
};

} // namespace

TEST_CASE_FIXTURE(Fixture, "a forgotten PIN goes when its member approves the device again")
{
    std::vector<std::string> told;
    const Connection started = service.approvalStarted.connect([&](const std::string &id) { told.push_back("started " + id); });
    const Connection finished = service.approvalFinished.connect([&](const std::string &id, const std::optional<Failure> &failure) {
        told.push_back((failure ? "failed " : "finished ") + id);
    });
    clear("a");
    CHECK(service.awaited() == "a");
    CHECK(pins.has("a"));
    approve("user_a");
    CHECK(answers == std::vector<std::string>{"cleared"});
    CHECK(told == std::vector<std::string>{"started a", "finished a"});
    CHECK(service.awaited().empty());
    CHECK_FALSE(pins.has("a"));
}

TEST_CASE_FIXTURE(Fixture, "the PIN stays when another account approves")
{
    clear("a");
    approve("user_b");
    CHECK(answers == std::vector<std::string>{"other_account"});
    CHECK(pins.check("a", "2468").ok());
}

TEST_CASE_FIXTURE(Fixture, "a PIN that cannot be read is replaced only after its member approved the device")
{
    storage.entries.at(PinStore::entry("a")) = "{";
    CHECK_FALSE(pins.check("a", "2468").ok());
    CHECK_FALSE(pins.change("a", "", "1357").ok());
    CHECK_FALSE(pins.change("a", "2468", "1357").ok());
    clear("a");
    CHECK_FALSE(pins.change("a", "", "1357").ok());
    approve("user_a");
    CHECK(answers == std::vector<std::string>{"cleared"});
    CHECK(pins.change("a", "", "1357").ok());
}

TEST_CASE_FIXTURE(Fixture, "an approval that is cancelled leaves the PIN")
{
    clear("a");
    service.cancel();
    CHECK(answers == std::vector<std::string>{"cancelled"});
    CHECK(flow.state() == DeviceFlow::State::Idle);
    service.cancel();
    CHECK(answers.size() == 1);
    CHECK(pins.has("a"));
}

TEST_CASE_FIXTURE(Fixture, "a sign-in for another reason clears no PIN")
{
    clear("a");
    flow.cancel();
    CHECK(answers == std::vector<std::string>{"cancelled"});
    flow.startReapproval("a");
    approve("user_a");
    CHECK(flow.state() == DeviceFlow::State::Completed);
    CHECK(pins.has("a"));

    // The sign-in before has ended, which is not the end of this approval.
    clear("a");
    CHECK(service.awaited() == "a");
    flow.startReapproval("b");
    CHECK(answers == std::vector<std::string>{"cancelled", "cancelled"});
    approve("user_b");
    CHECK(pins.has("a"));
}

TEST_CASE_FIXTURE(Fixture, "nobody is answered inside the call that asked")
{
    clear("b");
    CHECK(answers.empty());
    clock.settle();
    CHECK(answers == std::vector<std::string>{"no_pin"});

    api.setServer({});
    clear("a");
    CHECK(answers.size() == 1);
    CHECK(service.awaited().empty());
    clock.settle();
    CHECK(answers.back() == "sign_in_failed");

    api.setServer(address);
    clear("a");
    clear("a");
    clock.settle();
    CHECK(answers.back() == "approval_running");
    CHECK(service.awaited() == "a");
}

TEST_CASE_FIXTURE(Fixture, "a listener may cancel an approval as it starts")
{
    const Connection connection = service.approvalStarted.connect([&](const std::string &) { service.cancel(); });
    clear("a");
    clock.settle();
    CHECK(answers == std::vector<std::string>{"cancelled"});
    CHECK(http.count() == 0);
}
