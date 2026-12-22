#pragma once

#include "baander/client/app/registry.h"
#include "baander/client/auth/account_session.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/auth/server_address.h"
#include "baander/client/live/account_live.h"
#include "baander/client/live/live_socket.h"
#include "baander/client/live/live_updates.h"

#include <vector>

namespace baander::client {

/** The client of one person on one device: their session, what they read and what they hear of changes. */
class PersonalClient
{
public:
    struct Services
    {
        Loop &loop;
        Http &http;
        WebSocket &webSocket;
        Storage &storage;
        /** In the order they are preferred. */
        std::vector<KeyStore *> keyStores;
        Log &log;
    };

    /** Restores the stored session of the stored server and adds the names of all it can do. */
    PersonalClient(const Services &services, Registry &names);

private:
    KeyStorage keys_;
    StoredServerAddress server_;
    AccountSession session_;
    LiveSocket socket_;
    LiveUpdates updates_;
    AccountLive live_;
};

} // namespace baander::client
