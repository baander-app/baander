#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/text.h"
#include "baander/client/base/time.h"
#include "baander/client/platform/http.h"
#include "baander/client/platform/web_socket.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <deque>
#include <functional>
#include <list>
#include <map>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client::test {

/**
 * One account's playback session as the server coordinates it: registration, retained and executed
 * controls, the prepare, quiesce and start steps of a transfer, reports, override and recovery. It
 * stands in for the network of every client that is given it, and answers in later turns of the loop.
 * addDevice() puts another destination beside the clients under test.
 */
class FakePlaybackServer final : public Http, public WebSocket
{
public:
    struct Endpoint
    {
        std::string destinationId;
        std::string endpointId;
        std::string pageId;
        std::string name;
        std::string kind;
        Json capabilities = Json::array();
        std::string incarnationId;
        std::string capability;
        std::string recoveryCredential;
        int epoch = 1;
        std::string observed = "stopped";
        double position = 0;
        std::optional<double> volume;
        bool available = true;
        /** A simulated device; it answers its commands by itself unless `silent`. */
        bool simulated = false;
        bool silent = false;
    };

    struct Request
    {
        std::string path;
        Json body;
        std::string capability;
        std::string method;
    };

    struct Reply
    {
        int status = 200;
        Json body;
        milliseconds delay{0};
        /** Anything but None breaks the answer off after its status, or before it when that is 0. */
        HttpError error = HttpError::None;
    };

    explicit FakePlaybackServer(Loop &loop) : loop_(loop) {}

    // The session.
    Json media;
    Json queue = Json::array();
    int index = 0;
    double position = 0;
    /** Left out of the snapshots while there is none, as by a server that has no rate for the media. */
    std::optional<double> rate;
    std::string desired = "stopped";
    std::string observed = "stopped";
    std::string active;
    int revision = 0;
    Json transfer;
    std::vector<Json> commands;
    std::list<Endpoint> endpoints;
    /** By device id; a device keeps the name of its first registration. */
    std::map<std::string, std::string> deviceNames;
    /** What the next registrations get instead: a text refuses one, and an empty one leaves it without an answer. */
    std::deque<std::string> refusals;
    /** Tells the accounts apart when a test has several. */
    std::string ticket = std::string(64, 'a');

    /** What the clients asked over HTTP and what they said on the socket, in order. */
    std::vector<Request> requests;
    std::vector<Json> messages;
    /** The commands sent, the outcomes, registrations and recoveries, in order. */
    std::vector<std::string> log;
    /** A control over the socket stays without an answer. */
    bool ignoresControls = false;
    /** Answers a request instead of the session. */
    std::function<std::optional<Reply>(const Request &)> intercept;
    /** Answers what the session has no part in. */
    std::function<std::optional<Reply>(const Request &)> other = [](const Request &) { return std::nullopt; };
    /** Gets each message of a client too, with a function that answers on its socket. */
    std::function<void(const Json &message, const std::function<void(const Json &)> &reply)> heard;
    /** Holds the answers to controls back, so that the snapshots they cause arrive first. */
    milliseconds controlDelay{0};
    /** How long a change takes to reach the clients' sockets. The server's relay looks for changes once in a second. */
    milliseconds relayDelay{0};
    /** How long the report of a device that goes takes to reach the server. */
    milliseconds reportDelay{0};
    /** Another device takes its time to stop, so no start follows a `prepare`. */
    bool holdsStart = false;

    static Json song(std::string_view id) { return Json::object({{"kind", "song"}, {"publicId", id}}); }

    static Reply refusal(int status, std::string_view message)
    {
        return {.status = status, .body = Json::object({{"error", Json::object({{"message", message}})}})};
    }

    Endpoint &addDevice(std::string name, std::string kind = "browser")
    {
        Endpoint device;
        device.destinationId = device.endpointId = newId("device");
        device.name = std::move(name);
        device.kind = std::move(kind);
        device.capabilities = Json::array({"song", "video", "volume"});
        device.incarnationId = newId("incarnation");
        device.simulated = true;
        endpoints.push_back(std::move(device));
        push();
        return endpoints.back();
    }

    Endpoint &device(std::string_view name)
    {
        const auto found = std::ranges::find_if(endpoints, [name](const Endpoint &endpoint) { return endpoint.name == name && endpoint.simulated; });
        REQUIRE(found != endpoints.end());
        return *found;
    }

    /** The registration of the first client under test that is there. */
    Endpoint *client()
    {
        const auto found = std::ranges::find_if(endpoints, [](const Endpoint &endpoint) { return !endpoint.simulated && endpoint.available; });
        return found == endpoints.end() ? nullptr : &*found;
    }

    bool clientIsActive() { return client() != nullptr && active == client()->incarnationId; }

    /** The named device plays these songs. */
    void playOn(std::string_view name, const std::vector<std::string> &songs, int at, double seconds, std::string state = "playing")
    {
        media = song(songs.at(static_cast<std::size_t>(at)));
        queue = Json::array();
        for (const std::string &id : songs) queue.append(id);
        index = at;
        position = seconds;
        desired = observed = state;
        active = device(name).incarnationId;
        device(name).observed = std::move(state);
        device(name).position = seconds;
        ++revision;
        push();
    }

    /** The registration of a device lapsed or came back. A transfer that waits for its source fails with the lapse. */
    void setAvailable(std::string_view name, bool available)
    {
        device(name).available = available;
        if (!available && transfer["state"].string() == "quiescing" && transfer["sourceIncarnationId"].string() == device(name).incarnationId) {
            setTransferResult("failed");
            transfer = {};
            commands.clear();
            ++revision;
        }
        push();
    }

    /**
     * Another device moves the session to the client, or from it. A `title`, with `media` and what a load has
     * besides, is what the target starts then; the session holds it once the target has started it.
     */
    void beginTransfer(const std::string &target, std::string requestId = {}, const Json &title = {})
    {
        if (requestId.empty()) requestId = newId("request");
        title_ = {};
        if (title["media"].isObject()) {
            title_ = Json::object({
                {"media", title["media"]},
                {"queue", title["queue"].isArray() ? title["queue"] : queue},
                {"currentTrackIndex", title["currentTrackIndex"].integer(title["queue"].isArray() ? 0 : index)},
                {"position", title["position"].number()},
                {"desiredState", title["desiredState"].string("playing")},
            });
            if (isSpoken(title["media"])) title_.set("rate", title["rate"].number(1));
        }
        transfer = Json::object({
            {"attemptId", newId("attempt")},
            {"state", "preparing"},
            {"sourceIncarnationId", orNull(active == target ? std::string() : active)},
            {"targetIncarnationId", target},
            {"position", title_.empty() ? Json(position) : title_["position"]},
            {"desiredState", !title_.empty() ? title_["desiredState"].string() : desired == "stopped" ? "paused" : desired},
        });
        transferRequest_ = requestId;
        transferResults_[requestId] = Json::object({{"requestId", requestId}, {"state", "preparing"}});
        ++revision;
        order(target, "prepare", transfer["attemptId"].string(), requestId, title_);
        push();
    }

    /** Another device loads a title on the one that plays. */
    void load(Json title) { carryOut(title.set("action", "load"), newId("request")); }

    /** Another device stops the session. */
    void orderStop()
    {
        ++revision;
        desired = "stopped";
        order(active, "stop", newId("attempt"), newId("request"));
        push();
    }

    void makeUncertain()
    {
        transfer.set("state", "uncertain");
        setTransferResult("uncertain");
        commands.clear();
        ++revision;
        push();
    }

    /** Answers the oldest command of a device that does not answer by itself. */
    void answerFor(std::string_view name, bool ok = true, const std::string &reason = {})
    {
        const std::string incarnation = device(name).incarnationId;
        const auto found = std::ranges::find_if(commands, [&](const Json &command) { return command["incarnationId"].string() == incarnation; });
        REQUIRE(found != commands.end());
        answerAs(incarnation, *found, ok, reason);
    }

    bool hasCommandFor(std::string_view name, std::string_view type)
    {
        const std::string incarnation = device(name).incarnationId;
        return std::ranges::any_of(commands, [&](const Json &command) {
            return command["incarnationId"].string() == incarnation && command["type"].string() == type;
        });
    }

    std::vector<Json> bodies(std::string_view path) const
    {
        std::vector<Json> result;
        for (const Request &request : requests) {
            if (request.path == path) result.push_back(request.body);
        }
        return result;
    }

    /** The messages of this type that came on the socket. */
    std::vector<Json> said(std::string_view type) const
    {
        std::vector<Json> result;
        std::ranges::copy_if(messages, std::back_inserter(result), [type](const Json &message) { return message["type"].string() == type; });
        return result;
    }

    /** The controls asked for, each once: a request is repeated until its outcome is known. */
    std::vector<std::string> actions() const
    {
        std::vector<std::string> result;
        std::vector<std::string> seen;
        for (const Json &body : bodies("/api/session/control")) {
            const std::string id = body["requestId"].string();
            if (std::ranges::contains(seen, id)) continue;
            seen.push_back(id);
            result.push_back(body["action"].string());
        }
        return result;
    }

    void dropSockets()
    {
        for (const auto &socket : std::vector(sockets_)) {
            whileOpen(socket, [socket] {
                const auto ended = socket->handlers.ended;
                ended({.failed = false, .reason = {}});
            });
        }
    }

    /** The clients' processes have died: their presence lapses and nobody reported anything. */
    void lapseClients()
    {
        for (Endpoint &endpoint : endpoints) endpoint.available = endpoint.available && endpoint.simulated;
    }

    /** The server lets go of a runner that has gone and had confirmed its pause, as soon as it tells another device of the session. */
    void releaseGoneRunner()
    {
        REQUIRE_FALSE(byIncarnation(active)->available);
        release(position);
        push();
    }

    void broadcast(const Json &message)
    {
        for (const auto &socket : sockets_) sendTo(socket, message);
    }

    /** Tells every client what the session is now. */
    void push()
    {
        const auto relay = [this] {
            for (const auto &socket : sockets_) {
                if (!socket->incarnation.empty()) sendTo(socket, snapshotMessage(snapshot(socket->incarnation)));
            }
        };
        if (relayDelay > milliseconds(0)) loop_.startTimer(loop_.now() + relayDelay, relay);
        else relay();
        loop_.post([this] {
            for (const Json &command : std::vector(commands)) {
                const std::string incarnation = command["incarnationId"].string();
                const Endpoint *endpoint = byIncarnation(incarnation);
                if (endpoint != nullptr && endpoint->simulated && !endpoint->silent) return answerAs(incarnation, command, true, {});
            }
        });
    }

    std::unique_ptr<HttpCall> start(HttpRequest request, HttpHandlers handlers) override
    {
        auto call = std::make_unique<Call>();
        const bool isLate = reportDelay > milliseconds(0) && request.url.path() == "/api/session/close";
        auto arrive = [this, life = std::weak_ptr(call->life), request = std::move(request), handlers = std::move(handlers)] {
            const Reply reply = answer(request);
            auto deliver = [life, reply, handlers] {
                if (!life.expired() && reply.status != 0) handlers.head({.status = reply.status, .headers = {}});
                if (life.expired()) return;
                handlers.done({.error = reply.error, .detail = {}, .body = reply.body.isNull() ? std::string() : reply.body.dump()});
            };
            if (reply.delay > milliseconds(0)) loop_.startTimer(loop_.now() + reply.delay, std::move(deliver));
            else deliver();
        };
        if (isLate) loop_.startTimer(loop_.now() + reportDelay, std::move(arrive));
        else loop_.post(std::move(arrive));
        return call;
    }

    std::unique_ptr<WebSocketConnection> open(WebSocketRequest, WebSocketHandlers handlers) override
    {
        auto socket = std::make_shared<Socket>();
        socket->handlers = std::move(handlers);
        sockets_.push_back(socket);
        whileOpen(socket, [socket] {
            socket->opened = true;
            const auto opened = socket->handlers.opened;
            opened();
        });
        return std::make_unique<Connection>(*this, std::move(socket));
    }

private:
    struct Call final : HttpCall
    {
        void receive(HttpBody) override {}
        std::shared_ptr<bool> life = std::make_shared<bool>();
    };

    struct Socket
    {
        WebSocketHandlers handlers;
        bool opened = false;
        /** The registration it speaks for. */
        std::string incarnation;
    };
    using SocketPtr = std::shared_ptr<Socket>;

    struct Connection final : WebSocketConnection
    {
        Connection(FakePlaybackServer &to, SocketPtr opened) : server(to), socket(std::move(opened)) {}
        ~Connection() override { std::erase(server.sockets_, socket); }
        bool send(std::string_view text) override
        {
            if (!socket->opened) return false;
            server.whileOpen(socket, [to = &server, from = socket, message = Json::parse(text).value_or(Json())] { to->receive(from, message); });
            return true;
        }

        FakePlaybackServer &server;
        SocketPtr socket;
    };

    static Json orNull(const std::string &text) { return text.empty() ? Json() : Json(text); }
    static Json snapshotMessage(Json data) { return Json::object({{"type", "session.snapshot"}, {"data", std::move(data)}}); }

    std::string newId(std::string_view kind) { return std::string(kind) + '-' + std::to_string(++ids_); }

    void whileOpen(const SocketPtr &socket, std::function<void()> task)
    {
        loop_.post([this, socket, task = std::move(task)] {
            if (std::ranges::contains(sockets_, socket)) task();
        });
    }

    void sendTo(const SocketPtr &socket, const Json &message)
    {
        whileOpen(socket, [socket, text = message.dump()] {
            const auto received = socket->handlers.received;
            received(text);
        });
    }

    Endpoint *byIncarnation(std::string_view incarnation)
    {
        const auto found = std::ranges::find(endpoints, incarnation, &Endpoint::incarnationId);
        return found == endpoints.end() ? nullptr : &*found;
    }

    Json snapshot(std::string_view forIncarnation = {}) const
    {
        Json destinations = Json::array();
        for (const Endpoint &endpoint : endpoints) {
            destinations.append(Json::object({
                {"destinationId", endpoint.destinationId},
                {"name", endpoint.name},
                {"kind", endpoint.kind},
                {"capabilities", endpoint.capabilities},
                {"incarnationId", endpoint.incarnationId},
                {"epoch", endpoint.epoch},
                {"observedState", endpoint.observed},
                {"position", endpoint.position},
                {"observedVolume", endpoint.volume},
                {"available", endpoint.available},
            }));
        }
        Json own = Json::array();
        for (const Json &command : commands) {
            if (!forIncarnation.empty() && command["incarnationId"].string() == forIncarnation) own.append(command);
        }
        Json state = Json::object({
            {"schemaVersion", 1},
            {"publicId", "session"},
            {"revision", revision},
            {"media", media},
            {"queue", queue},
            {"currentTrackIndex", index},
            {"position", position},
            {"desiredState", desired},
            {"observedState", observed},
            {"activeIncarnationId", orNull(active)},
            {"transfer", transfer},
            {"destinations", std::move(destinations)},
            {"commands", std::move(own)},
        });
        return state.setPresent("rate", rate);
    }

    void order(const std::string &incarnation, const std::string &type, const std::string &attempt, const std::string &request,
               const Json &extra = {})
    {
        Json payload = Json::object({
            {"media", media}, {"queue", queue}, {"currentTrackIndex", index}, {"position", position}, {"desiredState", desired}});
        payload.setPresent("rate", rate);
        for (const auto &[name, value] : extra.members()) payload.set(name, value);
        const Endpoint *endpoint = byIncarnation(incarnation);
        REQUIRE(endpoint != nullptr);
        commands.push_back(Json::object({
            {"id", newId("command")},
            {"attemptId", attempt},
            {"requestId", request},
            {"revision", revision},
            {"incarnationId", incarnation},
            {"epoch", endpoint->epoch},
            {"type", type},
            {"payload", std::move(payload)},
            {"expiresAt", isoTime(loop_.wallNow() + seconds(20))},
        }));
        log.push_back(type + ':' + endpoint->name);
    }

    void answerAs(const std::string &incarnation, const Json command, bool ok, const std::string &reason)
    {
        Endpoint &endpoint = *byIncarnation(incarnation);
        const Json &payload = command["payload"];
        const std::string type = command["type"].string();
        const double at = type == "quiesce" ? endpoint.position : payload["position"].number();
        if (ok && type != "prepare") {
            endpoint.position = at;
            if (type == "quiesce" || type == "pause") endpoint.observed = "paused";
            else if (type == "stop") endpoint.observed = "stopped";
            else if (type == "volume") endpoint.volume = payload["volume"].number();
            else if (type == "rate") rate = payload["rate"].number();
            else endpoint.observed = payload["desiredState"].string();
        }
        static const std::map<std::string, std::string, std::less<>> outcomes{
            {"prepare", "prepared"}, {"quiesce", "quiesced"}, {"start", "started"},
            {"play", "playing"},     {"pause", "paused"},     {"stop", "stopped"}};
        const auto outcome = outcomes.find(type);
        settle(command["id"].string(), !ok ? "rejected" : outcome != outcomes.end() ? outcome->second : "applied", at, reason);
    }

    void setTransferResult(std::string_view state, const std::string &reason = {})
    {
        transferResults_[transferRequest_].set("state", state).set("rejectionReason", orNull(reason));
    }

    void settle(const std::string &commandId, const std::string &outcome, double at, const std::string &reason)
    {
        const auto found = std::ranges::find_if(commands, [&](const Json &command) { return command["id"].string() == commandId; });
        if (found == commands.end()) return;
        const Json command = *found;
        commands.erase(found);
        const std::string type = command["type"].string();
        const std::string incarnation = command["incarnationId"].string();
        const std::string attempt = command["attemptId"].string();
        const std::string request = command["requestId"].string();
        const bool rejected = outcome == "rejected";
        log.push_back(outcome + ':' + byIncarnation(incarnation)->name);
        ++revision;
        if (!transfer.empty()) {
            const std::string target = transfer["targetIncarnationId"].string();
            const std::string source = transfer["sourceIncarnationId"].string();
            const auto start = [&] {
                transfer.set("state", "starting");
                order(target, "start", attempt, request, title_.empty() ? Json::object({{"desiredState", transfer["desiredState"]}}) : title_);
            };
            if (rejected || type == "stop") {
                setTransferResult("failed", reason);
                transfer = {};
            } else if (type == "prepare" && holdsStart) {
                transfer.set("state", "quiescing");
            } else if (type == "prepare" && !source.empty()) {
                transfer.set("state", "quiescing");
                order(source, "quiesce", attempt, request);
            } else if (type == "prepare") {
                start();
            } else if (type == "quiesce") {
                position = at;
                desired = observed = "paused";
                start();
            } else if (type == "start") {
                active = target;
                if (!title_.empty()) {
                    media = title_["media"];
                    queue = title_["queue"];
                    rate = title_["rate"].maybeNumber();
                    index = static_cast<int>(title_["currentTrackIndex"].integer());
                }
                desired = observed = transfer["desiredState"].string();
                position = at;
                setTransferResult("committed");
                transfer = {};
            }
        } else {
            controlResults_[request] = Json::object({
                {"requestId", request}, {"commandId", commandId}, {"outcome", outcome}, {"rejectionReason", reason}});
            if (!rejected && type != "volume") {
                observed = desired;
                position = at;
            }
        }
        push();
    }

    void release(double at)
    {
        active.clear();
        desired = observed = "paused";
        position = at;
        ++revision;
    }

    void receive(const SocketPtr &socket, const Json &message)
    {
        messages.push_back(message);
        if (heard) heard(message, [this, socket](const Json &reply) { sendTo(socket, reply); });
        const std::string type = message["type"].string();
        if (type == "session.endpoint") return registerEndpoint(socket, message);
        Endpoint *endpoint = byIncarnation(message["incarnationId"].string());
        if (type == "session.ack") {
            const std::string outcome = message["outcome"].string();
            const double at = message["position"].number();
            if (endpoint != nullptr) endpoint->position = at;
            takeRate(message);
            if (endpoint != nullptr && outcome == "quiesced") endpoint->observed = "paused";
            settle(message["commandId"].string(), outcome, at, message["rejectionReason"].string());
        } else if (type == "session.observe" && endpoint != nullptr) {
            endpoint->observed = message["observedState"].string();
            endpoint->position = message["position"].number();
            if (active != endpoint->incarnationId || !transfer.empty() || !commands.empty()) return;
            if (message["expectedRevision"].integer() != revision) return;
            takeRate(message);
            if (endpoint->observed == "stopped" && desired != "stopped") {
                release(endpoint->position);
            } else {
                observed = endpoint->observed;
                position = endpoint->position;
            }
            push();
        } else if (type == "session.control") {
            if (ignoresControls) return;
            const Reply reply = coordinate("/api/session/control", message);
            if (reply.status == 200) return sendTo(socket, snapshotMessage(reply.body["data"]));
            sendTo(socket, Json::object({{"type", "session.error"}, {"message", reply.body["error"]["message"]}, {"requestId", message["requestId"]}}));
        }
    }

    static bool isSpoken(const Json &title) { return title["kind"].string() == "spoken"; }

    /** The rate is what the player of a book or an episode reports. */
    void takeRate(const Json &message)
    {
        if (isSpoken(media) && message.contains("rate")) rate = message["rate"].number();
    }

    void registerEndpoint(const SocketPtr &socket, const Json &message)
    {
        if (!refusals.empty()) {
            const std::string refusal = refusals.front();
            refusals.pop_front();
            if (!refusal.empty()) sendTo(socket, Json::object({{"type", "session.error"}, {"message", refusal}}));
            return;
        }
        Endpoint endpoint;
        endpoint.endpointId = message["endpointId"].string();
        endpoint.destinationId = endpoint.endpointId;
        endpoint.pageId = message["pageId"].string();
        endpoint.name = message["name"].string(deviceNames[message["deviceId"].string()]);
        endpoint.kind = message["kind"].string();
        endpoint.capabilities = message["capabilities"];
        endpoint.incarnationId = newId("incarnation");
        endpoint.capability = newId("capability");
        const auto earlier = std::ranges::find(endpoints, endpoint.endpointId, &Endpoint::endpointId);
        if (earlier != endpoints.end()) {
            endpoint.epoch = earlier->epoch + 1;
            endpoint.observed = earlier->observed;
            endpoint.position = earlier->position;
            if (active == earlier->incarnationId) {
                if (earlier->pageId == endpoint.pageId) active = endpoint.incarnationId;
                else release(earlier->position);
            }
            succeeded_[earlier->incarnationId] = earlier->pageId;
            endpoints.erase(earlier);
        }
        Json binding = Json::object({
            {"destinationId", endpoint.destinationId},
            {"incarnationId", endpoint.incarnationId},
            {"epoch", endpoint.epoch},
            {"capability", endpoint.capability},
        });
        if (message["localRecoveryEligible"].boolean()) {
            endpoint.recoveryCredential = newId("credential");
            binding.set("recoveryCredential", endpoint.recoveryCredential);
            binding.set("recoveryExpiresAt", isoTime(loop_.wallNow() + std::chrono::days(30)));
            binding.set("recoveryTabId", message["tabId"]);
        }
        endpoints.push_back(endpoint);
        socket->incarnation = endpoint.incarnationId;
        log.emplace_back("register");
        Json data = snapshot(endpoint.incarnationId);
        data.set("endpoint", std::move(binding));
        sendTo(socket, snapshotMessage(std::move(data)));
    }

    static Reply data(Json value) { return {.status = 200, .body = Json::object({{"data", std::move(value)}})}; }

    Reply answer(const HttpRequest &request)
    {
        const std::string path = request.url.path();
        const Json body = Json::parse(request.body).value_or(Json());
        requests.push_back({path, body, std::string(headerValue(request.headers, "X-Baander-Playback-Endpoint")), request.method});
        if (intercept) {
            if (auto reply = intercept(requests.back())) return *std::move(reply);
        }
        if (auto reply = other(requests.back())) return *std::move(reply);
        if (path == "/api/ws/tickets") {
            return data(Json::object({{"ticket", ticket}, {"expiresAt", isoTime(loop_.wallNow() + seconds(30))}}));
        }
        if (path == "/api/devices") {
            deviceNames.try_emplace(body["deviceId"].string(), body["name"].string());
            return data(Json::object({{"message", "ok"}}));
        }
        if (path == "/api/songs/") return data(songs(request.url.query().value_or("")));
        if (path == "/api/movies/movie-1") {
            return data(Json::object({
                {"title", "Arrival"},
                {"posterUrl", "/api/movies/movie-1/poster"},
                {"videos", Json::array({Json::object({{"publicId", "video-1"}, {"duration", 6960}})})}}));
        }
        if (path == "/api/spoken-items/book-1") {
            return data(Json::object({
                {"publicId", "book-1"}, {"title", "The Lighthouse Keeper"}, {"byline", "Ellen Winther"}, {"coverUrl", "/api/images/cover-1/file"},
                {"duration", 7200},
                {"files", Json::array({Json::object({{"publicId", "part-1"}, {"start", 0}, {"duration", 3600}}),
                                       Json::object({{"publicId", "part-2"}, {"start", 3600}, {"duration", 3600}})})},
                {"chapters", Json::array()}}));
        }
        if (path == "/api/session/snapshot") return data(snapshot());
        if (path == "/api/session/recover-local") return recover(body);
        if (path == "/api/session/close") return close(body);
        return coordinate(path, body);
    }

    static Json songs(std::string_view query)
    {
        constexpr std::string_view kIds = "publicIds=";
        Json songs = Json::array();
        for (const std::string_view id : split(query.substr(query.find(kIds) + kIds.size()), ',')) {
            if (id.starts_with("gone")) continue;
            songs.append(Json::object({{"publicId", id}, {"title", "Title " + std::string(id)}, {"artistName", "ABBA"},
                                       {"length", 200}, {"available", true}}));
        }
        return songs;
    }

    Reply recover(const Json &body)
    {
        const Endpoint *endpoint = byIncarnation(body["incarnationId"].string());
        if (endpoint == nullptr || endpoint->recoveryCredential != body["recoveryCredential"].string()) {
            return refusal(409, "Local recovery is unavailable.");
        }
        log.emplace_back("recover");
        if (active == endpoint->incarnationId) release(body["checkpoint"]["position"].number());
        Json recovered = snapshot();
        recovered.set("recoveryResult", Json::object({{"outcome", "recovered"}}));
        return data(std::move(recovered));
    }

    Reply close(const Json &body)
    {
        const std::string incarnation = body["incarnationId"].string();
        Endpoint *endpoint = byIncarnation(incarnation);
        if (endpoint == nullptr && !succeeded_.contains(incarnation)) return refusal(409, "Endpoint authority is invalid.");
        if (endpoint == nullptr && active != incarnation && body["checkpoint"]["revision"].integer() == revision) {
            // The report of an earlier registration speaks for the present one of the same page, while nothing has happened since.
            endpoint = byIncarnation(active);
            if (endpoint == nullptr || endpoint->pageId != succeeded_[incarnation]) endpoint = nullptr;
        }
        if (endpoint == nullptr) return data(snapshot());
        endpoint->available = false;
        if (active == endpoint->incarnationId) {
            release(body["checkpoint"]["position"].number());
            push();
        }
        return data(snapshot());
    }

    Reply coordinate(const std::string &path, const Json &body)
    {
        const std::string request = body["requestId"].string();
        const auto result = [&](const char *name, const std::map<std::string, Json> &results) {
            Json value = snapshot();
            if (const auto found = results.find(request); found != results.end()) value.set(name, found->second);
            return data(std::move(value));
        };
        const bool stale = body["expectedRevision"].integer() != revision;
        const Reply conflict = refusal(409, "Playback revision conflict.");
        const Reply unplayable = refusal(409, "The destination cannot play this media kind.");
        if (path == "/api/session/transfer") {
            if (transferResults_.contains(request)) return result("transferResult", transferResults_);
            if (stale) return conflict;
            if (!plays(body["targetIncarnationId"].string(), body["media"].isObject() ? body["media"] : media)) return unplayable;
            beginTransfer(body["targetIncarnationId"].string(), request, body);
            return result("transferResult", transferResults_);
        }
        if (path == "/api/session/reconcile") {
            if (stale) return conflict;
            ++revision;
            order(transfer["targetIncarnationId"].string(), "stop", newId("attempt"), newId("request"));
            push();
            return result("requestResult", controlResults_);
        }
        if (path == "/api/session/override") {
            if (stale) return conflict;
            const std::string held = transfer.empty() ? active : transfer["targetIncarnationId"].string();
            if (held.empty()) return refusal(409, "No playback is waiting to be overridden.");
            if (byIncarnation(held)->available) return refusal(409, "The destination is still connected. Stop playback there.");
            transfer = {};
            release(position);
            controlResults_[request] = Json::object({{"requestId", request}, {"outcome", "overridden"}});
            push();
            return result("requestResult", controlResults_);
        }
        if (path == "/api/session/control") {
            if (controlResults_.contains(request)) return result("requestResult", controlResults_);
            if (stale) return conflict;
            if (!transfer.empty()) return refusal(409, "Playback controls wait for transfer reconciliation.");
            if (!active.empty() && !plays(active, body["media"])) return unplayable;
            carryOut(body, request);
            Reply reply = result("requestResult", controlResults_);
            reply.delay = controlDelay;
            return reply;
        }
        return refusal(404, "Not found.");
    }

    /** The device of this registration has declared that it can play such media. */
    bool plays(std::string_view incarnation, const Json &title)
    {
        const Endpoint *endpoint = byIncarnation(incarnation);
        return !title.isObject() || endpoint == nullptr || std::ranges::contains(endpoint->capabilities.items(), title["kind"]);
    }

    void carryOut(const Json &body, const std::string &request)
    {
        const std::string action = body["action"].string();
        if (action == "load") {
            const bool isOther = media["publicId"] != body["media"]["publicId"];
            if (!isSpoken(body["media"])) rate.reset();
            else if (body.contains("rate") || isOther) rate = body["rate"].number(1);
        }
        if (body.contains("media")) media = body["media"];
        if (body.contains("queue")) {
            queue = body["queue"];
            index = static_cast<int>(body["currentTrackIndex"].integer());
        }
        if (body.contains("position")) position = body["position"].number();
        if (action == "play") desired = "playing";
        else if (action == "pause") desired = "paused";
        else if (action == "stop") desired = "stopped";
        else if (action == "load") desired = body["desiredState"].string("playing");
        ++revision;
        controlResults_[request] = Json::object({{"requestId", request}, {"outcome", active.empty() ? Json("retained") : Json()}});
        if (!active.empty()) order(active, action, request, request, Json::object().setPresent("volume", body["volume"]).setPresent("rate", body["rate"]));
        push();
    }

    Loop &loop_;
    std::vector<SocketPtr> sockets_;
    std::map<std::string, Json> controlResults_;
    std::map<std::string, Json> transferResults_;
    std::string transferRequest_;
    /** The pages of the registrations that another one of the same installation took the place of. */
    std::map<std::string, std::string> succeeded_;
    Json title_;
    int ids_ = 0;
};

} // namespace baander::client::test
