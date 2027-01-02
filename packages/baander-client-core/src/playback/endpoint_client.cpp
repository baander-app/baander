#include "baander/client/playback/endpoint_client.h"

#include "baander/client/api/failure.h"
#include "baander/client/api/fetch.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

// The answer to a registration that never arrives is asked for again; the server treats a repeated
// registration of the same page as the same endpoint's successor.
constexpr seconds kRegistrationAnswer{15};
constexpr seconds kRegistrationRetry{1};
/** The server tells the other devices after three seconds that this one does not answer. */
constexpr seconds kSignOfLife{1};
constexpr seconds kObserveAgain{1};

/** Only the text tells it: every refusal has the reason `playback_refused`. */
constexpr std::string_view kUnknownKind = "Unsupported playback destination kind.";
constexpr const char *kOlderServer =
    "This server is older than this app, so playback cannot move between this device and your other ones. "
    "Ask the server's administrator to update it.";

constexpr const char *kInvalidSnapshot = "The server sent an invalid playback snapshot.";

/** A position the server takes. */
double validPosition(double position)
{
    return std::isfinite(position) && position > 0 ? position : 0;
}

std::string_view outcomeOf(std::string_view type)
{
    if (type == "prepare") return "prepared";
    if (type == "quiesce") return "quiesced";
    if (type == "start") return "started";
    if (type == "stop") return "stopped";
    if (type == "play") return "playing";
    if (type == "pause") return "paused";
    return "applied";
}

/** Whether the player is where the command wanted it. */
bool wasReached(const PlaybackCommand &command, const PlaybackObservation &observation)
{
    const std::string &type = command.type;
    const std::string &state = observation.state;
    if (type == "quiesce") return state == "stopped" || state == "paused";
    if (type == "play") return state == "playing";
    if (type == "pause") return state == "paused";
    if (type == "stop") return state == "stopped";
    if (type == "load" || type == "start" || type == "advance") return state == command.payload["desiredState"].string();
    if (type == "volume") return observation.volume && *observation.volume >= 0 && *observation.volume <= 1;
    if (type == "rate") return observation.rate.has_value();
    return true;
}

PlaybackOutcome refusal(std::string_view reason = "unknown")
{
    return std::unexpected(normalizedRejectionReason(reason));
}

/** Refuses an observation that does not show what the command asked for. */
PlaybackAdapter::Done checked(const PlaybackCommand &command, PlaybackAdapter::Done done)
{
    return [command, done = std::move(done)](const PlaybackOutcome &outcome) {
        if (!outcome) done(refusal(outcome.error()));
        else done(wasReached(command, *outcome) ? outcome : refusal());
    };
}

} // namespace

PlaybackEndpointClient::PlaybackEndpointClient(Loop &loop)
    : loop_(loop)
    , registrationTimer_(loop, [this] { registerDevice(); })
    , observeTimer_(loop, [this] { sendObserve(); })
    , signTimer_(loop, [this] {
        // A command that takes longer, as one that loads a title over a slow connection.
        if (std::ranges::any_of(effects_, [](const auto &effect) { return !effect.second.outcome; })) sendObserve();
    })
    , overloadTimer_(loop, [this] { sendObserve(); })
{
}

void PlaybackEndpointClient::configure(PlaybackDevice device, std::string endpointId)
{
    device_ = std::move(device);
    endpointId_ = std::move(endpointId);
}

// Registering

void PlaybackEndpointClient::attach(ApiClient &api, LiveSocket &socket)
{
    detach();
    api_ = &api;
    socket_ = &socket;
    registering_ = true;
    attachment_.connect(socket.connected, [this] {
        kindRefusal_.clear();
        // A request from before the connection may hang, and its answer would register twice.
        api_->cancel(std::exchange(deviceRequest_, 0));
        registerDevice();
    });
    attachment_.connect(socket.disconnected, [this] {
        handleSocketClosed();
        socketClosed();
    });
    attachment_.connect(socket.messageReceived, [this](const Json &message) { receive(message); });
    registerDevice();
}

void PlaybackEndpointClient::detach()
{
    attachment_.restart();
    commands_.restart();
    stopRegistering();
    handleSocketClosed();
    deviceRequest_ = 0;
    kindRefusal_.clear();
    api_ = nullptr;
    socket_ = nullptr;
    endpoint_ = {};
    incarnations_.clear();
    snapshot_ = {};
    revision_ = -1;
    named_ = false;
    holdsPlayer_ = false;
    isClosed_ = false;
    commandRevision_ = -1;
    effects_.clear();
}

void PlaybackEndpointClient::registerDevice()
{
    if (!registering_ || registered_ || deviceRequest_ != 0 || !socket_->isConnected()) return;
    registrationTimer_.stop();
    const Json body = Json::object({{"deviceId", device_.id}, {"name", device_.name}});
    deviceRequest_ = api_->send(jsonRequest("POST", "/api/devices", body), attachment_.callback([this](const ApiAnswer &answer) {
        deviceRequest_ = 0;
        if (!registering_ || !socket_->isConnected()) return;
        if (!answer.ok()) {
            retryRegistration();
            return failed(failureOf(answer, loop_.wallNow()).message);
        }
        sendRegistration();
        registrationTimer_.start(kRegistrationAnswer);
    }));
}

void PlaybackEndpointClient::retryRegistration()
{
    if (registering_ && !registered_ && kindRefusal_.empty() && !registrationTimer_.isActive()) registrationTimer_.start(kRegistrationRetry);
}

void PlaybackEndpointClient::stopRegistering()
{
    registering_ = false;
    registrationTimer_.stop();
}

void PlaybackEndpointClient::sendRegistration()
{
    Json capabilities = Json::array();
    for (const std::string &capability : device_.capabilities) capabilities.append(capability);
    Json message = Json::object({
        {"type", "session.endpoint"},
        {"deviceId", device_.id},
        {"endpointId", endpointId_},
        {"kind", device_.kind},
        {"capabilities", std::move(capabilities)},
        {"pageId", device_.pageId},
    });
    if (!recoveryTab_.empty()) message.set("tabId", recoveryTab_).set("localRecoveryEligible", true);
    registrationPending_ = socket_ != nullptr && socket_->send(message);
}

void PlaybackEndpointClient::handleSocketClosed()
{
    registered_ = false;
    registrationPending_ = false;
    observeTimer_.stop();
    signTimer_.stop();
    overloadTimer_.stop();
}

void PlaybackEndpointClient::bind(const Json &endpoint)
{
    endpoint_ = {
        .destinationId = endpoint["destinationId"].string(),
        .incarnationId = endpoint["incarnationId"].string(),
        .epoch = endpoint["epoch"].integer(),
        .capability = endpoint["capability"].string(),
        .recoveryCredential = endpoint["recoveryCredential"].string(),
        .recoveryExpiresAt = endpoint["recoveryExpiresAt"].string(),
    };
    registrationTimer_.stop();
    registered_ = true;
    isClosed_ = false;
    registrationPending_ = false;
    observeTimer_.repeat(observeInterval_);
    registered();
}

// Following the session

void PlaybackEndpointClient::receive(const Json &message)
{
    const std::string type = message["type"].string();
    if (type == "session.snapshot") return acceptSnapshot(message["data"]);
    if (type == "error" && message["reason"].string() == "rate_limited") return overloaded(message["requestId"].string());
    if (type != "session.error") return;
    // Of what this endpoint sends, only a control has an ID.
    if (const std::string request = message["requestId"].string(); !request.empty()) return controlRefused(request);
    registrationPending_ = false;
    const std::string text = message["message"].string();
    if (text == kUnknownKind) {
        kindRefusal_ = kOlderServer;
        registrationTimer_.stop();
        return failed(kOlderServer);
    }
    retryRegistration();
    failed(text.empty() ? "Playback coordination was refused." : text);
}

/** The server dropped a message that one of the clients on this socket had sent. */
void PlaybackEndpointClient::overloaded(const std::string &requestId)
{
    if (!requestId.empty()) return controlRefused(requestId);
    // It may have been an acknowledgement. The answer to an observation names the open commands again.
    if (registered_ && !effects_.empty() && !overloadTimer_.isActive()) overloadTimer_.start(kObserveAgain);
}

void PlaybackEndpointClient::acceptSnapshot(const Json &snapshot)
{
    const std::int64_t revision = snapshot["revision"].integer(-1);
    if (snapshot["schemaVersion"].integer() != 1 || revision < 0 || snapshot["publicId"].string().empty()
        || !snapshot["destinations"].isArray() || !snapshot["commands"].isArray()) {
        return failed(kInvalidSnapshot);
    }
    const Json endpoint = snapshot["endpoint"];
    const std::string incarnation = endpoint["incarnationId"].string();
    const bool answersRegistration = !incarnation.empty() && !endpoint["capability"].string().empty();
    // The snapshot may already name the new registration as the one that plays.
    if (answersRegistration) incarnations_.insert(incarnation);

    // A listener or the player may detach this endpoint or destroy it, which ends the steps after that.
    auto step = attachment_.callback([](const auto &work) { work(); });
    if (revision >= revision_) {
        snapshot_ = snapshot;
        revision_ = revision;
        step([this] { snapshotChanged(); });
    }
    if (answersRegistration) step([this, &endpoint] { bind(endpoint); });
    else step([this] { letGoUnlessNamed(); });
    step([this] { dispatchCommands(); });
}

bool PlaybackEndpointClient::isNamed() const
{
    const Json &transfer = snapshot_["transfer"];
    return ownsIncarnation(snapshot_["activeIncarnationId"].string()) || ownsIncarnation(transfer["sourceIncarnationId"].string())
           || ownsIncarnation(transfer["targetIncarnationId"].string());
}

void PlaybackEndpointClient::letGoUnlessNamed()
{
    // The server may have written this before it had the report of the end.
    if (!registered_ || isClosed_) return;
    if (ownsIncarnation(snapshot_["activeIncarnationId"].string())) holdsPlayer_ = true;
    const bool wasNamed = std::exchange(named_, isNamed());
    if (!wasNamed || named_) return;
    const bool heldPlayer = std::exchange(holdsPlayer_, false);
    if (player_ == nullptr) return;
    PlaybackAdapter &player = *player_;
    player.dropPreparation();
    if (heldPlayer && player.observe().state == "playing") player.silenceLostPlayback();
}

// Carrying out commands

void PlaybackEndpointClient::dispatchCommands()
{
    const std::vector<PlaybackCommand> commands = readItems(snapshot_["commands"], playbackCommandFrom);
    if (!registered_ || commands.empty()) return;
    if (revision_ > commandRevision_) {
        commandRevision_ = revision_;
        effects_.clear();
        commands_.restart();
    }
    auto acceptOne = commands_.callback([this](const PlaybackCommand &command) { accept(command); });
    for (const PlaybackCommand &command : commands) acceptOne(command);
}

bool PlaybackEndpointClient::isCurrent(const PlaybackCommand &command) const
{
    return registered_ && command.incarnationId == endpoint_.incarnationId && command.epoch == endpoint_.epoch
           && command.revision == commandRevision_;
}

void PlaybackEndpointClient::accept(const PlaybackCommand &command)
{
    if (!isCurrent(command) || command.expiresAt <= loop_.wallNow()) return;
    const auto [effect, isNew] = effects_.try_emplace(command.id);
    effect->second.deliveries.push_back(command);
    if (!isNew) return acknowledge(command.id);
    signTimer_.start(kSignOfLife);
    run(command, commands_.callback([this, id = command.id](const PlaybackOutcome &outcome) {
        effects_[id].outcome = outcome;
        acknowledge(id);
    }));
}

void PlaybackEndpointClient::run(const PlaybackCommand &command, Done done)
{
    static constexpr std::array<std::string_view, 5> kWithoutMedia{"prepare", "start", "stop", "quiesce", "observe"};
    if (command.type == "quiesce" && player_ != nullptr) return player_->quiesce(checked(command, std::move(done)));
    if (!command.payload["media"].isObject() && std::ranges::contains(kWithoutMedia, command.type)) {
        return runWithoutMedia(command, std::move(done));
    }
    if (command.type == "prepare") return prepare(command, std::move(done));
    if (player_ == nullptr) return done(refusal());
    if (command.type == "start") holdsPlayer_ = true;
    player_->execute(command, checked(command, std::move(done)));
}

void PlaybackEndpointClient::runWithoutMedia(const PlaybackCommand &command, Done done)
{
    const std::string desired = command.payload["desiredState"].string();
    if ((command.type == "prepare" || command.type == "start") && desired == "playing") return done(refusal());
    if (command.type == "stop" && player_ != nullptr) {
        return player_->stop([done = std::move(done)](const PlaybackOutcome &outcome) {
            if (!outcome) return done(refusal(outcome.error()));
            PlaybackObservation stopped = *outcome;
            stopped.state = "stopped";
            done(stopped);
        });
    }
    PlaybackObservation observation{.state = "stopped", .position = command.payload["position"].number(), .volume = {}};
    if (player_ != nullptr) observation = player_->observe();
    if (command.type == "start") observation.state = desired;
    done(observation);
}

void PlaybackEndpointClient::prepare(const PlaybackCommand &command, Done done)
{
    auto decided = commands_.callback([this, command, done = std::move(done)](std::string_view reason) {
        if (!reason.empty() || player_ == nullptr) return done(refusal(reason));
        player_->prepare(command, [done](const PlaybackOutcome &outcome) { done(outcome ? outcome : refusal(outcome.error())); });
    });
    if (gate_) gate_(command, std::move(decided));
    else decided(std::string_view());
}

void PlaybackEndpointClient::acknowledge(const std::string &commandId)
{
    Effect &effect = effects_[commandId];
    if (!effect.outcome) return;
    auto answer = commands_.callback([this, outcome = *effect.outcome](const PlaybackCommand &command) {
        if (isCurrent(command)) sendAck(command, outcome);
    });
    for (const PlaybackCommand &command : std::exchange(effect.deliveries, {})) answer(command);
}

void PlaybackEndpointClient::sendAck(const PlaybackCommand &command, const PlaybackOutcome &outcome)
{
    Json ack = Json::object({
        {"type", "session.ack"},
        {"commandId", command.id},
        {"attemptId", command.attemptId},
        {"revision", command.revision},
        {"incarnationId", command.incarnationId},
        {"epoch", command.epoch},
        {"outcome", outcome ? outcomeOf(command.type) : "rejected"},
    });
    if (outcome) ack.set("position", validPosition(outcome->position)).setPresent("volume", outcome->volume).setPresent("rate", outcome->rate);
    else ack.set("rejectionReason", outcome.error());

    auto send = commands_.callback([this, &command, &ack] {
        if (socket_->send(ack)) commandAcknowledged(command.id, ack);
    });
    if (!outcome) commandRejected(command.id, outcome.error());
    send();
}

// Reports

void PlaybackEndpointClient::setObserveInterval(milliseconds interval)
{
    observeInterval_ = std::max(interval, milliseconds(1));
    if (observeTimer_.isActive()) observeTimer_.repeat(observeInterval_);
}

void PlaybackEndpointClient::sendObserve()
{
    if (!registered_) return;
    PlaybackObservation observation{.state = "stopped", .position = snapshot_["position"].number(), .volume = {}};
    if (player_ != nullptr) observation = player_->observe();
    Json message = Json::object({
        {"type", "session.observe"},
        {"incarnationId", endpoint_.incarnationId},
        {"expectedRevision", revision_},
        {"observedState", observation.state},
        {"position", validPosition(observation.position)},
    });
    message.setPresent("volume", observation.volume).setPresent("rate", observation.rate);
    socket_->send(message);
}

void PlaybackEndpointClient::close(std::optional<double> position, std::function<void(bool)> done)
{
    holdsPlayer_ = false;
    isClosed_ = true;
    if (api_ == nullptr || !endpoint_.isValid()) {
        scope_.post(loop_, [done = std::move(done)] { done(false); });
        return;
    }
    ApiRequest request = jsonRequest("POST", "/api/session/close", Json::object({
        {"incarnationId", endpoint_.incarnationId},
        {"checkpoint", Json::object({
            {"media", snapshot_["media"]},
            {"revision", revision_},
            {"currentTrackIndex", snapshot_["currentTrackIndex"].integer()},
            {"position", validPosition(position.value_or(snapshot_["position"].number()))},
        })},
    }));
    request.headers = {{"X-Baander-Playback-Endpoint", endpoint_.capability}};
    api_->send(std::move(request), scope_.callback([done = std::move(done)](const ApiAnswer &answer) { done(answer.ok()); }));
}

void PlaybackEndpointClient::withdraw(std::optional<double> position, std::function<void(bool)> done)
{
    close(position, std::move(done));
    stopRegistering();
    handleSocketClosed();
    device_.pageId = loop_.uuid();
}

void PlaybackEndpointClient::registerAgain()
{
    handleSocketClosed();
    registering_ = true;
    registerDevice();
}

std::string PlaybackEndpointClient::sendControlStop()
{
    if (!registered_) return {};
    const std::string requestId = loop_.uuid();
    const bool sent = socket_->send(Json::object({
        {"type", "session.control"},
        {"requestId", requestId},
        {"expectedRevision", revision_},
        {"action", "stop"},
        {"incarnationId", endpoint_.incarnationId},
    }));
    return sent ? requestId : std::string();
}

} // namespace baander::client
