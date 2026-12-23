#pragma once

#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/members/member_api.h"
#include "baander/client/members/member_done.h"
#include "baander/client/members/pin_store.h"

#include <expected>
#include <functional>
#include <map>
#include <memory>
#include <string>
#include <utility>

namespace baander::client {

/** Signs the members of a shared device out. */
class MemberManager
{
public:
    explicit MemberManager(MemberAccess access) : access_(std::move(access)) {}

    void setServer(Url server) { server_ = std::move(server); }
    /** Where the members' PINs are, for an app that has some. */
    void setPinStore(PinStore *pins) { pins_ = pins; }

    /**
     * Ends the member's sign-in at the server and then removes their key, PIN, tokens and entry. While
     * the server cannot do that the member stays. One whose key or tokens are gone has nothing left that
     * could be used, and is removed without asking the server.
     */
    void remove(const std::string &memberId, MemberDone done);

    Signal<const std::string &> removed;

private:
    void revoked(const Member &member, const ApiAnswer &answer, const MemberDone &done);
    std::expected<void, std::string> removeStored(const Member &member);

    MemberAccess access_;
    Url server_;
    PinStore *pins_ = nullptr;
    /** The members whose sign-in is being ended. */
    std::map<std::string, std::unique_ptr<MemberApi>, std::less<>> leaving_;
    Scope scope_;
};

} // namespace baander::client
