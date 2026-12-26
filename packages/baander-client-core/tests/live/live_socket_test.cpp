#include "baander/client/live/live_socket.h"

#include "support/live_fixture.h"
#include "support/print.h"

#include <doctest/doctest.h>

#include <functional>
#include <memory>
#include <optional>
#include <string>
#include <vector>

using namespace baander::client;
using namespace std::chrono_literals;

namespace {

using Events = std::vector<std::string>;

struct Fixture : test::LiveFixture
{
    Fixture()
    {
        listener.connect(socket->connected, [this] { events.emplace_back("connected"); });
        listener.connect(socket->disconnected, [this] { events.emplace_back("disconnected"); });
        listener.connect(socket->messageReceived, [this](const Json &message) { events.push_back(message.dump()); });
        listener.connect(socket->failed, [this](const std::string &reason) { events.push_back("failed: " + reason); });
    }

    test::FakeWebSocket::Connection &connect()
    {
        socket->start();
        auto &connection = giveTicket();
        connection.open();
        return connection;
    }

    std::unique_ptr<LiveSocket> socket = std::make_unique<LiveSocket>(clock.loop, api, webSocket);
    Events events;
    Scope listener;
};

const std::string kBadTicket = "failed: The server answered with an invalid WebSocket ticket.";

} // namespace

TEST_CASE_FIXTURE(Fixture, "A ticket opens the connection, on which messages go both ways")
{
    CHECK_FALSE(socket->send(Json::object({{"type", "early"}})));
    socket->start();
    socket->start();
    REQUIRE(http.count() == 1);
    CHECK(http.last().request.method == "POST");
    CHECK(http.last().target() == "https://music.baander.app/api/ws/tickets");
    CHECK(http.last().header("Origin") == "https://music.baander.app");
    CHECK(http.last().header("Authorization") == "DPoP access");

    auto &connection = giveTicket();
    CHECK(connection.request.url.text() == "wss://music.baander.app/api/ws?ticket=" + std::string(64, 'a'));
    CHECK(connection.request.origin == "https://music.baander.app");
    CHECK(connection.request.maximumMessage == 16 * 1024 * 1024);
    CHECK_FALSE(socket->isConnected());
    CHECK_FALSE(socket->send(Json::object({{"type", "early"}})));

    connection.open();
    CHECK(socket->isConnected());
    CHECK(socket->send(Json::object({{"type", "watch"}})));
    CHECK(connection.sent == std::vector{Json::object({{"type", "watch"}})});
    connection.receiveText("[1]");
    connection.receiveText("{\"type\":");
    connection.receive(Json::object({{"type", "hello"}}));
    CHECK(events == Events{"connected", R"({"type":"hello"})"});
}

TEST_CASE_FIXTURE(Fixture, "The connection goes to the server's address or to the one that was set")
{
    api.setServer(*Url::parse("http://nas.baander.app:8080/?a=b#c"));
    socket->start();
    auto &plain = giveTicket();
    CHECK(plain.request.url.text() == "ws://nas.baander.app:8080/api/ws?ticket=" + std::string(64, 'a'));
    CHECK(plain.request.origin == "http://nas.baander.app:8080");

    socket->setAddress(Url::parse("ws://sockets.baander.app/live"));
    socket->reconnectNow();
    auto &elsewhere = giveTicket();
    CHECK(elsewhere.request.url.text() == "ws://sockets.baander.app/live?ticket=" + std::string(64, 'a'));
    CHECK(elsewhere.request.origin == "http://nas.baander.app:8080");
}

TEST_CASE_FIXTURE(Fixture, "A refused ticket is asked for again after 1 to 30 seconds")
{
    socket->start();
    int asked = 1;
    for (const seconds delay : {1s, 2s, 4s, 8s, 16s, 30s, 30s}) {
        http.last().answer(503, Json::object({{"error", Json::object({{"message", "No tickets."}})}}));
        clock.advance(delay - 1ms);
        CHECK(ticketsAsked() == asked);
        clock.advance(1ms);
        CHECK(ticketsAsked() == ++asked);
    }
    CHECK(events == Events(7, "failed: No tickets."));

    // An open connection starts the delays again.
    giveTicket().open();
    webSocket.last().close();
    clock.advance(1s);
    CHECK(ticketsAsked() == asked + 1);
}

TEST_CASE_FIXTURE(Fixture, "A ticket that breaks its form opens nothing")
{
    const auto answer = [](std::string ticket, Json expiresAt) {
        return Json::object({{"data", Json::object({{"ticket", std::move(ticket)}, {"expiresAt", std::move(expiresAt)}})}});
    };
    const std::string time = "2026-12-22T21:45:00Z";
    socket->start();
    for (const Json &broken : {answer(std::string(63, 'a'), time), answer(std::string(64, 'A'), time),
                               answer(std::string(64, 'a') + "\n", time), answer(std::string(64, 'a'), nullptr),
                               answer(std::string(64, 'a'), "soon"), Json::object()}) {
        events.clear();
        http.last().answer(201, broken);
        CHECK(events == Events{kBadTicket});
        clock.advance(30s);
    }
    CHECK(webSocket.count() == 0);
}

TEST_CASE_FIXTURE(Fixture, "Without a server the socket says so and tries again")
{
    api.setServer({});
    socket->start();
    CHECK(events.empty());
    clock.settle();
    CHECK(events == Events{"failed: No server is set up."});
    api.setServer(*Url::parse("https://music.baander.app"));
    clock.advance(1s);
    CHECK(ticketsAsked() == 1);
}

TEST_CASE_FIXTURE(Fixture, "A ticket that does not come is asked for again")
{
    socket->start();
    CHECK(http.last().request.inactivityTimeout == 15s);
    http.last().fail(HttpError::TimedOut);
    clock.advance(30s);
    CHECK(ticketsAsked() == 2);
}

TEST_CASE_FIXTURE(Fixture, "A connection that does not open in 15 seconds is given up")
{
    socket->start();
    auto &silent = giveTicket();
    clock.advance(15s - 1ms);
    CHECK_FALSE(silent.gone);
    clock.advance(1ms);
    CHECK(silent.gone);
    CHECK(events == Events{"failed: The server did not open the live connection in time."});
    clock.advance(1s);
    CHECK(ticketsAsked() == 2);

    auto &slow = giveTicket();
    clock.advance(14s);
    slow.open();
    clock.advance(20s);
    CHECK(socket->isConnected());
}

TEST_CASE_FIXTURE(Fixture, "An open connection is pinged every 30 seconds")
{
    auto &connection = connect();
    clock.advance(29s);
    CHECK(connection.sent.empty());
    clock.advance(31s);
    CHECK(connection.sent == std::vector(2, Json::object({{"type", "ping"}})));
    // The pings of a night asleep count as one.
    clock.jump(8h);
    CHECK(connection.sent.size() == 3);

    connection.close();
    clock.advance(1s);
    socket->setKeepalive(5s);
    auto &opening = giveTicket();
    clock.advance(10s);
    CHECK(opening.sent.empty());
    opening.open();
    clock.advance(10s);
    CHECK(opening.sent.size() == 2);
}

TEST_CASE_FIXTURE(Fixture, "Only an open connection can be lost")
{
    socket->start();
    giveTicket().fail("Connection refused");
    CHECK(events == Events{"failed: Connection refused"});

    events.clear();
    clock.advance(1s);
    giveTicket().open();
    webSocket.last().close();
    CHECK_FALSE(socket->isConnected());
    CHECK(events == Events{"connected", "disconnected"});

    events.clear();
    clock.advance(1s);
    giveTicket().open();
    webSocket.last().fail("The remote host closed the connection");
    CHECK(events == Events{"connected", "failed: The remote host closed the connection", "disconnected"});
}

TEST_CASE_FIXTURE(Fixture, "Reconnecting reports the loss and asks for a new ticket at once")
{
    socket->reconnectNow();
    CHECK(http.count() == 0);

    auto &first = connect();
    socket->reconnectNow();
    CHECK(events == Events{"connected", "disconnected"});
    CHECK(first.gone);
    CHECK(ticketsAsked() == 2);
    // While a ticket is on its way there is nothing to replace.
    socket->reconnectNow();
    CHECK(ticketsAsked() == 2);

    auto &opening = giveTicket();
    socket->reconnectNow();
    CHECK(opening.gone);
    CHECK(ticketsAsked() == 3);

    http.last().answer(503);
    socket->reconnectNow();
    CHECK(ticketsAsked() == 4);
    giveTicket().open();
    // The retry that the refused ticket had planned is off.
    clock.advance(20s);
    CHECK(ticketsAsked() == 4);
    CHECK(events.back() == "connected");
}

TEST_CASE_FIXTURE(Fixture, "Another connection of the device asks for a new ticket at once")
{
    SUBCASE("while the socket waits to try again")
    {
        socket->start();
        for (int refused = 0; refused < 6; ++refused) {
            http.last().fail(HttpError::Unreachable);
            clock.advance(30s);
        }
        http.last().fail(HttpError::Unreachable);
    }
    SUBCASE("while a ticket is on its way") { socket->start(); }
    const std::size_t before = http.count();
    socket->networkChanged();
    CHECK(http.count() == before + 1);
    // The delays begin anew.
    http.last().fail(HttpError::Unreachable);
    clock.advance(1s);
    CHECK(http.count() == before + 2);
    socket->stop();
    socket->networkChanged();
    CHECK(http.count() == before + 2);
}

TEST_CASE_FIXTURE(Fixture, "Stopping is silent and final")
{
    auto &connection = connect();
    events.clear();
    socket->stop();
    CHECK(connection.gone);
    CHECK_FALSE(socket->isConnected());
    connection.receive(Json::object({{"type", "late"}}));
    clock.advance(60s);
    CHECK(ticketsAsked() == 1);

    // The ticket of a stopped socket opens nothing, also when it has started again.
    socket->start();
    auto &stale = http.last();
    socket->stop();
    socket->start();
    stale.answer(201, ticketAnswer());
    CHECK(webSocket.count() == 1);
    giveTicket();
    CHECK(webSocket.count() == 2);

    webSocket.last().fail("broken");
    socket->stop();
    clock.advance(60s);
    CHECK(ticketsAsked() == 3);
    CHECK(events == Events{"failed: broken"});
}

TEST_CASE_FIXTURE(Fixture, "A listener may stop, reconnect or destroy the socket")
{
    Scope other;
    SUBCASE("stop at a failure")
    {
        auto &connection = connect();
        other.connect(socket->failed, [this](const std::string &) { socket->stop(); });
        connection.fail("broken");
        CHECK(events == Events{"connected", "failed: broken"});
        clock.advance(60s);
        CHECK(ticketsAsked() == 1);
    }
    SUBCASE("reconnect at a failure")
    {
        auto &connection = connect();
        other.connect(socket->failed, [this](const std::string &) { socket->reconnectNow(); });
        connection.fail("broken");
        CHECK(events == Events{"connected", "failed: broken", "disconnected"});
        CHECK(ticketsAsked() == 2);
        clock.advance(20s);
        CHECK(ticketsAsked() == 2);
    }
    SUBCASE("reconnect at a loss")
    {
        auto &connection = connect();
        other.connect(socket->disconnected, [this] { socket->reconnectNow(); });
        connection.close();
        CHECK(ticketsAsked() == 2);
        clock.advance(20s);
        CHECK(ticketsAsked() == 2);
    }
    SUBCASE("stop while reconnecting")
    {
        connect();
        other.connect(socket->disconnected, [this] { socket->stop(); });
        socket->reconnectNow();
        clock.advance(60s);
        CHECK(ticketsAsked() == 1);
    }
    SUBCASE("destroy at a failure")
    {
        auto &connection = connect();
        other.connect(socket->failed, [this](const std::string &) { socket.reset(); });
        connection.fail("broken");
        CHECK(events == Events{"connected", "failed: broken"});
    }
    SUBCASE("destroy at a loss")
    {
        connect();
        other.connect(socket->disconnected, [this] { socket.reset(); });
        socket->reconnectNow();
        CHECK(ticketsAsked() == 1);
    }
    SUBCASE("destroy at a message")
    {
        auto &connection = connect();
        other.connect(socket->messageReceived, [this](const Json &) { socket.reset(); });
        connection.receive(Json::object());
        CHECK(connection.gone);
    }
    SUBCASE("destroy with a ticket on its way")
    {
        socket->start();
        socket.reset();
        http.last().answer(201, ticketAnswer());
        CHECK(webSocket.count() == 0);
    }
}
