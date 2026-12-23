#pragma once

#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"

#include "support/live_fixture.h"

#include <doctest/doctest.h>

#include <optional>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** A signed-in client with live updates of a few families. */
struct LiveDataFixture : LiveFixture
{
    /** Lets the server confirm what the account may follow; it announces every family then. */
    void goLive()
    {
        live.start();
        giveTicket().open();
        tell("live.ready", families);
        REQUIRE(live.state().ready);
    }

    void tell(const char *type, const std::vector<std::string> &named)
    {
        Json names = Json::array();
        for (const std::string &family : named) names.append(family);
        webSocket.last().receive(Json::object({
            {"type", type}, {"version", 1}, {"subscriptionId", std::string(32, 'a')}, {"authorizationGeneration", "1"},
            {"families", std::move(names)}, {"authorizationFingerprint", "bbbbbbbbbbbbbbbb"},
            {"health", Json::object({{"state", "current"}, {"oldestPendingAgeMs", 0}})},
        }));
    }
    /** Lets time pass on a live connection, whose server says every five seconds that it is there. */
    void pass(milliseconds duration)
    {
        for (; duration > std::chrono::seconds(5); duration -= std::chrono::seconds(5)) {
            clock.advance(std::chrono::seconds(5));
            tell("live.health", {});
        }
        clock.advance(duration);
    }
    void change(const std::string &family) { tell("live.changed", {family}); }

    std::vector<std::string> families{"playlists", "notifications"};
    LiveSocket socket{clock.loop, api, webSocket};
    LiveUpdates live{clock.loop, api, socket};
};

} // namespace baander::client::test
