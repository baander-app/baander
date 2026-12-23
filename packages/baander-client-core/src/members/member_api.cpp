#include "baander/client/members/member_api.h"

#include <utility>

namespace baander::client {

std::expected<std::unique_ptr<MemberApi>, Failure> MemberApi::open(const MemberAccess &access, const std::string &memberId, const Url &server)
{
    auto member = access.members.find(memberId);
    if (!member) return std::unexpected(failure("member_not_found", "The member entry does not exist."));
    auto key = access.keys.load(member->key);
    if (!key) {
        return std::unexpected(failure("key_failed", key.error().empty() ? "Could not load the member's key." : key.error()));
    }
    auto tokens = access.members.loadTokens(memberId);
    if (!tokens) return std::unexpected(failure("signed_out", tokens.error()));

    std::unique_ptr<MemberApi> api(new MemberApi(access, std::move(*member)));
    api->client_.setServer(server);
    api->client_.setOAuthClient(access.oauthClient);
    api->client_.setKey(std::move(*key));
    api->client_.setTokens(std::move(*tokens));
    return api;
}

MemberApi::MemberApi(const MemberAccess &access, Member member)
    : members_(access.members), log_(access.log), member_(std::move(member)), client_(access.loop, access.http)
{
    scope_.connect(client_.tokensChanged, [this] {
        if (!isCurrent()) return;
        if (const auto saved = members_.saveTokens(member_.id, client_.tokens()); !saved) {
            log_.warning("Could not store a member's new tokens: " + saved.error());
        }
    });
    scope_.connect(client_.refreshRejected, [this](const std::string &code, const std::string &) {
        if (code != "invalid_grant" || !isCurrent()) return;
        auto tell = scope_.callback([this] { signInEnded(); });
        // A listener of the store may destroy this.
        if (const auto marked = members_.setNeedsApproval(std::string(member_.id), true); !marked) {
            log_.warning("Could not store that a sign-in has ended: " + marked.error());
        }
        tell();
    });
}

bool MemberApi::isCurrent() const
{
    const auto stored = members_.find(member_.id);
    return stored && stored->key == member_.key;
}

} // namespace baander::client
