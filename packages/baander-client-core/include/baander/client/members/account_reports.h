#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/members/offline_report_queue.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <functional>
#include <optional>
#include <string>

namespace baander::client {

/**
 * What the account of this app watched and heard and the server has yet to know. It waits in the private entry
 * `reports.json`, which names the account and outlives the app, and goes when they sign out or when another account
 * signs in.
 */
class AccountReports
{
public:
    /** Both have to outlive it. */
    AccountReports(Storage &storage, Log &log) : storage_(storage), log_(log) {}

    /** Null while there is no account. */
    OfflineReportQueue *queue() { return queue_ ? &*queue_ : nullptr; }
    /** The one that open() was given, empty without one. */
    const std::string &account() const { return account_; }

    /**
     * Takes the reports of this account, those that were kept for it included. They are sent only while `isSignedIn`,
     * because the API client is the one of whoever is signed in.
     */
    void open(const std::string &account, ApiClient &api, std::function<bool()> isSignedIn);
    /** Takes none any more and keeps those that wait. */
    void close();
    /** Sends what waits, as after another sign-in or once there is a connection. */
    void flush();
    /** The device has another connection, over which the reports that wait go out. */
    void networkChanged();
    /** Forgets the reports, because the person signs out. */
    void discard();

private:
    void save(const Json &waiting);

    Storage &storage_;
    Log &log_;
    std::string account_;
    std::optional<OfflineReportQueue> queue_;
};

} // namespace baander::client
