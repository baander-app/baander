#pragma once

#include "baander/client/auth/member_store.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/member_done.h"
#include "baander/client/members/member_live_sessions.h"

#include <optional>
#include <string>

namespace baander::client {

/**
 * The member who uses a shared device now. The next one takes over when the one before is released, so
 * that nothing they started goes on for somebody else.
 */
class ActiveMember
{
public:
    /** Without live sessions there is nothing to release. */
    ActiveMember(Loop &loop, MemberStore &members, MemberLiveSessions *sessions);

    /** Empty while nobody was chosen, and after the member has gone. */
    const std::string &id() const { return id_; }
    std::optional<Member> member() const { return members_.find(id_); }

    /** Why this member cannot take over now. */
    std::optional<Failure> refusal(const std::string &memberId) const;
    /** When nobody has to be released the member changes during this call, but `done` still follows later. */
    void switchTo(const std::string &memberId, MemberDone done);
    /** Releases the member, and nobody uses the device then. */
    void leave(MemberDone done);
    /**
     * Nobody uses the device any more, at once: there is nothing to release, because the sessions are ending. A switch
     * that is under way comes to nothing.
     */
    void vacate();
    /** The member before is being released. */
    bool isSwitching() const { return switching_; }

    Signal<> changed;
    /** The switch came to nothing, so the member before goes on. */
    Signal<> stayed;

private:
    /** An empty id is for nobody. */
    void follow(const std::string &memberId, MemberDone done);
    void released(const std::string &memberId, const std::optional<Failure> &failure, const MemberDone &done);

    Loop &loop_;
    MemberStore &members_;
    MemberLiveSessions *sessions_;
    std::string id_;
    bool switching_ = false;
    /** The device was given up since the switch began. */
    bool isGivenUp_ = false;
    Scope scope_;
};

} // namespace baander::client
