#include "baander/client/members/active_member.h"

#include <utility>

namespace baander::client {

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
    if (switching_) return failure("member_leaving", "The member is already being released.");
    return std::nullopt;
}

void ActiveMember::switchTo(const std::string &memberId, MemberDone done)
{
    if (const auto refused = refusal(memberId)) return answerLater(loop_, scope_, std::move(done), refused);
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
    const std::optional<Failure> refused = failure ? failure : refusal(memberId);
    // A listener may destroy this.
    if (!refused) change(id_, memberId, changed);
    if (done) done(refused);
}

} // namespace baander::client
