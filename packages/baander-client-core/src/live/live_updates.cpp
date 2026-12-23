#include "baander/client/live/live_updates.h"

#include "baander/client/api/fetch.h"
#include "baander/client/live/families.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

/** How long an open connection may take to answer the subscription. */
constexpr seconds kReadyDeadline{10};
/** How long a subscription may stay silent; the server sends its health every five seconds. */
constexpr seconds kHealthDeadline{15};
/** How often the authority is read over HTTP while the session is not current. */
constexpr seconds kRegularRead{30};
constexpr seconds kLongestRetry{30};

void append(std::vector<std::string> &to, const std::vector<std::string> &from)
{
    to.insert(to.end(), from.begin(), from.end());
}

} // namespace

std::string_view nameOf(LiveStatus status)
{
    switch (status) {
    case LiveStatus::Off: break;
    case LiveStatus::Connecting: return "connecting";
    case LiveStatus::Current: return "current";
    case LiveStatus::Degraded: return "degraded";
    }
    return "off";
}

LiveUpdates::LiveUpdates(Loop &loop, ApiClient &api, LiveSocket &socket)
    : loop_(loop)
    , api_(api)
    , socket_(socket)
    // An open connection can outlive its subscription in the server's worker; only a new ticket restores it.
    , deadline_(loop, [this] { socket_.reconnectNow(); })
    , retry_(loop, [this] { recover(); })
    , fallback_(loop, [this] {
        if (state_.status == LiveStatus::Current) return;
        session_.degraded = true;
        // The subscription keeps the authority current; what its hints have not named yet is read again.
        if (session_.recoveryRefused && session_.ready && !session_.subscriptionId.empty()) return publish(session_.authority.families);
        recover();
    })
{
    scope_.connect(socket_.connected, [this] { subscribe(); });
    scope_.connect(socket_.disconnected, [this] { lost(); });
    scope_.connect(socket_.failed, [this](const std::string &) {
        if (!socket_.isConnected()) lost();
    });
    scope_.connect(socket_.messageReceived, [this](const Json &message) { receive(message); });
}

void LiveUpdates::start()
{
    if (std::exchange(running_, true)) return;
    session_ = {};
    fallback_.repeat(kRegularRead);
    socket_.start();
    // One that somebody else keeps open announces no connection.
    if (socket_.isConnected()) subscribe();
    else publish();
}

void LiveUpdates::stop()
{
    if (!std::exchange(running_, false)) return;
    sessionScope_.restart();
    cancelRecovery();
    deadline_.stop();
    fallback_.stop();
    socket_.stop();
    // A listener of the state may destroy this.
    auto report = scope_.callback([this] { stopped(); });
    publish();
    report();
}

void LiveUpdates::subscribe()
{
    if (!running_) return;
    cancelRecovery();
    session_.subscriptionId.clear();
    session_.ready = false;
    socket_.send(Json::object({{"type", "live.subscribe"}, {"version", 1}}));
    deadline_.start(kReadyDeadline);
    publish();
}

void LiveUpdates::lost()
{
    if (!running_) return;
    const bool wasSubscribed = !std::exchange(session_.subscriptionId, {}).empty();
    deadline_.stop();
    session_.degraded = true;
    // A failed reconnect changes nothing about an authority that HTTP has established or is reading.
    const bool readOverHttp = session_.ready || recovery_ != 0 || retry_.isActive();
    if (wasSubscribed || !readOverHttp) recover();
    else publish();
}

void LiveUpdates::receive(const Json &json)
{
    if (!running_) return;
    const auto message = parseLiveMessage(json);
    if (!message) return;

    if (message->type == LiveMessageType::Ready) {
        if (!session_.subscriptionId.empty()) return;
        cancelRecovery();
        session_.subscriptionId = message->subscriptionId;
        session_.generation = message->generation;
        deadline_.start(kHealthDeadline);
        return accept(message->authority);
    }
    if (message->subscriptionId != session_.subscriptionId) return;
    if (message->type == LiveMessageType::Reset) {
        if (message->generation <= session_.generation) return;
        session_.generation = message->generation;
        deadline_.start(kHealthDeadline);
        // The reset also names families the account has lost, so their screens read again and are refused.
        append(session_.pending, message->authority.families);
        return recover();
    }
    if (message->generation != session_.generation) return;
    deadline_.start(kHealthDeadline);
    session_.authority.healthy = message->authority.healthy;
    if (!message->authority.healthy) session_.degraded = true;
    if (session_.ready) return publish(message->authority.families);
    append(session_.pending, message->authority.families);
    publish();
}

void LiveUpdates::recover()
{
    cancelRecovery();
    session_.ready = false;
    if (session_.recoveryRefused) return subscribeAnew();
    recovery_ = api_.send(getRequest("/api/live/recovery"), sessionScope_.callback([this](const ApiAnswer &answer) { recovered(answer); }));
    publish();
}

void LiveUpdates::recovered(const ApiAnswer &answer)
{
    recovery_ = 0;
    const auto authority = answer.ok() ? parseLiveRecovery(answer.json()) : std::nullopt;
    if (authority) return accept(*authority);
    session_.degraded = true;
    if (answer.status == 403) {
        session_.recoveryRefused = true;
        return subscribeAnew();
    }
    // Up to twice the delay, so that the clients of a restarted server do not return at once.
    retry_.start(std::min<milliseconds>(kLongestRetry, session_.retryDelay + loop_.randomBelow(session_.retryDelay)));
    session_.retryDelay = std::min<milliseconds>(kLongestRetry, session_.retryDelay * 2);
    publish();
}

void LiveUpdates::subscribeAnew()
{
    session_.degraded = true;
    // Without a connection the socket is getting one already.
    if (socket_.isConnected()) socket_.reconnectNow();
    else publish();
}

void LiveUpdates::cancelRecovery()
{
    api_.cancel(std::exchange(recovery_, 0));
    retry_.stop();
}

void LiveUpdates::accept(const LiveAuthority &authority)
{
    std::vector<std::string> affected = std::exchange(session_.pending, {});
    append(affected, authority.families);
    const LiveAuthority earlier = std::exchange(session_.authority, authority);
    if (!earlier.fingerprint.empty() && earlier.fingerprint != authority.fingerprint) append(affected, earlier.families);
    if (!authority.healthy) session_.degraded = true;
    session_.ready = true;
    session_.retryDelay = kFirstRetry;
    publish(affected);
}

void LiveUpdates::publish(const std::vector<std::string> &affected)
{
    LiveState next;
    if (running_) {
        const bool current = session_.ready && !session_.subscriptionId.empty() && session_.authority.healthy;
        if (current) session_.degraded = false;
        next.status = current ? LiveStatus::Current : session_.degraded ? LiveStatus::Degraded : LiveStatus::Connecting;
        next.connected = socket_.isConnected();
        next.ready = session_.ready;
        next.families = session_.authority.families;
    }
    // A listener of the state may stop this or destroy it.
    auto announce = sessionScope_.callback([this, families = withDependents(affected)] { changed(families); });
    if (next != state_) {
        state_ = std::move(next);
        stateChanged();
    }
    if (!affected.empty()) announce();
}

} // namespace baander::client
