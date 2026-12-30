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

/** What a member sent or was at, in a sentence. */
struct Words
{
    const char *sent;
    const char *own;
};

Words wordsFor(const Json &media)
{
    const std::string kind = media["kind"].string();
    if (kind == "spoken") return {.sent = "an audiobook or a podcast", .own = "audiobook or podcast"};
    if (kind != "video") return {.sent = "music", .own = "music"};
    if (media["viewing"]["titleKind"].string() == "movie") return {.sent = "a movie", .own = "movie"};
    return {.sent = "a video", .own = "video"};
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
        auto next = scope_.callback([this] { checkPin(); });
        if (send_ && send_->member == memberId) lapse();
        next();
    });
    scope_.connect(members_.changed, [this] {
        if (!failure_ || !failure_->interrupted || isSignedIn(members_.find(failure_->interrupted->member))) return;
        failure_->interrupted.reset();
        failureChanged();
    });
    scope_.connect(active_.changed, [this] {
        if (unverified_ != active_.id()) unverified_.clear();
        auto next = scope_.callback([this] { checkPin(); });
        if (active_.id().empty()) forget();
        next();
    });
    scope_.connect(active_.stayed, [this] { checkPin(); });
    scope_.connect(pins_.changed, [this](const std::string &) { checkPin(); });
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
    const auto check = [this] { checkPin(); };
    scope_.connect(endpoint.snapshotChanged, [this, memberId, &endpoint] {
        auto next = scope_.callback([this] { checkPin(); });
        if (send_ && send_->member == memberId && endpoint.revision() > send_->revision) lapse();
        next();
    });
    scope_.connect(endpoint.registered, check);
    scope_.connect(endpoint.socketClosed, check);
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
    send_ = Send{
        .member = sender.id,
        .name = name,
        .commandId = command.id,
        .revision = command.revision,
        .expiresAt = command.expiresAt,
        .message = name + " sent " + wordsFor(command.payload["media"]).sent + " to this TV.",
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
    step([this] { dismissFailure(); });
    step([this, &memberId, &answer] {
        const std::string starter = group_.contains(memberId) ? group_.starter() : std::string();
        if (active_.id() == memberId && (starter.empty() || starter == memberId)) return answer(kGoOn);
        // The members of a group entered their PINs when it began.
        const bool withoutPin = starter.empty();
        handOver(memberId, starter, scope_.callback([this, memberId, withoutPin, answer](const std::optional<Failure> &failure) {
            // Somebody at the device may have picked another member meanwhile.
            if (failure || active_.id() != memberId) return answer(kUnknown);
            if (withoutPin) unverified_ = memberId;
            auto goOn = scope_.callback([this, answer] {
                answer(kGoOn);
                checkPin();
            });
            group_.setStarter(memberId);
            goOn();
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
            auto check = scope_.callback([this] { checkPin(); });
            answer(kGoOn);
            check();
        }));
    });
    step([this] { questionChanged(); });
    step([this] { dismissFailure(); });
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
    auto next = scope_.callback([this] { checkPin(); });
    failureChanged();
    next();
}

std::optional<InterruptedPlayback> SendArbitrator::playbackOf(const std::string &memberId) const
{
    const auto member = members_.find(memberId);
    auto playing = playingOf(memberId);
    if (!member || !playing) return std::nullopt;
    playing->position = std::max(0.0, playing->position);
    const std::string &name = member->shownName();
    std::string resumeText = "Resume " + name + "'s " + wordsFor(playing->media).own;
    return InterruptedPlayback{.member = memberId, .name = name, .playing = *std::move(playing), .resumeText = std::move(resumeText),
                               .owesPin = unverified_ == memberId};
}

std::optional<PlayingMedia> SendArbitrator::playingOf(const std::string &memberId) const
{
    if (playing_) return playing_();
    const auto session = sessions_.find(memberId);
    if (!session || session->player() == nullptr) return std::nullopt;
    const Json &media = session->endpoint().snapshot()["media"];
    const PlaybackObservation seen = session->player()->observe();
    if (!media.isObject() || (seen.state != "playing" && seen.state != "paused")) return std::nullopt;
    return PlayingMedia{.media = media, .position = seen.position};
}

void SendArbitrator::forget()
{
    // Its `prepare` is refused without it, once the switch to the sender has come to nothing.
    if (send_ && send_->accepted) {
        deadline_.stop();
        send_.reset();
    }
    dismissFailure();
}

void SendArbitrator::dismissFailure()
{
    auto next = scope_.callback([this] { checkPin(); });
    change(failure_, std::nullopt, failureChanged);
    next();
}

bool SendArbitrator::resume()
{
    if (!failure_ || !failure_->interrupted) {
        dismissFailure();
        return false;
    }
    auto dismiss = scope_.callback([this] { dismissFailure(); });
    active_.switchTo(failure_->interrupted->member, scope_.callback([this, playback = *failure_->interrupted](const std::optional<Failure> &failure) {
        if (failure) return;
        if (playback.owesPin && active_.id() == playback.member) unverified_ = playback.member;
        auto check = scope_.callback([this] { checkPin(); });
        resumed(playback);
        check();
    }));
    dismiss();
    return true;
}

// The PIN of a member who came in by a send

void SendArbitrator::setPlayerOpen(bool open)
{
    playerOpen_ = open;
    checkPin();
}

bool SendArbitrator::isStarting() const
{
    const auto session = sessions_.find(unverified_);
    if (!session || !session->endpoint().isRegistered()) return false;
    const PlaybackEndpointClient &endpoint = session->endpoint();
    return endpoint.ownsIncarnation(endpoint.snapshot()["transfer"]["targetIncarnationId"].string());
}

void SendArbitrator::checkPin()
{
    const auto member = unverified_.empty() ? std::nullopt : members_.find(unverified_);
    const bool only = member && pins_.has(unverified_);
    // A failure covers the pages too, and may give the device back to somebody else, as a switch under way does.
    const bool isUncovered = !playerOpen_ && !failure_ && !isStarting() && !active_.isSwitching();
    std::optional<DuePin> due;
    if (only && (leaving_ || isUncovered)) {
        due = pin_ && pin_->member == unverified_ ? pin_ : DuePin{.member = unverified_, .name = member->shownName(), .message = {}};
    }
    if (!due) leaving_ = false;
    if (only == onlyPlayer_ && due == pin_) return;
    onlyPlayer_ = only;
    pin_ = std::move(due);
    pinChanged();
}

bool SendArbitrator::leavePlayer()
{
    if (!onlyPlayer_) return true;
    leaving_ = true;
    checkPin();
    return false;
}

bool SendArbitrator::enterPin(std::string_view pin)
{
    if (!pin_) return false;
    const PinResult result = pins_.check(pin_->member, pin);
    if (result.ok()) {
        unverified_.clear();
        checkPin();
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
    if (!pin_) return;
    leaving_ = false;
    if (playerOpen_) checkPin();
    else active_.leave({});
}

void SendArbitrator::memberPicked(std::string_view memberId)
{
    if (unverified_ != memberId) return;
    unverified_.clear();
    checkPin();
}

} // namespace baander::client
