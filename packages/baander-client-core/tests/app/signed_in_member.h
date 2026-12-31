#pragma once

#include "baander/client/auth/signed_in_account.h"

#include <string>
#include <utility>

namespace baander::client::test {

/** The member behind an API client, for names that keep something for each account. */
struct SignedInMember final : SignedInAccount
{
    explicit SignedInMember(ApiClient &client) : client_(client) { account_.id = "user_anna"; }

    ApiClient &api() override { return client_; }
    bool isAuthenticated() const override { return signedIn; }
    const Account &account() const override { return account_; }
    void refreshProfile() override {}
    void become(std::string id) { account_.id = std::move(id); }

    bool signedIn = true;

private:
    ApiClient &client_;
    Account account_;
};

} // namespace baander::client::test
