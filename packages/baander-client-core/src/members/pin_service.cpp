#include "baander/client/members/pin_service.h"

#include <utility>

namespace baander::client {

namespace {

Failure cancelled()
{
    return failure("cancelled", "The PIN clear approval was cancelled.");
}

} // namespace

PinService::PinService(Loop &loop, PinStore &pins, DeviceFlow &flow) : loop_(loop), pins_(pins), flow_(flow)
{
    scope_.connect(flow_.memberSignedIn, [this](const std::string &memberId) { signedIn(memberId); });
    scope_.connect(flow_.failed, [this](const std::string &message) { finish(failure("sign_in_failed", message)); });
    scope_.connect(flow_.subjectMismatch, [this](const auto &, const auto &, const auto &) {
        finish(failure("other_account", "A different account approved the sign-in."));
    });
    scope_.connect(flow_.stateChanged, [this] {
        // Otherwise the member's next sign-in, for whatever reason, would clear the PIN.
        if (flow_.state() == DeviceFlow::State::Idle) finish(cancelled());
    });
}

std::optional<Failure> PinService::refusal(const std::string &memberId) const
{
    if (!memberId_.empty()) return failure("approval_running", "Another PIN approval is already in progress.");
    if (!pins_.has(memberId)) return failure("no_pin", "This member has no PIN to clear.");
    return std::nullopt;
}

void PinService::clear(const std::string &memberId, MemberDone done)
{
    if (const auto refused = refusal(memberId)) return answerLater(loop_, scope_, std::move(done), refused);
    auto start = scope_.callback([this, memberId, done = std::move(done)] { begin(memberId, done); });
    // From here on the end of the sign-in is the end of this approval, so an earlier one ends first.
    flow_.cancel();
    start();
}

void PinService::begin(const std::string &memberId, const MemberDone &done)
{
    memberId_ = memberId;
    // The sign-in fails at once when there is no server or no key, still inside the call that asked.
    done_ = scope_.callback([this, done](const std::optional<Failure> &failure) { answerLater(loop_, scope_, done, failure); });
    auto start = scope_.callback([this, memberId, done] {
        if (memberId_ == memberId) flow_.startReapproval(memberId);
        if (memberId_ == memberId) done_ = done;
    });
    // A listener may cancel this or destroy it.
    approvalStarted(memberId);
    start();
}

void PinService::cancel()
{
    if (memberId_.empty()) return;
    // Whoever hears of the end may destroy this.
    auto end = scope_.callback([this] { finish(cancelled()); });
    flow_.cancel();
    end();
}

void PinService::signedIn(const std::string &memberId)
{
    if (memberId != memberId_) return finish(failure("other_member", "A different member signed in."));
    auto end = scope_.callback([this](const std::optional<Failure> &failure) { finish(failure); });
    const auto erased = pins_.erase(memberId);
    end(erased ? std::nullopt : std::optional(failure("pin_not_cleared", erased.error())));
}

void PinService::finish(const std::optional<Failure> &failure)
{
    if (memberId_.empty()) return;
    const std::string memberId = std::exchange(memberId_, {});
    const MemberDone done = std::exchange(done_, nullptr);
    approvalFinished(memberId, failure);
    if (done) done(failure);
}

} // namespace baander::client
