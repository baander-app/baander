#include "baander/client/playback/encoded_session.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

using SignAnswer = std::expected<SignedStream, SignRefusal>;

constexpr int kGone = 410;
constexpr int kNotFound = 404;

/** The server is busy or cannot be reached, so the same request may work a moment later. */
bool isTransient(int status)
{
    constexpr std::array kStatuses{0, 502, 503, 504};
    return std::ranges::contains(kStatuses, status);
}

/** Whether the server ended the session for a reason that another session would not have. */
bool isExpiry(const Failure &failure)
{
    return failure.status == kNotFound || (failure.status == kGone && failure.reason != "failed" && failure.reason != "cancelled");
}

} // namespace

EncodedSession::EncodedSession(Loop &loop, Events events)
    : loop_(loop)
    , events_(std::move(events))
    , poll_(loop, [this] { sign(); })
    , heartbeat_(loop, [this] { sendHeartbeat(); })
{
}

void EncodedSession::setApiClient(ApiClient *api)
{
    if (api_ == api) return;
    api_ = nullptr;
    release();
    api_ = api;
    // A client that is gone answers nothing any more.
    releases_.restart();
    if (std::exchange(releasing_, 0) > 0 && events_.released) events_.released();
}

void EncodedSession::open(StreamSignRequest request)
{
    release();
    if (api_ == nullptr) return;
    request_ = std::move(request);
    deadline_ = loop_.now() + kReadyTimeout;
    sign();
}

void EncodedSession::moveTo(double position, bool paused)
{
    if (!request_) return;
    request_->position = position;
    request_->paused = paused;
    if (moving_) return;
    if (isRunning()) move();
    else movePending_ = true;
}

void EncodedSession::setPaused(bool paused, double position)
{
    if (!request_) return;
    request_->position = position;
    request_->paused = paused;
    if (isRunning()) sendControl(paused ? "pause" : "resume", position, false, [](const ApiAnswer &) {});
}

void EncodedSession::release()
{
    poll_.stop();
    heartbeat_.stop();
    preparation_.restart();
    heartbeats_.restart();
    request_.reset();
    jobIds_.clear();
    movePending_ = false;
    moving_ = false;
    proven_ = false;
    const std::string sessionId = std::exchange(sessionId_, {});
    const bool opening = std::exchange(opening_, false);
    if (api_ == nullptr || (sessionId.empty() && !opening)) return;
    ++releasing_;
    if (!opening) endAtServer(sessionId);
}

void EncodedSession::openedTooLate(const std::string &sessionId, const std::string &requestId)
{
    // The server ends all sessions of a request with any of them, so the present one ends this one too.
    const bool isOpenAgain = request_ && request_->requestId == requestId;
    if (sessionId.empty() || isOpenAgain) releaseAnswered();
    else endAtServer(sessionId);
}

void EncodedSession::endAtServer(const std::string &sessionId)
{
    api_->send(deleteRequest("/api/transcode/sessions/" + percentEncoded(sessionId)),
               releases_.callback([this](const ApiAnswer &) { releaseAnswered(); }));
}

void EncodedSession::releaseAnswered()
{
    if (--releasing_ == 0 && events_.released) events_.released();
}

void EncodedSession::sign()
{
    StreamSignRequest request = *request_;
    // A server that was too busy to open a session is asked to open one again.
    request.refresh = isRunning();
    request.jobIds = jobIds_;
    preparation_.restart();
    if (request.refresh) {
        signStream(loop_, *api_, request, preparation_.callback([this](const SignAnswer &answer) { signAnswered(answer); }));
        return;
    }
    movePending_ = false;
    opening_ = true;
    auto take = preparation_.callback([this](const SignAnswer &answer, bool &taken) {
        taken = true;
        opening_ = false;
        signAnswered(answer);
    });
    signStream(loop_, *api_, request, releases_.callback([this, take, requestId = request.requestId](const SignAnswer &answer) mutable {
        bool taken = false;
        take(answer, taken);
        if (!taken) openedTooLate(answer ? answer->sessionId : std::string(), requestId);
    }));
}

void EncodedSession::signAnswered(const std::expected<SignedStream, SignRefusal> &answer)
{
    if (!answer) return signRefused(answer.error());
    const SignedStream &stream = *answer;
    keep(stream);
    if (stream.status == "cancelled") return end(failure("playback_cancelled", "Playback was cancelled."));
    if (movePending_ && isRunning()) return move();
    if (stream.ready && !stream.url.empty()) {
        heartbeat_.repeat(kHeartbeatInterval);
        return events_.ready(stream);
    }
    if (!isRunning()) return end(failure("stream_not_prepared", "The encoded stream could not be prepared."));
    waitForNextSign(stream.preparationStage);
}

void EncodedSession::signRefused(const SignRefusal &refusal)
{
    if (isTransient(refusal.failure.status)) waitForNextSign(refusal.preparationStage, isOutage(refusal.failure));
    else end(refusal.failure);
}

void EncodedSession::keep(const SignedStream &stream)
{
    if (!stream.sessionId.empty()) sessionId_ = stream.sessionId;
    if (!stream.jobIds.empty()) jobIds_ = stream.jobIds;
}

void EncodedSession::waitForNextSign(const std::string &stage, bool outage)
{
    const bool preparesSubtitle = stage == "preparing_subtitles";
    if (preparesSubtitle) deadline_ = loop_.now() + kReadyTimeout;
    if (loop_.now() >= deadline_) return end(failure("start_timeout", "The server could not start this video in time."), outage);
    poll_.start(preparesSubtitle ? kSubtitlePollInterval : kPollInterval);
    events_.preparing(stage);
}

void EncodedSession::move()
{
    poll_.stop();
    preparation_.restart();
    movePending_ = false;
    moving_ = true;
    deadline_ = loop_.now() + kReadyTimeout;
    const double position = request_->position;
    sendControl("seek", position, true, preparation_.callback([this, position](const ApiAnswer &answer) { moveAnswered(answer, position); }));
}

void EncodedSession::moveAnswered(const ApiAnswer &answer, double sentPosition)
{
    moving_ = false;
    if (!answer.ok()) {
        const Failure refused = failureOf(answer, loop_.wallNow());
        return end(isExpiry(refused) ? refused : failure("seek_failed", "The playback position could not be changed."), isOutage(refused));
    }
    if (std::abs(request_->position - sentPosition) > 0.001) move();
    else sign();
}

void EncodedSession::sendHeartbeat()
{
    StreamSignRequest request = *request_;
    request.refresh = true;
    request.jobIds = jobIds_;
    signStream(loop_, *api_, request, heartbeats_.callback([this](const std::expected<SignedStream, SignRefusal> &answer) {
        if (answer) {
            keep(*answer);
            proven_ = true;
        } else if (answer.error().failure.status == kGone) {
            end(answer.error().failure);
        }
    }));
}

void EncodedSession::end(const Failure &reason, bool outage)
{
    const Failure failure = reason;
    const bool wasRunning = isRunning();
    const bool proven = proven_;
    release();
    if (wasRunning && isExpiry(failure)) events_.expired(failure, proven);
    else events_.failed(failure, outage);
}

void EncodedSession::sendControl(const char *action, double position, bool identified, ApiClient::Callback done)
{
    Json body = Json::object({{"position", std::max(0.0, position)}, {"action", action}});
    if (identified) body.set("requestId", loop_.uuid());
    api_->send(jsonRequest("POST", "/api/transcode/sessions/" + percentEncoded(sessionId_) + "/position", body), std::move(done));
}

} // namespace baander::client
