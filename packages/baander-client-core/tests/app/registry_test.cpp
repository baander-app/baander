#include "baander/client/app/registry.h"

#include "support/manual_host.h"
#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;
using baander::client::test::ManualLoop;

namespace {

struct Received
{
    std::vector<NamedOutcome> outcomes;
    Registry::Report report()
    {
        return [this](NamedOutcome outcome) { outcomes.push_back(std::move(outcome)); };
    }
};

} // namespace

TEST_CASE("an operation reports one outcome")
{
    Registry registry;
    Registry::Report later;
    bool ended = false;
    registry.addOperation("films.rename", [&](const NamedCall &call, Registry::Report report) {
        CHECK(call.parameters["title"].string() == "Ærø");
        later = std::move(report);
        return Connection([&ended] { ended = true; });
    });
    Received received;

    SUBCASE("and ends with it")
    {
        const Connection connection = registry.call("films.rename", {.parameters = Json::object({{"title", "Ærø"}})}, received.report());
        CHECK(received.outcomes.empty());
        later(NamedReply{.value = 1});
        CHECK(ended);
        later(NamedReply{.value = 2});
        REQUIRE(received.outcomes.size() == 1);
        CHECK(received.outcomes[0]->value == Json(1));
    }
    SUBCASE("unless its connection ends first")
    {
        Connection connection = registry.call("films.rename", {.parameters = Json::object({{"title", "Ærø"}})}, received.report());
        connection.disconnect();
        CHECK(ended);
        later(NamedReply{.value = 1});
        CHECK(received.outcomes.empty());
    }
}

TEST_CASE("an action answers inside the call")
{
    Registry registry;
    registry.addAction("add", [](const NamedCall &call) -> NamedOutcome {
        if (call.body.empty()) return std::unexpected(failure("empty", "Nothing to add."));
        return NamedReply{.value = Json::object(), .body = call.body + "!", .bodyType = call.bodyType};
    });
    Received received;
    const Connection first = registry.call("add", {}, received.report());
    const Connection second = registry.call("add", {.body = "a", .bodyType = "text/plain"}, received.report());
    REQUIRE(received.outcomes.size() == 2);
    CHECK(received.outcomes[0].error().code == "empty");
    CHECK(received.outcomes[1]->body == "a!");
    CHECK(received.outcomes[1]->bodyType == "text/plain");
}

TEST_CASE("a state reports its value and every change")
{
    Registry registry;
    ManualLoop clock;
    Signal<> changed;
    Signal<const std::string &> renamed;
    int value = 1;
    registry.addState("volume", clock.loop, [&value] { return Json(value); }, changed, renamed);
    Received received;

    SUBCASE("while it is watched")
    {
        Connection connection = registry.watch("volume", {}, received.report());
        value = 2;
        changed();
        renamed("a");
        CHECK(received.outcomes.size() == 1);
        clock.settle();
        changed();
        clock.settle();
        value = 3;
        changed();
        connection.disconnect();
        clock.settle();
        changed();
        clock.settle();
        REQUIRE(received.outcomes.size() == 2);
        CHECK(received.outcomes[0]->value == Json(1));
        CHECK(received.outcomes[1]->value == Json(2));
    }
    SUBCASE("and once when it is called")
    {
        const Connection connection = registry.call("volume", {}, received.report());
        value = 2;
        changed();
        clock.settle();
        REQUIRE(received.outcomes.size() == 1);
        CHECK(received.outcomes[0]->value == Json(1));
    }
    SUBCASE("until a receiver ends its own watch")
    {
        Connection connection;
        int calls = 0;
        connection = registry.watch("volume", {}, [&](const NamedOutcome &) {
            if (++calls == 2) connection.disconnect();
        });
        for (value = 2; value < 5; ++value) {
            changed();
            clock.settle();
        }
        CHECK(calls == 2);
    }
}

TEST_CASE("a failure ends a watch")
{
    Registry registry;
    Registry::Report report;
    registry.addState("rows", [&report](const NamedCall &, Registry::Report given) {
        report = std::move(given);
        return Connection();
    });
    Received received;
    const Connection connection = registry.watch("rows", {}, received.report());
    report(std::unexpected(failure("gone", "Gone.")));
    report(NamedReply{.value = 1});
    REQUIRE(received.outcomes.size() == 1);
    CHECK(received.outcomes[0].error().code == "gone");
}

TEST_CASE("an unknown name fails")
{
    Registry registry;
    registry.addAction("add", [](const NamedCall &) -> NamedOutcome { return NamedReply{}; });
    Received received;
    const Connection call = registry.call("subtract", {}, received.report());
    const Connection watch = registry.watch("add", {}, received.report());
    REQUIRE(received.outcomes.size() == 2);
    CHECK(received.outcomes[0].error().code == "unknown_name");
    CHECK(received.outcomes[1].error().message == "The client core has no state add.");
}
