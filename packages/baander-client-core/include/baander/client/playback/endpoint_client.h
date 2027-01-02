#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/playback/playback_adapter.h"

#include <cstdint>
#include <functional>
#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What the app says about itself as a place to play. */
struct PlaybackDevice
{
    /** The installation's device ID. */
    std::string id;
    /** What other devices call it. */
    std::string name;
    /** `tv`, `mobile` or `browser`: the kind other devices are shown, and what the server lets a listener override. */
    std::string kind = "tv";
    /** Of `song`, `video`, `volume` and `subtitle-rendering`. */
    std::vector<std::string> capabilities;
    /**
     * A random ID that the app makes at its start and gives to every endpoint. The server takes a
     * registration with the same one as the same player, whose playback goes on after a reconnect.
     * An endpoint that has withdrawn makes another one.
     */
    std::string pageId;
};

/** One registration of an endpoint, as the server answered it. */
struct PlaybackEndpoint
{
    std::string destinationId;
    /** Names this registration. A reconnect gets another one. */
    std::string incarnationId;
    std::int64_t epoch = 0;
    /** Shows the server that a request comes from this registration. */
    std::string capability;
    /** Proves after a crash that this registration's playback was ours; empty without a recovery tab. */
    std::string recoveryCredential;
    std::string recoveryExpiresAt;

    /** False before the first answer. */
    bool isValid() const { return !incarnationId.empty() && !capability.empty(); }
};

/**
 * One account's playback endpoint on an authenticated API client and its live socket. It registers
 * the device and the endpoint whenever the socket opens, runs the commands of the session through the
 * player, acknowledges them, reports what plays, and keeps commands ordered by the session's revision.
 */
class PlaybackEndpointClient
{
public:
    /**
     * Decides whether a prepare may reach the player. It answers with an empty reason to go on, or with
     * one of the server's rejection reasons. A gate that never answers leaves the command pending until
     * the session moves to another revision.
     */
    using PrepareGate = std::function<void(const PlaybackCommand &, std::function<void(std::string_view reason)> answer)>;

    explicit PlaybackEndpointClient(Loop &loop);

    void configure(PlaybackDevice device, std::string endpointId);
    const std::string &endpointId() const { return endpointId_; }
    /** Asks for a recovery credential for this tab with every registration. */
    void setRecoveryTab(std::string tabId) { recoveryTab_ = std::move(tabId); }

    /** Follows the socket and registers whenever it is open, now included. Both have to outlive their time here. */
    void attach(ApiClient &api, LiveSocket &socket);
    /** Stops registering and forgets the session. It uses neither the API client nor the socket, which may be gone. */
    void detach();
    /** The player has to outlive its time here. Without one the endpoint refuses media. */
    void setAdapter(PlaybackAdapter *player) { player_ = player; }
    void setPrepareGate(PrepareGate gate) { gate_ = std::move(gate); }
    /** How often the endpoint reports what it plays, which keeps it present. */
    void setObserveInterval(milliseconds interval);

    void sendRegistration();
    /** A registration has been sent and not answered. */
    bool isRegistrationPending() const { return registrationPending_; }
    /** Keeps a later socket or a refused registration from registering this endpoint again. */
    void stopRegistering();
    /** The connection was stopped, which the socket does not report. */
    void handleSocketClosed();
    /** Takes a snapshot that answered an HTTP request; the socket's own arrive by themselves. */
    void acceptSnapshot(const Json &snapshot);
    void sendObserve();
    /**
     * Reports that this app's players have stopped and it is going away. What they play later is not this
     * registration's, and nothing here silences it. The checkpoint carries
     * `position`, or the session's own one without it. `done` tells whether the server has it. The
     * endpoint may be detached before the answer.
     */
    void close(std::optional<double> position, std::function<void(bool ok)> done);
    /**
     * The same for an app that may come back, whose player keeps what it has. This registration is over at once, and the
     * next one is another page's: the server applies a report that reaches it late to later registrations of its page.
     */
    void withdraw(std::optional<double> position, std::function<void(bool ok)> done);
    /** Registers anew after withdraw(), now or once the socket is open. Until then nothing does. */
    void registerAgain();
    /** Asks the session to stop. Returns the ID of the request, or nothing when it could not be sent. See `controlRefused`. */
    std::string sendControlStop();

    /** The last registration, also after its connection is gone. */
    const PlaybackEndpoint &endpoint() const { return endpoint_; }
    /** The session as the server last described it; null before that. */
    const Json &snapshot() const { return snapshot_; }
    /** -1 without a snapshot. */
    std::int64_t revision() const { return revision_; }
    bool isRegistered() const { return registered_; }
    /** The sentence for a server that does not know this kind of device, until the next connection; otherwise empty. */
    const std::string &kindRefusal() const { return kindRefusal_; }
    /** The session names this endpoint as the one that plays, or in its transfer. */
    bool isNamed() const;
    /** Whether this endpoint registered the incarnation, now or before a reconnect. */
    bool ownsIncarnation(std::string_view incarnationId) const { return incarnations_.contains(incarnationId); }

    Signal<> snapshotChanged;
    Signal<> registered;
    Signal<> socketClosed;
    /** The command's ID and why it was refused. */
    Signal<const std::string &, const std::string &> commandRejected;
    /** The command's ID and the acknowledgement that went out, also for a refusal. */
    Signal<const std::string &, const Json &> commandAcknowledged;
    /** Why the server refused the endpoint, or could not be understood. */
    Signal<const std::string &> failed;
    /** The session did not take the request with this ID, as when it had moved on before the request arrived. */
    Signal<const std::string &> controlRefused;

private:
    using Done = PlaybackAdapter::Done;

    /** One command's effect on the player, which the server may ask about more than once. */
    struct Effect
    {
        std::optional<PlaybackOutcome> outcome;
        /** The deliveries to acknowledge. After a reconnect one is addressed to the successor. */
        std::vector<PlaybackCommand> deliveries;
    };

    void registerDevice();
    void retryRegistration();
    void receive(const Json &message);
    void overloaded(const std::string &requestId);
    void bind(const Json &endpoint);
    void letGoUnlessNamed();
    void dispatchCommands();
    void accept(const PlaybackCommand &command);
    bool isCurrent(const PlaybackCommand &command) const;
    void run(const PlaybackCommand &command, Done done);
    void prepare(const PlaybackCommand &command, Done done);
    void runWithoutMedia(const PlaybackCommand &command, Done done);
    void acknowledge(const std::string &commandId);
    void sendAck(const PlaybackCommand &command, const PlaybackOutcome &outcome);

    Loop &loop_;
    PlaybackDevice device_;
    std::string endpointId_;
    std::string recoveryTab_;
    ApiClient *api_ = nullptr;
    LiveSocket *socket_ = nullptr;
    PlaybackAdapter *player_ = nullptr;
    PrepareGate gate_;

    bool registering_ = false;
    /** The registration of the device that is on its way, or 0. */
    ApiClient::RequestId deviceRequest_ = 0;
    Timer registrationTimer_;
    bool registrationPending_ = false;
    bool registered_ = false;
    std::string kindRefusal_;
    PlaybackEndpoint endpoint_;
    std::set<std::string, std::less<>> incarnations_;

    Json snapshot_;
    std::int64_t revision_ = -1;
    bool named_ = false;
    /**
     * What the player plays can be this session's: the session has named this endpoint as the one that plays, or a `start`
     * has reached the player. On a shared device the player can be at another member's media, also while this endpoint is
     * the target of a transfer.
     */
    bool holdsPlayer_ = false;
    /** The end of this registration has been reported. */
    bool isClosed_ = false;

    milliseconds observeInterval_{10'000};
    Timer observeTimer_;
    Timer signTimer_;
    Timer overloadTimer_;

    /** The revision whose commands run. */
    std::int64_t commandRevision_ = -1;
    std::map<std::string, Effect> effects_;
    /** Ends with that revision, so what its commands still do counts no more. */
    Scope commands_;
    Scope attachment_;
    Scope scope_;
};

} // namespace baander::client
