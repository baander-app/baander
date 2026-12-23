#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/platform/http.h"
#include "baander/client/platform/keys.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"
#include "baander/client/platform/web_socket.h"

#include <vector>

namespace baander::client {

/** What every client needs of its app. All of it has to outlive the client. */
struct ClientServices
{
    Loop &loop;
    Http &http;
    WebSocket &webSocket;
    Storage &storage;
    /** In the order they are preferred. */
    std::vector<KeyStore *> keyStores;
    Log &log;
};

/** A client that has added all it can do to a registry. It has to outlive those names and what they have started. */
class AppClient
{
public:
    virtual ~AppClient() = default;
};

} // namespace baander::client
