#pragma once

#include "baander/client/auth/member_store.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/active_member.h"
#include "baander/client/members/pin_store.h"

#include <string_view>
#include <vector>

namespace baander::client {

/** One member as the choice of who uses the device shows them. */
struct PickerEntry
{
    Member member;
    bool hasPin = false;
    bool isActive = false;
    /** 0 when a PIN may be tried. */
    seconds lockedFor{0};

    friend bool operator==(const PickerEntry &, const PickerEntry &) = default;
};

/** What choosing a member asks for. */
enum class PickAction { Select, AskPin, ApproveAgain, Missing };

/** The choice of who uses a shared device. */
class MemberPicker
{
public:
    MemberPicker(MemberStore &members, PinStore &pins, ActiveMember &active);

    std::vector<PickerEntry> entries() const;
    /** Another approval comes before the PIN, because without one there is nothing to unlock. */
    PickAction actionFor(std::string_view memberId) const;

    Signal<> changed;

private:
    MemberStore &members_;
    PinStore &pins_;
    ActiveMember &active_;
    Scope scope_;
};

} // namespace baander::client
