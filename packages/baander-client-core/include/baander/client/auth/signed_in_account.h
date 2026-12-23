#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/signal.h"

#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** An account as its server describes it to itself. */
struct Account
{
    /** The public id. */
    std::string id;
    std::string name;
    std::string email;
    std::vector<std::string> roles;
    bool guest = false;
    bool hasPassword = false;
    bool totpEnabled = false;
    /** Empty until the email address is verified. */
    std::string emailVerifiedAt;
    /** The server refuses the account everything but its own profile until the address is verified. */
    bool awaitsVerification = false;
    /** The address that replaces the email once it is verified. */
    std::string pendingEmail;
    std::string guestExpiresAt;

    bool hasRole(std::string_view role) const;
    bool isSuperAdmin() const { return hasRole("ROLE_SUPER_ADMIN"); }
    bool isAdmin() const { return hasRole("ROLE_ADMIN") || isSuperAdmin(); }

    friend bool operator==(const Account &, const Account &) = default;
};

/** The account whose data a client shows and changes: that of its one person, or a member's of a shared device. */
class SignedInAccount
{
public:
    virtual ~SignedInAccount() = default;

    /** Sends as the signed-in account. */
    virtual ApiClient &api() = 0;
    virtual bool isAuthenticated() const = 0;
    virtual const Account &account() const = 0;
    /** Reads the account again, after a change that the server has accepted. */
    virtual void refreshProfile() = 0;

    /** Also when another account takes the place of the one that is signed in. */
    Signal<> authenticatedChanged;
    /** Comes before `authenticatedChanged` when an account signs in. */
    Signal<> profileChanged;
};

} // namespace baander::client
