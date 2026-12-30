#pragma once

#include "baander/client/auth/member_store.h"
#include "baander/client/auth/signed_in_account.h"

namespace baander::client {

/** The account of a member of a shared device, as they signed in there. */
class MemberAccount final : public SignedInAccount
{
public:
    /** The client has to outlive it. */
    MemberAccount(ApiClient &api, const Member &member) : api_(api)
    {
        account_.id = member.subject;
        account_.name = member.displayName;
    }

    ApiClient &api() override { return api_; }
    bool isAuthenticated() const override { return true; }
    const Account &account() const override { return account_; }
    /** The server lets no shared device change an account, so there is nothing new to read. */
    void refreshProfile() override {}

private:
    ApiClient &api_;
    Account account_;
};

} // namespace baander::client
