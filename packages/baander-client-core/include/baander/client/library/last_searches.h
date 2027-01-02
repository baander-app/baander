#pragma once

#include "baander/client/auth/signed_in_account.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/account_entry.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <string>
#include <vector>

namespace baander::client {

/** What an account searched for in issues and books on this device, the last words first. */
class LastSearches
{
public:
    /** All of them have to outlive it. */
    LastSearches(Storage &storage, Log &log, SignedInAccount &account) : entry_(storage, log, account, "reader-searches", "The last searches in issues and books") {}

    /** Those of the account that is signed in now. */
    const std::vector<std::string> &words();
    /** Puts the words in front of the others, or nothing for an empty text. */
    void remember(const std::string &words);
    void forget();

    Signal<> changed;

private:
    void store();

    AccountEntry entry_;
    std::vector<std::string> words_;
};

} // namespace baander::client
