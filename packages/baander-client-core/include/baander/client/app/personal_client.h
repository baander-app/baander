#pragma once

#include "baander/client/app/app_client.h"
#include "baander/client/app/device_player.h"
#include "baander/client/app/personal_player.h"
#include "baander/client/app/registry.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/auth/server_address.h"
#include "baander/client/live/account_live.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"

namespace baander::client {

/** The client of one person on one device: their session, what they read, what they hear of changes and what plays. */
class PersonalClient final : public AppClient
{
public:
    /** Restores the stored session of the stored server and adds the names of all it can do. */
    PersonalClient(const ClientServices &services, Registry &names);

private:
    KeyStorage keys_;
    StoredServerAddress server_;
    AccountSession session_;
    LiveSocket socket_;
    LiveUpdates updates_;
    AccountLive live_;
    DevicePlayer player_;
    PersonalPlayer listener_;
};

} // namespace baander::client
