#pragma once

#include "baander/client/app/device_player.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/base/scope.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/members/offline_report_queue.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <optional>
#include <string>

namespace baander::client {

/**
 * Has the player of an app play for the person who is signed in, and for nobody before and after that.
 *
 * What they watched and played and the server has yet to hear waits in the private entry `reports.json`, which names
 * their account and outlives the app. It is sent only while they are signed in, so also after a sign-in that the
 * server ended. It goes when they sign out or when another account signs in.
 */
class PersonalPlayer
{
public:
    /** All of them outlive it. */
    PersonalPlayer(DevicePlayer &player, AccountSession &account, LiveSocket &socket, LiveUpdates &updates, Storage &storage, Log &log);

    /** The device has another connection, over which the reports that wait go out. */
    void networkChanged();

private:
    void useAccount();
    /** The account by its server and its user, empty for nobody and before the user is known. */
    std::string signedInAs() const;
    void openReports(const std::string &account);

    DevicePlayer &player_;
    AccountSession &account_;
    LiveSocket &socket_;
    Storage &storage_;
    Log &log_;
    std::string reportsOf_;
    std::optional<OfflineReportQueue> reports_;
    Scope scope_;
};

} // namespace baander::client
