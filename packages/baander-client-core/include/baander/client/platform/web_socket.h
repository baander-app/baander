#pragma once

#include "baander/client/base/url.h"

#include <cstddef>
#include <functional>
#include <memory>
#include <string>
#include <string_view>

namespace baander::client {

struct WebSocketRequest
{
    /** A `ws` or `wss` address. */
    Url url;
    /** The `Origin` header of the handshake. */
    std::string origin;
    /** Fails the connection when one message has more bytes than this; 0 for no limit. */
    std::size_t maximumMessage = 0;
};

/** How a connection ended. */
struct WebSocketEnd
{
    /** False when the server closed it. True when it never opened, broke or went over its limit. */
    bool failed = false;
    /** The system's words for a failure, or the server's for closing it. */
    std::string reason;
};

struct WebSocketHandlers
{
    /** Once, when the server has accepted the handshake, before any message. */
    std::function<void()> opened;
    /** One whole text message in UTF-8. The text is valid during the call. A binary message is dropped. */
    std::function<void(std::string_view text)> received;
    /** The last call, without a call of `opened` before it when the connection never opened. */
    std::function<void(WebSocketEnd)> ended;
};

/**
 * One connection, open or on its way. Destroying it closes the connection without waiting for the
 * server, and no handler runs after that.
 */
class WebSocketConnection
{
public:
    virtual ~WebSocketConnection() = default;

    /** Sends one text message. False when the connection is not open or did not take the whole text. */
    virtual bool send(std::string_view text) = 0;
};

/**
 * The app's WebSocket client. Handlers run on the loop's thread and never inside open() or send(). A
 * handler may destroy its own connection.
 */
class WebSocket
{
public:
    virtual ~WebSocket() = default;

    virtual std::unique_ptr<WebSocketConnection> open(WebSocketRequest request, WebSocketHandlers handlers) = 0;
};

} // namespace baander::client
