#include "baander/client/members/member_manager.h"

#include <optional>
#include <utility>

namespace baander::client {

void MemberManager::remove(const std::string &memberId, MemberDone done)
{
    const auto refuse = [&](std::string code, std::string message) {
        answerLater(access_.loop, scope_, std::move(done), failure(std::move(code), std::move(message)));
    };
    const auto member = access_.members.find(memberId);
    if (!member || !access_.members.serves(server_)) return refuse("member_not_found", "The member entry does not exist.");
    if (leaving_.contains(memberId)) return refuse("member_leaving", "The member is already being signed out.");

    auto api = MemberApi::open(access_, memberId, server_);
    if (!api || (*api)->client().tokens().refreshToken.empty()) {
        if (const auto gone = removeStored(*member); !gone) return refuse("not_removed", gone.error());
        answerLater(access_.loop, scope_, std::move(done));
        return removed(member->id);
    }

    ApiClient &client = (*api)->client();
    leaving_.emplace(memberId, std::move(*api));
    client.send(jsonRequest("POST", "/api/oauth/revoke", Json::object({{"token", client.tokens().refreshToken}})),
                [this, member = *member, done = std::move(done)](const ApiAnswer &answer) { revoked(member, answer, done); });
}

void MemberManager::revoked(const Member &member, const ApiAnswer &answer, const MemberDone &done)
{
    leaving_.erase(member.id);
    std::optional<Failure> failed;
    const bool alreadyEnded = answer.status == 400 && answer.oauthError() == "invalid_grant";
    if (!answer.ok() && !alreadyEnded) {
        failed = failureOf(answer, access_.loop.wallNow());
    } else if (const auto gone = removeStored(member); !gone) {
        failed = failure("not_removed", gone.error());
    }
    // A listener may destroy this.
    if (!failed) removed(member.id);
    if (done) done(failed);
}

std::expected<void, std::string> MemberManager::removeStored(const Member &member)
{
    // The entry goes last: while it is there, a removal that stopped half way can be asked for again.
    if (auto key = access_.keys.remove(member.key); !key) return key;
    if (pins_ != nullptr) {
        if (auto pin = pins_->erase(member.id); !pin) return pin;
    }
    return access_.members.remove(member.id);
}

} // namespace baander::client
