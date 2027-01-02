#include "baander/client/party/party_client.h"

#include "baander/client/api/fetch.h"
#include "baander/client/party/reasons.h"
#include "baander/client/party/standing.h"

#include <algorithm>
#include <array>
#include <utility>

namespace baander::client {

namespace {

constexpr seconds kFirstRetry{1};
constexpr seconds kLongestRetry{30};

/** A request the server had no time for is sent again, and so is a join that nothing answers. */
constexpr seconds kRepeatAfter{1};
constexpr seconds kJoinAnswer{10};
constexpr int kRepeats = 3;
constexpr const char *kOverloaded = "rate_limited";
constexpr const char *kOverloadedSentence = "The server is busy, and your change to the party was not made. Try again in a moment.";

/** The notices after which the account no longer takes part in the party they name. */
constexpr auto kDepartures = std::to_array<std::string_view>({
    "left", "removed", "removed_by_administrator", "access_ended", "party_ended", "party_ended_by_administrator",
});

} // namespace

PartyClient::PartyClient(Loop &loop)
    : loop_(loop)
    , clock_(loop, [this](std::int64_t number) {
        if (socket_ != nullptr) socket_->send(Json::object({{"type", "party.time"}, {"clientTime", number}}));
    })
    , retryTimer_(loop, [this] { read(); })
    , joinTimer_(loop, [this] {
        if (join_.repeats++ < kRepeats && send("party.join", join_.message)) joinTimer_.start(kJoinAnswer);
    })
    , repeatTimer_(loop, [this] {
        if (unanswered_ && connected_) socket_->send(unanswered_->message);
    })
{
}

// The account and its connection

void PartyClient::attach(ApiClient &api, const std::string &user, LiveSocket &socket)
{
    if (api_ == &api && socket_ == &socket && user_ == user) return;
    const bool forgot = forget();
    api_ = &api;
    socket_ = &socket;
    user_ = user;
    attachment_.connect(socket.connected, [this] { opened(); });
    attachment_.connect(socket.disconnected, [this] { closed(); });
    attachment_.connect(socket.messageReceived, [this](const Json &message) { receive(message); });
    if (socket.isConnected()) opened();
    else if (forgot) changed();
}

void PartyClient::detach()
{
    if (forget()) changed();
}

bool PartyClient::forget()
{
    if (api_ == nullptr) return false;
    attachment_.restart();
    stopReading();
    clock_.stop();
    api_ = nullptr;
    socket_ = nullptr;
    user_.clear();
    connected_ = false;
    sessionId_.clear();
    state_ = {};
    room_.clear();
    leaveOnceConnected_.clear();
    stepOnceConnected_.reset();
    forgetUnanswered();
    return true;
}

void PartyClient::handleSessionEnded()
{
    closed();
}

void PartyClient::opened()
{
    room_.clear();
    clock_.stop();
    forgetUnanswered();
    connected_ = true;
    retryDelay_ = kFirstRetry;
    auto start = attachment_.callback([this] {
        if (leaveOnceConnected_.empty()) return read();
        // Read only afterwards: the list still names the party until then.
        api_->send(jsonRequest("POST", partyPath(std::exchange(leaveOnceConnected_, {}), "/leave"), Json::object()),
                   attachment_.callback([this](const ApiAnswer &) { read(); }));
    });
    changed();
    start();
}

void PartyClient::closed()
{
    if (!connected_) return;
    room_.clear();
    stopReading();
    clock_.stop();
    forgetUnanswered();
    connected_ = false;
    changed();
}

// Reading the party

void PartyClient::read()
{
    if (!connected_) return;
    stopReading();
    api_->send(getRequest("/api/party/sessions/"), reading_.callback([this](const ApiAnswer &answer) { listed(answer); }));
}

void PartyClient::listed(const ApiAnswer &answer)
{
    if (!answer.ok()) return readFailed();
    // The account takes part in one party at most, so a party that is no longer listed is over for it.
    const Json &parties = answer.json()["data"];
    const bool isListed = std::ranges::any_of(parties.items(), [this](const Json &party) {
        return party["publicId"].string() == sessionId_;
    });
    auto next = reading_.callback([this] {
        if (!sessionId_.empty()) readState();
    });
    if (!isListed) setFollowed(parties.at(0)["publicId"].string());
    next();
}

void PartyClient::readState()
{
    enterRoom();
    if (!clock_.isRunning()) clock_.start();
    api_->send(getRequest(partyPath(sessionId_)), reading_.callback([this](const ApiAnswer &answer) {
        if (!answer.ok()) return readFailed();
        retryDelay_ = kFirstRetry;
        auto catchUp = reading_.callback([this] {
            const auto held = std::exchange(stepOnceConnected_, {});
            if (held && ownMember()["followDevice"] == held->device) step(held->type);
        });
        applyState(answer.json()["data"]);
        catchUp();
    }));
}

void PartyClient::readFailed()
{
    retryTimer_.start(retryDelay_);
    retryDelay_ = std::min<milliseconds>(retryDelay_ * 2, kLongestRetry);
}

void PartyClient::stopReading()
{
    reading_.restart();
    retryTimer_.stop();
}

void PartyClient::setFollowed(std::string session)
{
    if (sessionId_ == session) return;
    sessionId_ = std::move(session);
    state_ = {};
    stepOnceConnected_.reset();
    forgetUnanswered();
    if (sessionId_.empty()) {
        stopReading();
        clock_.stop();
        room_.clear();
    }
    changed();
}

void PartyClient::applyState(const Json &state)
{
    if (sessionId_.empty() || state["publicId"].string() != sessionId_) return;
    // Revisions only grow, and the server may send one more than once.
    if (state["revision"].integer() < state_["revision"].integer() || state == state_) return;
    state_ = state;
    changed();
}

const Json &PartyClient::ownMember() const
{
    static const Json kNobody;
    const Json *own = partyMember(state_, user_);
    return own == nullptr ? kNobody : *own;
}

bool PartyClient::hasControl() const
{
    const std::string host = state_["hostUserId"].string();
    return !host.empty() && (host == user_ || state_["controlShared"].boolean());
}

// What the account asks

void PartyClient::enterRoom()
{
    if (room_ != sessionId_) join();
}

bool PartyClient::join(Json message)
{
    if (!send("party.join", message)) return false;
    room_ = sessionId_;
    join_ = {.message = std::move(message)};
    joinTimer_.start(kJoinAnswer);
    return true;
}

void PartyClient::follow(const std::string &session)
{
    if (api_ == nullptr || session.empty()) return;
    // The account has joined again since it left.
    if (leaveOnceConnected_ == session) leaveOnceConnected_.clear();
    auto start = attachment_.callback([this] { read(); });
    setFollowed(session);
    start();
}

bool PartyClient::playHere(const std::string &device)
{
    return join(Json::object({{"deviceId", device}}));
}

void PartyClient::leave(Done done)
{
    if (sessionId_.empty() || send("party.leave")) {
        attachment_.post(loop_, [done = std::move(done)] { done({}); });
        return setFollowed({});
    }
    api_->send(jsonRequest("POST", partyPath(sessionId_, "/leave"), Json::object()),
               attachment_.callback([this, done = std::move(done), session = sessionId_](const ApiAnswer &answer) {
        const bool later = !connected_ && (answer.status == 0 || answer.error != HttpError::None);
        if (later) leaveOnceConnected_ = session;
        std::optional<Failure> failure;
        if (!answer.ok() && !later) failure = partyFailureOf(answer, loop_.wallNow());
        auto tell = attachment_.callback([done, failure] { done(failure); });
        if (!failure && sessionId_ == session) setFollowed({});
        tell();
    }));
}

bool PartyClient::command(std::string_view action, std::optional<double> position)
{
    return request("party.command", Json::object({{"action", action}}).setPresent("position", position));
}

bool PartyClient::stepOut()
{
    return step("party.step");
}

bool PartyClient::returnToParty()
{
    return step("party.return");
}

bool PartyClient::step(std::string_view type)
{
    const bool sent = request(type);
    stepOnceConnected_.reset();
    if (!sent && !sessionId_.empty()) stepOnceConnected_ = {.type = type, .device = ownMember()["followDevice"]};
    return sent;
}

bool PartyClient::report(Json report)
{
    return send("party.report", std::move(report));
}

bool PartyClient::request(std::string_view type, Json message)
{
    message.set("requestId", loop_.uuid());
    message.set("type", type);
    message.set("sessionId", sessionId_);
    if (!send(type, message)) return false;
    // A repeated join still opens the room, but it must not make this device play again after a step out.
    join_.message = Json::object();
    const bool dropsPrevious = repeatTimer_.isActive();
    repeatTimer_.stop();
    if (unanswered_ && !dropsPrevious) superseded_.push_back(unanswered_->message["requestId"].string());
    unanswered_ = {.message = std::move(message)};
    // The server had no time for the previous request, and nothing else tells that it is not sent again.
    if (dropsPrevious) refused(kOverloaded, kOverloadedSentence);
    return true;
}

void PartyClient::overloaded(const std::string &requestId)
{
    const bool isLatest = unanswered_ && unanswered_->message["requestId"].string() == requestId;
    // Other clients share the socket.
    if (!isLatest && std::erase(superseded_, requestId) == 0) return;
    // Only the latest request is sent again: an earlier one would undo it.
    if (isLatest && unanswered_->repeats < kRepeats) {
        ++unanswered_->repeats;
        return repeatTimer_.start(kRepeatAfter);
    }
    if (isLatest) forgetRequest();
    refused(kOverloaded, kOverloadedSentence);
}

void PartyClient::forgetRequest()
{
    unanswered_.reset();
    superseded_.clear();
    repeatTimer_.stop();
}

void PartyClient::forgetUnanswered()
{
    forgetRequest();
    joinTimer_.stop();
}

bool PartyClient::send(std::string_view type, Json message)
{
    if (sessionId_.empty() || !connected_) return false;
    message.set("type", type);
    message.set("sessionId", sessionId_);
    return socket_->send(message);
}

void PartyClient::addToQueue(const std::string &kind, std::vector<std::string> ids, Done done)
{
    if (sessionId_.empty()) {
        return scope_.post(loop_, [done = std::move(done)] { done(failure("no_party", "You are not in a party.")); });
    }
    addNext(kind, std::move(ids), std::move(done));
}

void PartyClient::addNext(const std::string &kind, std::vector<std::string> ids, Done done)
{
    const Json body = Json::object({
        {"requestId", loop_.uuid()},
        {"item", Json::object({{"type", kind}, {"id", ids.front()}})},
    });
    ids.erase(ids.begin());
    api_->send(jsonRequest("POST", partyPath(sessionId_, "/queue"), body),
               attachment_.callback([this, kind, ids = std::move(ids), done = std::move(done), session = sessionId_](const ApiAnswer &answer) {
        if (!answer.ok()) return done(partyFailureOf(answer, loop_.wallNow()));
        if (ids.empty()) return done({});
        if (sessionId_ == session) addNext(kind, ids, done);
    }));
}

// What the server says

void PartyClient::receive(const Json &message)
{
    const std::string type = message["type"].string();
    const std::string session = message["sessionId"].string();
    const std::string request = message["requestId"].string();
    if (type == "error" && message["reason"].string() == kOverloaded) return overloaded(request);
    if (!request.empty() && unanswered_ && unanswered_->message["requestId"].string() == request) forgetRequest();
    if (type == "party.joined") {
        if (session == sessionId_) joinTimer_.stop();
    } else if (type == "party.state") {
        applyState(message["party"]);
    } else if (type == "party.time") {
        if (const auto time = parseIsoTime(message["serverTime"].string())) clock_.receive(message["clientTime"].integer(), *time);
    } else if (type == "party.notice") {
        receiveNotice(session, message["notice"].string());
    } else if (type == "party.member_event" && session == sessionId_) {
        memberEvent(message["userId"].string(), message["action"].string(), message["reason"].string());
    } else if (type == "error") {
        // The socket's errors also carry codes that are none of the party's.
        const std::string reason = message["reason"].string();
        if (const auto sentence = partyRefusal(reason)) {
            joinTimer_.stop();
            refused(reason, std::string(*sentence));
        }
    }
}

void PartyClient::receiveNotice(const std::string &session, const std::string &notice)
{
    if (session.empty() || notice.empty()) return;
    auto tell = scope_.callback([this, session, notice] { noticeReceived(session, notice); });
    if (session == sessionId_ && std::ranges::contains(kDepartures, notice)) setFollowed({});
    // The account joined or started a party on another of its devices.
    else if (session != sessionId_ && notice == "joined") follow(session);
    tell();
}

} // namespace baander::client
