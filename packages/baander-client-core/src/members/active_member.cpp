#include "baander/client/members/active_member.h"

#include <utility>

namespace baander::client {

namespace {

Failure leaving()
{
    return failure("member_leaving", "The member is already being released.");
}

} // namespace

ActiveMember::ActiveMember(Loop &loop, MemberStore &members, MemberLiveSessions *sessions)
    : loop_(loop), members_(members), sessions_(sessions)
{
    scope_.connect(members_.changed, [this] {
        if (!members_.find(id_)) change(id_, {}, changed);
    });
}

std::optional<Failure> ActiveMember::refusal(const std::string &memberId) const
{
    const auto member = members_.find(memberId);
    if (!member) return failure("member_not_found", "The member entry does not exist.");
    if (member->needsApproval) return failure("approval_needed", "This member needs to approve the box again.");
    if (switching_) return leaving();
    return std::nullopt;
}

void ActiveMember::switchTo(const std::string &memberId, MemberDone done)
{
    if (const auto refused = refusal(memberId)) return answerLater(loop_, scope_, std::move(done), refused);
    follow(memberId, std::move(done));
}

void ActiveMember::leave(MemberDone done)
{
    if (switching_) return answerLater(loop_, scope_, std::move(done), leaving());
    follow({}, std::move(done));
}

void ActiveMember::vacate()
{
    isGivenUp_ = switching_;
    change(id_, {}, changed);
}

void ActiveMember::follow(const std::string &memberId, MemberDone done)
{
    if (id_ == memberId || sessions_ == nullptr || !sessions_->find(id_)) {
        answerLater(loop_, scope_, std::move(done));
        return change(id_, memberId, changed);
    }
    switching_ = true;
    sessions_->leave(id_, scope_.callback([this, memberId, done = std::move(done)](const std::optional<Failure> &failure) {
        released(memberId, failure, done);
    }));
}

void ActiveMember::released(const std::string &memberId, const std::optional<Failure> &failure, const MemberDone &done)
{
    switching_ = false;
    std::optional<Failure> refused = failure;
    if (std::exchange(isGivenUp_, false)) refused = leaving();
    else if (!failure && !memberId.empty()) refused = refusal(memberId);
    // A listener may destroy this.
    if (refused) stayed();
    else change(id_, memberId, changed);
    if (done) done(refused);
}

} // namespace baander::client
