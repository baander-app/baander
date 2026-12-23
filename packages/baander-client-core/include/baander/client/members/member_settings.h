#pragma once

#include "baander/client/auth/member_store.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/pin_service.h"
#include "baander/client/members/pin_store.h"

#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** The settings of one member of a shared device: who they are, their PIN, and what went wrong with it. */
class MemberSettings
{
public:
    MemberSettings(MemberStore &members, PinStore &pins, PinService &service);

    /** An empty id closes the settings. */
    void select(const std::string &memberId);
    /** Empty when no member is selected, and after the selected one has gone. */
    const std::string &memberId() const { return memberId_; }
    std::optional<Member> member() const { return members_.find(memberId_); }
    /** Why the last step failed; the next one that does not clears it. */
    const std::string &message() const { return message_; }
    /** The member's approval to clear the PIN is awaited. */
    bool isClearingPin() const { return clearing_; }

    /** A member without a PIN needs no current one. */
    bool changePin(std::string_view current, std::string_view next);
    void clearPin();

    /** Any of the state above, or the member's PIN. */
    Signal<> changed;
    /** Why the PIN is still there, or nothing when it is cleared. */
    Signal<const std::optional<Failure> &> pinCleared;

private:
    void say(std::string message);

    MemberStore &members_;
    PinStore &pins_;
    PinService &service_;
    std::string memberId_;
    std::string message_;
    bool clearing_ = false;
    Scope scope_;
};

} // namespace baander::client
