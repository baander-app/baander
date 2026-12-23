#include "baander/client/members/member_picker.h"

namespace baander::client {

MemberPicker::MemberPicker(MemberStore &members, PinStore &pins, ActiveMember &active) : members_(members), pins_(pins), active_(active)
{
    scope_.connect(members_.changed, [this] { changed(); });
    scope_.connect(pins_.changed, [this](const std::string &) { changed(); });
    scope_.connect(pins_.locked, [this](const std::string &) { changed(); });
    scope_.connect(active_.changed, [this] { changed(); });
}

std::vector<PickerEntry> MemberPicker::entries() const
{
    std::vector<PickerEntry> entries;
    for (const Member &member : members_.members()) {
        entries.push_back({
            .member = member,
            .hasPin = pins_.has(member.id),
            .isActive = member.id == active_.id(),
            .lockedFor = pins_.lockedFor(member.id),
        });
    }
    return entries;
}

PickAction MemberPicker::actionFor(std::string_view memberId) const
{
    const auto member = members_.find(memberId);
    if (!member) return PickAction::Missing;
    if (member->needsApproval) return PickAction::ApproveAgain;
    return pins_.has(memberId) ? PickAction::AskPin : PickAction::Select;
}

} // namespace baander::client
