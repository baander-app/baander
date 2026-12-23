#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/live/live_message.h"
#include "baander/client/live/live_socket.h"

#include <cstdint>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

enum class LiveStatus {
    Off,
    Connecting,
    /** Every change is announced. */
    Current,
    /** Changes may come late: the connection is gone, or the server's publication is behind. */
    Degraded,
};

/** `off`, `connecting`, `current` or `degraded`. */
std::string_view nameOf(LiveStatus status);

struct LiveState
{
    LiveStatus status = LiveStatus::Off;
    bool connected = false;
    /** The server has confirmed what the account may follow, so a screen may read. */
    bool ready = false;
    std::vector<std::string> families;

    friend bool operator==(const LiveState &, const LiveState &) = default;
};

/**
 * Says which data of the signed-in account has changed. It keeps the socket open, subscribes to the
 * server's hints and announces the affected families of data, so a screen reads again only what it
 * shows. Hints carry no data and no ids.
 *
 * After a lost subscription or a change of the account's rights it establishes what the account may
 * follow, from the subscription's answer or from `/api/live/recovery`, before it announces anything.
 * It then names every family, because changes made in between were not announced.
 */
class LiveUpdates
{
public:
    LiveUpdates(Loop &loop, ApiClient &api, LiveSocket &socket);

    /**
     * Follows the account the API client is signed in with. The server refuses an account that has
     * yet to verify its address. Another account needs stop() first.
     */
    void start();
    void stop();

    const LiveState &state() const { return state_; }

    Signal<> stateChanged;
    /** Data of these families may have changed; the families that depend on them are included. */
    Signal<const std::vector<std::string> &> changed;
    /** stop() has ended the session. The socket reports no loss for it. */
    Signal<> stopped;

private:
    static constexpr seconds kFirstRetry{1};

    struct Session
    {
        /** Empty until the subscription answers on the present connection. */
        std::string subscriptionId;
        std::int64_t generation = 0;
        LiveAuthority authority;
        /** Families to announce once the authority is known again. */
        std::vector<std::string> pending;
        bool ready = false;
        bool degraded = false;
        /** The route is closed to the token of an approved device, which learns its authority from a subscription only. */
        bool recoveryRefused = false;
        milliseconds retryDelay = kFirstRetry;
    };

    void subscribe();
    void lost();
    void receive(const Json &json);
    void recover();
    void recovered(const ApiAnswer &answer);
    void subscribeAnew();
    void cancelRecovery();
    void accept(const LiveAuthority &authority);
    /** Emits the state when it has changed, then the affected families. */
    void publish(const std::vector<std::string> &affected = {});

    Loop &loop_;
    ApiClient &api_;
    LiveSocket &socket_;
    Timer deadline_;
    Timer retry_;
    Timer fallback_;
    bool running_ = false;
    Session session_;
    /** The read that is on its way, or 0. */
    ApiClient::RequestId recovery_ = 0;
    LiveState state_;
    /** Ends with the session, unlike the listeners on the socket. */
    Scope sessionScope_;
    Scope scope_;
};

} // namespace baander::client
