#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/base/url.h"
#include "baander/client/platform/web_socket.h"

#include <memory>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * One member's connection for live messages. It asks for a single-use ticket with the member's API
 * client, connects with it, and tries again with a growing delay when it gets no ticket, no
 * connection, or loses the one it had. Several objects may share it: they listen to its signals and
 * send their own messages.
 */
class LiveSocket
{
public:
    LiveSocket(Loop &loop, ApiClient &api, WebSocket &webSocket);

    /** Connects to this address instead of the server's. */
    void setAddress(std::optional<Url> address) { address_ = std::move(address); }
    /** The delay doubles from the first to the longest, and starts again when a connection has opened. */
    void setReconnectDelays(milliseconds first, milliseconds longest);
    /** How often a connection that opens from now on is pinged. */
    void setKeepalive(milliseconds interval) { keepaliveInterval_ = interval; }

    void start();
    /** Closes the connection without emitting `disconnected`. */
    void stop();
    /**
     * Replaces the connection with one on a new ticket, after `disconnected` when it was open. Does
     * nothing when stopped, or while a ticket is on its way.
     */
    void reconnectNow();
    /**
     * The device has another connection, over which this one begins anew at once. That holds for a ticket on its way
     * too, whose answer may never come.
     */
    void networkChanged();

    bool isConnected() const { return phase_ == Phase::Open; }
    /** False when the message did not go out. */
    bool send(const Json &message);

    Signal<> connected;
    /** An open connection is gone. */
    Signal<> disconnected;
    Signal<const Json &> messageReceived;
    /** Why there was no ticket or no connection. For an open one that broke, `disconnected` follows. */
    Signal<const std::string &> failed;

private:
    enum class Phase { Stopped, Ticket, Opening, Open, Waiting };

    void requestTicket();
    void open(std::string_view ticket);
    void opened();
    void received(std::string_view text);
    void ended(const WebSocketEnd &end);
    void retryLater();
    /** Ends the present attempt or connection: its answers and events are of the past. */
    void drop();

    Loop &loop_;
    ApiClient &api_;
    WebSocket &webSocket_;
    std::optional<Url> address_;
    milliseconds firstDelay_ = seconds(1);
    milliseconds longestDelay_ = seconds(30);
    milliseconds nextDelay_ = firstDelay_;
    milliseconds keepaliveInterval_ = seconds(30);
    Phase phase_ = Phase::Stopped;
    std::unique_ptr<WebSocketConnection> connection_;
    Timer reconnect_;
    Timer deadline_;
    Timer keepalive_;
    Scope attempt_;
};

} // namespace baander::client
