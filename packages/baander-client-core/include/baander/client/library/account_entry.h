#pragma once

#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/json.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <optional>
#include <string>

namespace baander::client {

/** What an account has chosen on this device, in an entry of the storage that no other account reads. */
class AccountEntry
{
public:
    /** The first three have to outlive it. `folder` holds the entries, and `what` names them in the log. */
    AccountEntry(Storage &storage, Log &log, SignedInAccount &account, std::string folder, std::string what)
        : storage_(storage), log_(log), account_(account), folder_(std::move(folder)), what_(std::move(what)) {}

    /** What is kept for the account that is signed in now, or null, at the first call and after another one has signed in. */
    std::optional<Json> another();
    /** Keeps it for the account of the last call of another(), and nothing while nobody is signed in. */
    void keep(const Json &value);

private:
    std::string name() const;

    Storage &storage_;
    Log &log_;
    SignedInAccount &account_;
    std::string folder_;
    std::string what_;
    /** The server and the user, nothing before the first call. */
    std::optional<std::string> owner_;
};

} // namespace baander::client
