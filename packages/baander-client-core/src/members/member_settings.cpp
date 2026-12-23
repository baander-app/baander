#include "baander/client/members/member_settings.h"

#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNobodySelected = "No member is selected.";

} // namespace

MemberSettings::MemberSettings(MemberStore &members, PinStore &pins, PinService &service)
    : members_(members), pins_(pins), service_(service)
{
    scope_.connect(members_.changed, [this] {
        if (!member()) memberId_.clear();
        changed();
    });
    scope_.connect(pins_.changed, [this](const std::string &memberId) {
        if (memberId == memberId_) changed();
    });
}

void MemberSettings::select(const std::string &memberId)
{
    if (memberId_ == memberId) return;
    memberId_ = memberId;
    message_.clear();
    changed();
}

bool MemberSettings::changePin(std::string_view current, std::string_view next)
{
    if (memberId_.empty()) {
        say(kNobodySelected);
        return false;
    }
    // A listener of the PINs may destroy this.
    auto tell = scope_.callback([this](const std::string &message) { say(message); });
    const PinResult result = pins_.change(memberId_, current, next);
    tell(result.message);
    return result.ok();
}

void MemberSettings::clearPin()
{
    if (memberId_.empty()) return say(kNobodySelected);
    if (clearing_) return;
    if (const auto refused = service_.refusal(memberId_)) return say(refused->message);
    clearing_ = true;
    message_.clear();
    auto begin = scope_.callback([this, memberId = memberId_] {
        service_.clear(memberId, scope_.callback([this](const std::optional<Failure> &failure) {
            clearing_ = false;
            auto tell = scope_.callback([this, &failure] { pinCleared(failure); });
            say(failure ? failure->message : std::string());
            tell();
        }));
    });
    changed();
    begin();
}

void MemberSettings::say(std::string message)
{
    message_ = std::move(message);
    changed();
}

} // namespace baander::client
