#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/party/party_clock.h"

#include <functional>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * One account's part in a party, over its API client and live socket. The server holds the party's
 * timeline; this client keeps the newest state of the party the account takes part in and sends what
 * the listener and this device have to say to it.
 *
 * Pushes can be missed while the socket is down. Each time it opens, the client reads which party
 * the account is in and that party's state, and enters the party's room without naming this device:
 * naming one makes it the device that plays for the member, which only playHere() asks for.
 *
 * A listener may call this client or destroy it.
 */
class PartyClient
{
public:
    /** Gets the failure, or nothing after a success. */
    using Done = std::function<void(const std::optional<Failure> &failure)>;

    explicit PartyClient(Loop &loop);

    /**
     * Follows the parties of the account with this public user ID. The same ones again change nothing.
     * The API client and the socket have to outlive their time here, which detach() ends.
     */
    void attach(ApiClient &api, const std::string &user, LiveSocket &socket);
    /** Follows no party. It uses neither the API client nor the socket, which may be gone. */
    void detach();
    /** The account's live session ended without the socket reporting it. */
    void handleSessionEnded();

    bool isConnected() const { return connected_; }
    /** The party the account takes part in; empty for none. */
    const std::string &sessionId() const { return sessionId_; }
    /** That party as `GET /api/party/sessions/{publicId}` describes it, kept current; null until it is read. */
    const Json &state() const { return state_; }
    /** The account's own entry in the party's members. */
    const Json &ownMember() const;
    /** The member may play, pause, seek and skip for everybody. */
    bool hasControl() const;
    std::optional<WallTime> serverNow() const { return clock_.serverNow(); }

    /** Follows the party the account has just joined or started. */
    void follow(const std::string &session);
    /** Makes this device the one that plays for the member. False when nothing was sent. */
    bool playHere(const std::string &device);
    /**
     * Without a connection the party is left here at once and on the server with the next connection.
     * `done` is not called when the account goes first.
     */
    void leave(Done done);

    // Each is false when nothing was sent. The server answers with a new state or with refused().
    /** `play`, `pause`, `skip`, or `seek` to a position in seconds. */
    bool command(std::string_view action, std::optional<double> position = {});
    /**
     * Without a connection, the last step out or back goes to the server with the next one, unless
     * another device plays for the member by then.
     */
    bool stepOut();
    bool returnToParty();
    /** What this device plays of the party, as the `party.report` message has it. */
    bool report(Json report);

    /**
     * Adds songs or videos (`kind`) to the end of the party's queue, one after the other. `done` is not
     * called when the account leaves the party first.
     */
    void addToQueue(const std::string &kind, std::vector<std::string> ids, Done done);

    /** The connection, the followed party or its state changed. */
    Signal<> changed;
    /** What the server tells this account about a party (session, notice), such as `removed`, `party_ended` or `join_request`. */
    Signal<const std::string &, const std::string &> noticeReceived;
    /** Somebody joined or left the followed party (user, `join` or `leave`, reason). */
    Signal<const std::string &, const std::string &, const std::string &> memberEvent;
    /** A request on the socket was turned down by a party rule, or the server was too busy for it (reason, its sentence). */
    Signal<const std::string &, const std::string &> refused;

private:
    /** Forgets the account and its party. False when there was no account. */
    bool forget();
    void opened();
    void closed();
    void read();
    void listed(const ApiAnswer &answer);
    void readState();
    void readFailed();
    /** Drops the reads and retries on their way. */
    void stopReading();
    void setFollowed(std::string session);
    void applyState(const Json &state);
    void enterRoom();
    bool join(Json message = Json::object());
    void receive(const Json &message);
    void receiveNotice(const std::string &session, const std::string &notice);
    void addNext(const std::string &kind, std::vector<std::string> ids, Done done);
    bool send(std::string_view type, Json message = Json::object());
    /** With an id, by which the server knows a request that it gets twice. */
    bool request(std::string_view type, Json message = Json::object());
    bool step(std::string_view type);
    /** The server had no time for the request with this id. */
    void overloaded(const std::string &requestId);
    void forgetRequest();
    void forgetUnanswered();

    Loop &loop_;
    ApiClient *api_ = nullptr;
    LiveSocket *socket_ = nullptr;
    std::string user_;
    PartyClock clock_;
    Timer retryTimer_;
    milliseconds retryDelay_{0};
    bool connected_ = false;
    std::string sessionId_;
    Json state_;
    /** The party whose room the open socket has entered. */
    std::string room_;
    /** The party that was left without a connection. */
    std::string leaveOnceConnected_;
    /** A step out or back that was asked for without a connection, for the device that played then. */
    struct Step
    {
        std::string_view type;
        Json device;
    };
    std::optional<Step> stepOnceConnected_;
    struct Request
    {
        Json message;
        int repeats = 0;
    };
    Request join_;
    Timer joinTimer_;
    /** The latest request with an id that the server has not answered. */
    std::optional<Request> unanswered_;
    /** The ids of the unanswered ones before it. */
    std::vector<std::string> superseded_;
    Timer repeatTimer_;
    /** One reading of the party. */
    Scope reading_;
    /** The time of one account. */
    Scope attachment_;
    Scope scope_;
};

} // namespace baander::client
