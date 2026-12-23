#include "baander/client/members/send_arbitrator.h"

#include <algorithm>
#include <chrono>
#include <utility>

namespace baander::client {

namespace {

constexpr std::string_view kBusy = "destination_busy";
constexpr std::string_view kDeclined = "declined_at_destination";
constexpr std::string_view kUnknown = "unknown";
/** The gate's answer that lets a `prepare` go on. */
constexpr std::string_view kGoOn;

bool isVideo(const Json &media)
{
    return media["kind"].string() == "video";
}

bool isSignedIn(const std::optional<Member> &member)
{
    return member && !member->needsApproval;
}

} // namespace

SendArbitrator::SendArbitrator(Loop &loop, MemberStore &members, ActiveMember &active, MemberLiveSessions &sessions, PinStore &pins,
                               WatchTogether &group)
    : loop_(loop)
    , members_(members)
    , active_(active)
    , sessions_(sessions)
    , pins_(pins)
    , group_(group)
    , deadline_(loop, [this] { if (!decline()) lapse(); })
    , tick_(loop, [this] { questionChanged(); })
{
    for (const auto &session : sessions_.all()) follow(session->member().id);
    scope_.connect(sessions_.started, [this](const std::string &memberId) { follow(memberId); });
    scope_.connect(sessions_.ended, [this](const std::string &memberId) {
        if (send_ && send_->member == memberId) lapse();
    });
    scope_.connect(members_.changed, [this] {
        if (!failure_ || !failure_->interrupted || isSignedIn(members_.find(failure_->interrupted->member))) return;
        failure_->interrupted.reset();
        failureChanged();
    });
    scope_.connect(active_.changed, [this] {
        if (unverified_ == active_.id()) return;
        unverified_.clear();
        change(pin_, std::nullopt, pinChanged);
    });
}

void SendArbitrator::follow(const std::string &memberId)
{
    const auto session = sessions_.find(memberId);
    if (!session) return;
    PlaybackEndpointClient &endpoint = session->endpoint();
    endpoint.setPrepareGate(scope_.callback([this, memberId](const PlaybackCommand &command, Answer answer) {
        receive(memberId, command, std::move(answer));
    }));
    const auto isAccepted = [this, memberId](const std::string &commandId) {
        return send_ && send_->accepted && send_->member == memberId && send_->commandId == commandId;
    };
    scope_.connect(endpoint.commandAcknowledged, [this, isAccepted](const std::string &commandId, const Json &) {
        if (!isAccepted(commandId)) return;
        deadline_.stop();
        send_.reset();
    });
    scope_.connect(endpoint.commandRejected, [this, isAccepted](const std::string &commandId, const std::string &reason) {
        if (isAccepted(commandId)) fail(reason);
    });
    scope_.connect(endpoint.snapshotChanged, [this, memberId, &endpoint] {
        if (send_ && send_->member == memberId && endpoint.revision() > send_->revision) lapse();
    });
}

void SendArbitrator::setReceiving(bool receiving)
{
    receiving_ = receiving;
    if (!receiving) refuse(kBusy);
}

// A send arrives

void SendArbitrator::receive(const std::string &memberId, const PlaybackCommand &command, Answer answer)
{
    if (!receiving_ || send_) return answer(kBusy);
    const auto sender = members_.find(memberId);
    if (!isSignedIn(sender)) return answer(kUnknown);
    const bool asks = !active_.id().empty() && active_.id() != memberId && !group_.contains(memberId);
    if (asks) ask(*sender, command, std::move(answer));
    else letIn(memberId, answer);
}

void SendArbitrator::ask(const Member &sender, const PlaybackCommand &command, Answer answer)
{
    const std::string &name = sender.shownName();
    const char *what = isVideo(command.payload["media"]) ? "a movie" : "music";
    send_ = Send{
        .member = sender.id,
        .name = name,
        .commandId = command.id,
        .revision = command.revision,
        .expiresAt = command.expiresAt,
        .message = name + " sent " + what + " to this TV.",
        .answer = std::move(answer),
    };
    deadline_.start(kAnswerTime);
    tick_.repeat(seconds(1));
    auto announce = scope_.callback([this] { questionChanged(); });
    wanted();
    announce();
}

void SendArbitrator::letIn(const std::string &memberId, const Answer &answer)
{
    // A listener may destroy this or change who uses the device.
    auto step = scope_.callback([](const auto &work) { work(); });
    step([this] { wanted(); });
    step([this] { change(failure_, std::nullopt, failureChanged); });
    step([this, &memberId, &answer] {
        const std::string starter = group_.contains(memberId) ? group_.starter() : std::string();
        if (active_.id() == memberId && (starter.empty() || starter == memberId)) return answer(kGoOn);
        // The members of a group entered their PINs when it began.
        const bool withoutPin = starter.empty();
        handOver(memberId, starter, scope_.callback([this, memberId, withoutPin, answer](const std::optional<Failure> &failure) {
            // Somebody at the device may have picked another member meanwhile.
            if (failure || active_.id() != memberId) return answer(kUnknown);
            if (withoutPin) unverified_ = memberId;
            group_.setStarter(memberId);
            answer(kGoOn);
        }));
    });
}

void SendArbitrator::handOver(const std::string &memberId, const std::string &starter, MemberDone done)
{
    if (starter == memberId || starter == active_.id() || !sessions_.find(starter)) return active_.switchTo(memberId, std::move(done));
    sessions_.leave(starter, scope_.callback([this, memberId, done = std::move(done)](const std::optional<Failure> &failure) {
        if (failure) done(failure);
        else active_.switchTo(memberId, done);
    }));
}

// The question

std::optional<SendQuestion> SendArbitrator::question() const
{
    if (!send_ || send_->accepted) return std::nullopt;
    return SendQuestion{
        .member = send_->member,
        .name = send_->name,
        .title = "Switch to " + send_->name + "?",
        .message = send_->message,
        .left = std::chrono::ceil<seconds>(deadline_.remaining()),
    };
}

bool SendArbitrator::accept()
{
    if (!send_ || send_->accepted) return false;
    send_->accepted = true;
    send_->interrupted = playbackOf(active_.id());
    tick_.stop();
    deadline_.start(std::max(milliseconds(0), send_->expiresAt - loop_.wallNow()));

    auto step = scope_.callback([](const auto &work) { work(); });
    auto takeOver = scope_.callback([this, memberId = send_->member, answer = send_->answer, starter = group_.starter()] {
        handOver(memberId, starter, scope_.callback([this, memberId, answer](const std::optional<Failure> &failure) {
            if (failure || active_.id() != memberId) return answer(kUnknown);
            unverified_ = memberId;
            answer(kGoOn);
        }));
    });
    step([this] { questionChanged(); });
    step([this] { change(failure_, std::nullopt, failureChanged); });
    step([this] { group_.end(); });
    takeOver();
    return true;
}

bool SendArbitrator::decline()
{
    return refuse(kDeclined);
}

bool SendArbitrator::refuse(std::string_view reason)
{
    if (!send_ || send_->accepted) return false;
    const Answer answer = std::move(send_->answer);
    lapse();
    answer(reason);
    return true;
}

void SendArbitrator::lapse()
{
    if (send_->accepted) return fail(kUnknown);
    deadline_.stop();
    tick_.stop();
    send_.reset();
    questionChanged();
}

// A send that was let in and does not play

void SendArbitrator::fail(std::string_view reason)
{
    deadline_.stop();
    Send send = *std::exchange(send_, std::nullopt);
    if (send.interrupted && !isSignedIn(members_.find(send.interrupted->member))) send.interrupted.reset();
    failure_ = SendFailure{
        .name = send.name,
        .message = send.name + "'s send could not be played (" + std::string(reason) + ").",
        .interrupted = std::move(send.interrupted),
    };
    failureChanged();
}

std::optional<InterruptedPlayback> SendArbitrator::playbackOf(const std::string &memberId) const
{
    const auto member = members_.find(memberId);
    if (!member) return std::nullopt;
    InterruptedPlayback playback{.member = memberId, .name = member->shownName(), .media = {}, .resumeText = {}};
    if (const auto session = sessions_.find(memberId)) {
        const Json &snapshot = session->endpoint().snapshot();
        playback.media = snapshot["media"];
        playback.position = snapshot["position"].number();
        const PlaybackObservation seen = session->player() == nullptr ? PlaybackObservation{} : session->player()->observe();
        // It is ahead of what the server heard last.
        if (seen.state == "playing" || seen.state == "paused") playback.position = seen.position;
        playback.position = std::max(0.0, playback.position);
    }
    playback.resumeText = "Resume " + playback.name + "'s " + (isVideo(playback.media) ? "movie" : "music");
    return playback;
}

void SendArbitrator::dismissFailure()
{
    change(failure_, std::nullopt, failureChanged);
}

bool SendArbitrator::resume()
{
    if (!failure_ || !failure_->interrupted) {
        dismissFailure();
        return false;
    }
    auto giveBack = scope_.callback([this, playback = *failure_->interrupted] {
        active_.switchTo(playback.member, scope_.callback([this, playback](const std::optional<Failure> &failure) {
            if (!failure) resumed(playback);
        }));
    });
    dismissFailure();
    giveBack();
    return true;
}

// The PIN of a member who came in by a send

bool SendArbitrator::leavePlayer()
{
    const auto member = members_.find(unverified_);
    if (!member || !pins_.has(unverified_)) return true;
    change(pin_, DuePin{.member = unverified_, .name = member->shownName(), .message = {}}, pinChanged);
    return false;
}

bool SendArbitrator::enterPin(std::string_view pin)
{
    if (!pin_) return false;
    const PinResult result = pins_.check(pin_->member, pin);
    if (result.ok()) {
        unverified_.clear();
        change(pin_, std::nullopt, pinChanged);
        return true;
    }
    DuePin refused = *pin_;
    refused.message = result.message;
    refused.lockedFor = result.lockedFor;
    change(pin_, refused, pinChanged);
    return false;
}

void SendArbitrator::cancelPin()
{
    change(pin_, std::nullopt, pinChanged);
}

void SendArbitrator::memberPicked(std::string_view memberId)
{
    if (unverified_ != memberId) return;
    unverified_.clear();
    change(pin_, std::nullopt, pinChanged);
}

} // namespace baander::client
