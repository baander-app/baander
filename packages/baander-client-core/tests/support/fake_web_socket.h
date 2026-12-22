#pragma once

#include "baander/client/base/json.h"
#include "baander/client/platform/web_socket.h"

#include <deque>
#include <memory>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** Keeps every connection and plays the server's side when the test says so. */
class FakeWebSocket final : public WebSocket
{
public:
    /** One connection, which stays after its handle has gone. */
    struct Connection
    {
        WebSocketRequest request;
        WebSocketHandlers handlers;
        std::vector<Json> sent;
        bool opened = false;
        /** The client destroyed the handle, or the connection ended. */
        bool gone = false;

        // Each handler may destroy the handle, and the client may let go of this connection.
        void open()
        {
            if (gone) return;
            opened = true;
            const auto handler = handlers.opened;
            handler();
        }

        void receive(const Json &message) { receiveText(message.dump()); }
        void receiveText(const std::string &text)
        {
            if (gone) return;
            const auto handler = handlers.received;
            handler(text);
        }

        void close() { end({.failed = false, .reason = {}}); }
        void fail(std::string reason) { end({.failed = true, .reason = std::move(reason)}); }

    private:
        void end(WebSocketEnd how)
        {
            if (std::exchange(gone, true)) return;
            const auto handler = handlers.ended;
            handler(std::move(how));
        }
    };

    std::unique_ptr<WebSocketConnection> open(WebSocketRequest request, WebSocketHandlers handlers) override
    {
        auto connection = std::make_shared<Connection>();
        connection->request = std::move(request);
        connection->handlers = std::move(handlers);
        connections_.push_back(connection);
        return std::make_unique<Handle>(std::move(connection));
    }

    std::size_t count() const { return connections_.size(); }
    Connection &at(std::size_t index) { return *connections_.at(index); }
    Connection &last() { return *connections_.back(); }

private:
    struct Handle final : WebSocketConnection
    {
        explicit Handle(std::shared_ptr<Connection> opened) : connection(std::move(opened)) {}
        ~Handle() override { connection->gone = true; }
        bool send(std::string_view text) override
        {
            if (!connection->opened || connection->gone) return false;
            connection->sent.push_back(Json::parse(text).value_or(Json()));
            return true;
        }

        std::shared_ptr<Connection> connection;
    };

    std::deque<std::shared_ptr<Connection>> connections_;
};

} // namespace baander::client::test
