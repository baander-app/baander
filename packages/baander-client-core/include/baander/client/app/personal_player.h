#pragma once

#include "baander/client/app/device_player.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/base/scope.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"
#include "baander/client/members/account_reports.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <string>

namespace baander::client {

/**
 * Has the player of an app play for the person who is signed in, and for nobody before and after that.
 *
 * What they watched and played and the server has yet to hear waits in AccountReports. It is sent only while they are
 * signed in, so also after a sign-in that the server ended.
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

    DevicePlayer &player_;
    AccountSession &account_;
    LiveSocket &socket_;
    AccountReports reports_;
    Scope scope_;
};

} // namespace baander::client
