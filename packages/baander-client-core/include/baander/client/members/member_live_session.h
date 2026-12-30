#pragma once

#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/members/member_api.h"
#include "baander/client/members/member_done.h"
#include "baander/client/members/offline_report_queue.h"
#include "baander/client/playback/endpoint_client.h"
#include "baander/client/playback/playback_adapter.h"

#include <cstdint>
#include <functional>
#include <memory>
#include <string>

namespace baander::client {

/**
 * One member's live connection on a shared device, and the device as a place where this member can play.
 * Every member has one while they are signed in, whoever uses the device. A device without capabilities
 * plays nothing: no member can send playback to it, and its connection is open while somebody listens.
 *
 * Releasing the member stops what the session plays here and reports the registration as closed. The
 * device then registers again, so that the member can still send playback to it. That starts as a
 * transfer, which the member who uses the device by then can refuse.
 */
class MemberLiveSession
{
public:
    /** How long the server may take to stop the session before the player is stopped without it. */
    static constexpr seconds kStopAnswer{5};
    /** How long a release waits for a connection that was lost. Whoever uses the device next plays over their own one. */
    static constexpr seconds kConnection{5};
    /** How long the server may take to register the device again before it is asked again. */
    static constexpr seconds kRegistrationAnswer{15};

    MemberLiveSession(Loop &loop, WebSocket &webSocket, std::unique_ptr<MemberApi> api, PlaybackDevice device);

    const Member &member() const { return api_->member(); }
    ApiClient &api() { return api_->client(); }
    LiveSocket &socket() { return socket_; }
    PlaybackEndpointClient &endpoint() { return endpoint_; }
    OfflineReportQueue &reports() { return reports_; }
    /** What changes for the member on the server, while somebody listens. */
    LiveUpdates &updates() { return updates_; }

    /** The player has to outlive its time here. Without one the device refuses media. */
    void setPlayer(PlaybackAdapter *player);
    PlaybackAdapter *player() const { return player_; }

    /** Nothing happens before this. After shutDown() the device registers again. */
    void start();
    /**
     * Whether somebody reads the member's data, also after the next start(). A device that plays goes on
     * listening when nobody does any more: its connection stays open, and the server ends a subscription only
     * with the connection.
     */
    void setListening(bool listening);
    /** The session's playback is on this device, by what the server said last. */
    bool playsHere() const;
    /** Releases the member. `done` follows when the device is registered again, or soon when there is no connection for that. */
    void leave(MemberDone done);
    /** Reports that the app ends or sleeps. `done` follows the answer. */
    void shutDown(std::function<void()> done);
    /** Ends the session at once, because the member is gone. Whoever waits for their release hears when the player is silent. */
    void end();

    Signal<const std::string &> failed;

private:
    enum class Phase {
        Live,
        /** The server was asked to stop the session. */
        Stopping,
        /** The player stops, or the close report is on its way. */
        Closing,
        Registering,
        /** The end is being reported. */
        Ending,
        /** Not started, or ended. */
        Over,
    };

    void endpointRegistered();
    void followStop();
    void release();
    void registerAgain();
    /** Stops the player and then reports the registration as closed, at the session's position unless the player has one. */
    void silenceAndClose(std::function<void()> then);
    void disconnect();
    void finish(const std::optional<Failure> &failure = {});

    Loop &loop_;
    std::unique_ptr<MemberApi> api_;
    LiveSocket socket_;
    PlaybackEndpointClient endpoint_;
    OfflineReportQueue reports_;
    LiveUpdates updates_;
    PlaybackAdapter *player_ = nullptr;
    const bool plays_;

    Phase phase_ = Phase::Over;
    /** The next start waits for the report of the end. */
    bool startsAgain_ = false;
    bool listening_ = false;
    /** Set while somebody may wait for a release or the end. */
    MemberDone done_;
    std::string stopRequest_;
    /** The revision of the command that stops this registration, -1 before it came. */
    std::int64_t stopRevision_ = -1;
    Timer deadline_;
    /** The steps of a release. Another one starts a new life of it. */
    Scope steps_;
    Scope scope_;
};

} // namespace baander::client
