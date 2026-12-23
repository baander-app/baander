#pragma once

#include "baander/client/live/live_socket.h"
#include "baander/client/party/party_client.h"

#include "support/fake_keys.h"
#include "support/fake_party_server.h"
#include "support/manual_host.h"
#include "support/print.h"

#include <memory>
#include <optional>
#include <string>

namespace baander::client::test {

/** A signed-in member's client beside a server with one party. */
struct PartyFixture
{
    explicit PartyFixture(std::string kind = "jam")
        : party(clock.loop, server, std::move(kind))
    {
        api.setServer(*Url::parse("https://music.baander.app"));
        api.setKey(std::make_shared<FakeKey>());
        api.setTokens({.accessToken = "access", .refreshToken = {}, .expiresAt = {}, .scope = {}});
    }

    bool connect()
    {
        socket.start();
        client->attach(api, FakePartyServer::kUser, socket);
        return clock.advanceUntil([this] { return client->isConnected(); });
    }

    /** Connects and waits for the party's state and the server's time. */
    bool join()
    {
        return connect() && clock.advanceUntil([this] { return !client->state().isNull() && client->serverNow(); });
    }

    ManualLoop clock;
    FakePlaybackServer server{clock.loop};
    FakePartyServer party;
    ApiClient api{clock.loop, server};
    LiveSocket socket{clock.loop, api, server};
    std::unique_ptr<PartyClient> client = std::make_unique<PartyClient>(clock.loop);
};

} // namespace baander::client::test
