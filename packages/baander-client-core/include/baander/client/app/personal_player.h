#pragma once

#include "baander/client/app/device_player.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/base/scope.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** Has the player of an app play for the person who is signed in, and for nobody before and after that. */
class PersonalPlayer
{
public:
    /** All of them outlive it. */
    PersonalPlayer(DevicePlayer &player, AccountSession &account, LiveSocket &socket, LiveUpdates &updates);

private:
    void useAccount();

    DevicePlayer &player_;
    AccountSession &account_;
    LiveSocket &socket_;
    Scope scope_;
};

} // namespace baander::client
