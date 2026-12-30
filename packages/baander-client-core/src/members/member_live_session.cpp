#include "baander/client/members/member_live_session.h"

#include <algorithm>
#include <optional>
#include <utility>

namespace baander::client {

MemberLiveSession::MemberLiveSession(Loop &loop, WebSocket &webSocket, std::unique_ptr<MemberApi> api, PlaybackDevice device)
    : loop_(loop)
    , api_(std::move(api))
    , socket_(loop, api_->client(), webSocket)
    , endpoint_(loop)
    , reports_(api_->client(), [this] { return phase_ == Phase::Live && endpoint_.isRegistered(); })
    , updates_(loop, api_->client(), socket_)
    , plays_(!device.capabilities.empty())
    , deadline_(loop, [this] { phase_ == Phase::Stopping ? release() : registerAgain(); })
{
    endpoint_.configure(std::move(device), loop.uuid());
    scope_.connect(endpoint_.registered, [this] { endpointRegistered(); });
    scope_.connect(endpoint_.snapshotChanged, [this] { followStop(); });
    scope_.connect(endpoint_.failed, [this](const std::string &message) { failed(message); });
    scope_.connect(endpoint_.controlRefused, [this](const std::string &request) {
        if (phase_ == Phase::Stopping && request == stopRequest_) release();
    });
    scope_.connect(socket_.failed, [this](const std::string &message) { failed(message); });
    scope_.connect(api_->signInEnded, [this] {
        auto tell = scope_.callback([this] { failed("The member's sign-in ended; approve the box again."); });
        disconnect();
        tell();
    });
}

void MemberLiveSession::setPlayer(PlaybackAdapter *player)
{
    player_ = player;
    endpoint_.setAdapter(player);
}

void MemberLiveSession::start()
{
    // A registration that overtakes the report of the end would be closed by it.
    if (phase_ == Phase::Ending) startsAgain_ = true;
    if (phase_ != Phase::Over) return;
    phase_ = Phase::Live;
    if (plays_) {
        endpoint_.attach(api_->client(), socket_);
        socket_.start();
    }
    if (listening_) updates_.start();
}

void MemberLiveSession::setListening(bool listening)
{
    listening_ = listening;
    if (phase_ == Phase::Ending || phase_ == Phase::Over) return;
    if (listening) updates_.start();
    else if (!plays_) updates_.stop();
}

bool MemberLiveSession::playsHere() const
{
    return endpoint_.ownsIncarnation(endpoint_.snapshot()["activeIncarnationId"].string());
}

void MemberLiveSession::endpointRegistered()
{
    const bool released = phase_ == Phase::Registering;
    if (released) {
        deadline_.stop();
        phase_ = Phase::Live;
    }
    reports_.flush();
    if (released) finish();
}

// Releasing the member

void MemberLiveSession::leave(MemberDone done)
{
    if (phase_ == Phase::Over || phase_ == Phase::Ending) {
        return answerLater(loop_, scope_, std::move(done), failure("shutting_down", "The box is shutting down."));
    }
    if (phase_ != Phase::Live) {
        return answerLater(loop_, scope_, std::move(done), failure("member_leaving", "The member is already being released."));
    }
    done_ = std::move(done);
    if (!plays_) {
        phase_ = Phase::Closing;
        return steps_.post(loop_, [this] {
            phase_ = Phase::Live;
            finish();
        });
    }
    phase_ = Phase::Stopping;
    stopRevision_ = -1;
    stopRequest_ = endpoint_.sendControlStop();
    if (stopRequest_.empty()) release();
    else deadline_.start(kStopAnswer);
}

void MemberLiveSession::followStop()
{
    if (phase_ != Phase::Stopping) return;
    const Json &session = endpoint_.snapshot();
    // A member who plays nothing here gets the outcome at once, because there is nothing to stop.
    const Json &result = session["requestResult"];
    const bool answered = result["requestId"].string() == stopRequest_ && !result["outcome"].string().empty();
    for (const Json &command : session["commands"].items()) {
        if (command["type"].string() == "stop" && command["incarnationId"].string() == endpoint_.endpoint().incarnationId) {
            stopRevision_ = std::max(stopRevision_, command["revision"].integer());
        }
    }
    // The acknowledged stop moves the session on.
    if (answered || (stopRevision_ >= 0 && endpoint_.revision() > stopRevision_)) release();
}

void MemberLiveSession::release()
{
    phase_ = Phase::Closing;
    deadline_.stop();
    silenceAndClose([this] { registerAgain(); });
}

void MemberLiveSession::registerAgain()
{
    const bool hasWaited = std::exchange(phase_, Phase::Registering) == Phase::Registering;
    // The report ended the registration, and an endpoint that has none asks again after a refusal.
    endpoint_.handleSocketClosed();
    if (!socket_.isConnected()) {
        // The next connection registers by itself, however late it comes.
        if (!hasWaited) return deadline_.start(kConnection);
        phase_ = Phase::Live;
        return finish();
    }
    endpoint_.sendRegistration();
    if (endpoint_.isRegistrationPending()) return deadline_.start(kRegistrationAnswer);
    phase_ = Phase::Live;
    finish(failure("not_registered", "The fresh endpoint registration could not be sent."));
}

void MemberLiveSession::silenceAndClose(std::function<void()> then)
{
    auto close = steps_.callback([this, then = std::move(then)](const PlaybackOutcome &stopped) {
        std::optional<double> position;
        // The player of the device may be at another member's media.
        if (stopped && playsHere()) position = stopped->position;
        endpoint_.close(position, steps_.callback([then](bool) { then(); }));
    });
    if (player_ != nullptr) player_->stop(std::move(close));
    else close(std::unexpected(std::string()));
}

// Ending

void MemberLiveSession::shutDown(std::function<void()> done)
{
    if (phase_ == Phase::Over) {
        if (done) scope_.post(loop_, std::move(done));
        return;
    }
    if (phase_ == Phase::Ending) {
        startsAgain_ = false;
        done_ = [first = std::exchange(done_, nullptr), done = std::move(done)](const auto &failure) {
            if (first) first(failure);
            if (done) done();
        };
        return;
    }
    answerLater(loop_, scope_, std::exchange(done_, nullptr), failure("shutting_down", "The box is shutting down."));
    phase_ = Phase::Ending;
    if (done) done_ = [done = std::move(done)](const auto &) { done(); };
    deadline_.stop();
    steps_.restart();
    endpoint_.stopRegistering();
    silenceAndClose([this] {
        phase_ = Phase::Over;
        auto next = scope_.callback([this] {
            if (std::exchange(startsAgain_, false)) start();
            finish();
        });
        disconnect();
        next();
    });
}

void MemberLiveSession::end()
{
    const bool playing = phase_ == Phase::Stopping || phase_ == Phase::Closing;
    PlaybackAdapter *const player = playing ? player_ : nullptr;
    phase_ = Phase::Over;
    startsAgain_ = false;
    deadline_.stop();
    steps_.restart();
    endpoint_.stopRegistering();
    reports_.leaveSending();
    // This goes on without the session, which may be destroyed next.
    const auto answer = [&loop = loop_, done = std::exchange(done_, nullptr)] {
        if (done) loop.post([done] { done({}); });
    };
    disconnect();
    if (player != nullptr) player->stop([answer](const PlaybackOutcome &) { answer(); });
    else answer();
}

void MemberLiveSession::disconnect()
{
    socket_.stop();
    endpoint_.handleSocketClosed();
    updates_.stop();
}

void MemberLiveSession::finish(const std::optional<Failure> &failure)
{
    // Whoever waits may destroy this.
    if (const MemberDone done = std::exchange(done_, nullptr)) done(failure);
}

} // namespace baander::client
