#include "baander/client/live/live_socket.h"

#include "baander/client/api/failure.h"
#include "baander/client/live/live_message.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kMaximumMessage = 16 * 1024 * 1024;
/** How long a server may take to open a connection. */
constexpr seconds kOpenDeadline{15};

Url endpointOf(const Url &server)
{
    return server.withScheme(server.scheme() == "https" ? "wss" : "ws").withPath("/api/ws").withoutQueryAndFragment();
}

} // namespace

LiveSocket::LiveSocket(Loop &loop, ApiClient &api, WebSocket &webSocket)
    : loop_(loop)
    , api_(api)
    , webSocket_(webSocket)
    , reconnect_(loop, [this] { requestTicket(); })
    , deadline_(loop, [this] { ended({.failed = true, .reason = "The server did not open the live connection in time."}); })
    , keepalive_(loop, [this] { send(Json::object({{"type", "ping"}})); })
{
}

void LiveSocket::setReconnectDelays(milliseconds first, milliseconds longest)
{
    firstDelay_ = first;
    longestDelay_ = longest;
    nextDelay_ = first;
}

void LiveSocket::start()
{
    if (phase_ != Phase::Stopped) return;
    nextDelay_ = firstDelay_;
    requestTicket();
}

void LiveSocket::stop()
{
    drop();
    phase_ = Phase::Stopped;
}

void LiveSocket::reconnectNow()
{
    if (phase_ == Phase::Stopped || phase_ == Phase::Ticket) return;
    const bool wasOpen = isConnected();
    drop();
    phase_ = Phase::Waiting;
    // A listener may stop this, reconnect it or destroy it.
    auto reconnect = attempt_.callback([this] { requestTicket(); });
    if (wasOpen) disconnected();
    reconnect();
}

void LiveSocket::networkChanged()
{
    nextDelay_ = firstDelay_;
    if (phase_ != Phase::Ticket) return reconnectNow();
    drop();
    requestTicket();
}

bool LiveSocket::send(const Json &message)
{
    return isConnected() && connection_->send(message.dump());
}

void LiveSocket::requestTicket()
{
    phase_ = Phase::Ticket;
    ApiRequest request = jsonRequest("POST", "/api/ws/tickets", Json::object());
    request.headers = {{"Origin", api_.server().origin()}};
    request.inactivityTimeout = kOpenDeadline;
    // The API client may go before this object or after it.
    api_.send(std::move(request), attempt_.callback([this](const ApiAnswer &answer) {
        std::string message = "The server answered with an invalid WebSocket ticket.";
        if (answer.ok()) {
            const Json &data = answer.json()["data"];
            const std::string ticket = data["ticket"].string();
            if (isHexId(ticket, 64) && parseIsoTime(data["expiresAt"].string())) return open(ticket);
        } else {
            message = failureOf(answer, loop_.wallNow()).message;
        }
        retryLater();
        failed(message);
    }));
}

void LiveSocket::open(std::string_view ticket)
{
    phase_ = Phase::Opening;
    WebSocketRequest request;
    request.url = address_.value_or(endpointOf(api_.server())).withQuery({{"ticket", ticket}});
    request.origin = api_.server().origin();
    request.maximumMessage = kMaximumMessage;
    // The connection belongs to this object, so no handler outlives it.
    connection_ = webSocket_.open(std::move(request), {
        .opened = [this] { opened(); },
        .received = [this](std::string_view text) { received(text); },
        .ended = [this](const WebSocketEnd &end) { ended(end); },
    });
    deadline_.start(kOpenDeadline);
}

void LiveSocket::opened()
{
    phase_ = Phase::Open;
    nextDelay_ = firstDelay_;
    deadline_.stop();
    keepalive_.repeat(keepaliveInterval_);
    connected();
}

void LiveSocket::received(std::string_view text)
{
    const auto message = Json::parse(text);
    if (message && message->isObject()) messageReceived(*message);
}

void LiveSocket::ended(const WebSocketEnd &end)
{
    // A listener of the failure may stop this, reconnect it or destroy it.
    auto finish = attempt_.callback([this] {
        const bool wasOpen = isConnected();
        drop();
        retryLater();
        if (wasOpen) disconnected();
    });
    if (end.failed) failed(end.reason);
    finish();
}

void LiveSocket::retryLater()
{
    phase_ = Phase::Waiting;
    reconnect_.start(nextDelay_);
    nextDelay_ = std::min(longestDelay_, nextDelay_ * 2);
}

void LiveSocket::drop()
{
    attempt_.restart();
    reconnect_.stop();
    deadline_.stop();
    keepalive_.stop();
    connection_.reset();
}

} // namespace baander::client
