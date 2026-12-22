#pragma once

#include "baander/client/api/api_client.h"

#include "support/fake_http.h"
#include "support/fake_keys.h"
#include "support/fake_web_socket.h"
#include "support/manual_host.h"

#include <chrono>
#include <memory>
#include <string>

namespace baander::client::test {

/** A signed-in client with a server that gives tickets and accepts connections when the test says so. */
struct LiveFixture
{
    LiveFixture()
    {
        api.setServer(*Url::parse("https://music.baander.app"));
        api.setKey(std::make_shared<FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
    }

    /** Requests to this path so far. */
    int asked(std::string_view path)
    {
        int count = 0;
        for (std::size_t i = 0; i < http.count(); ++i) count += http.at(i).request.url.path() == path;
        return count;
    }
    int ticketsAsked() { return asked("/api/ws/tickets"); }

    static Json ticketAnswer()
    {
        return Json::object({{"data", Json::object({
            {"ticket", std::string(64, 'a')}, {"expiresAt", "2026-12-22T21:45:00+00:00"}})}});
    }

    /** Gives the ticket that was asked for last, so that the client opens a connection. */
    FakeWebSocket::Connection &giveTicket()
    {
        http.last().answer(201, ticketAnswer());
        return webSocket.last();
    }

    ManualLoop clock;
    FakeHttp http;
    FakeWebSocket webSocket;
    ApiClient api{clock.loop, http};
};

} // namespace baander::client::test
