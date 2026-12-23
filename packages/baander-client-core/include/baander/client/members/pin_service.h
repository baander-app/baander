#pragma once

#include "baander/client/auth/device_flow.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/member_done.h"
#include "baander/client/members/pin_store.h"

#include <optional>
#include <string>

namespace baander::client {

/**
 * Clears a PIN that a member has forgotten. The member proves who they are by approving the device again
 * from their phone; while nobody has, or when somebody else does, the PIN stays.
 */
class PinService
{
public:
    /** The sign-in is the device's own, which other screens use too: what ends it ends the approval. */
    PinService(Loop &loop, PinStore &pins, DeviceFlow &flow);

    /** Why no approval can begin for this member now. */
    std::optional<Failure> refusal(const std::string &memberId) const;
    void clear(const std::string &memberId, MemberDone done);
    /** Ends the approval. Whoever waits for it hears so during this call. */
    void cancel();
    /** The member whose approval is awaited, empty for none. */
    const std::string &awaited() const { return memberId_; }

    Signal<const std::string &> approvalStarted;
    /** The member's id, and why the PIN is still there. */
    Signal<const std::string &, const std::optional<Failure> &> approvalFinished;

private:
    void begin(const std::string &memberId, const MemberDone &done);
    void signedIn(const std::string &memberId);
    void finish(const std::optional<Failure> &failure);

    Loop &loop_;
    PinStore &pins_;
    DeviceFlow &flow_;
    std::string memberId_;
    MemberDone done_;
    Scope scope_;
};

} // namespace baander::client
