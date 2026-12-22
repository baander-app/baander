#pragma once

#include "baander/client/platform/web_socket.h"

namespace baander::core {

/** Opens the client core's connections as QWebSockets on the event loop of the calling thread. */
class QtWebSocket final : public client::WebSocket
{
public:
    std::unique_ptr<client::WebSocketConnection> open(client::WebSocketRequest request, client::WebSocketHandlers handlers) override;
};

} // namespace baander::core
