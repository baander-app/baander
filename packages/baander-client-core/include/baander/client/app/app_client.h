#pragma once

#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/media/delivery.h"
#include "baander/client/platform/http.h"
#include "baander/client/platform/keys.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/loudness_meter.h"
#include "baander/client/platform/player.h"
#include "baander/client/platform/storage.h"
#include "baander/client/platform/web_socket.h"

#include <string>
#include <vector>

namespace baander::client {

/** What an app knows of the device it runs on. */
struct AppDevice
{
    /** What the account's other devices and its list of sign-ins call it. */
    std::string name = "Bånder";
    /** `tv`, `mobile` or `browser`: the kind that the other devices show. */
    std::string kind = "browser";
    /** What its player plays of a song and of a video. */
    DestinationCapabilities music{};
    DestinationCapabilities video{};
};

/** From an object with these members, each of which may be missing. */
AppDevice appDeviceOf(const Json &described);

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
    /** Null for an app that plays nothing. */
    Player *player = nullptr;
    /** Null for an app that cannot measure, whose music gets no loudness normalization. */
    LoudnessMeter *loudnessMeter = nullptr;
    AppDevice device{};
};

/** A client that has added all it can do to a registry. It has to outlive those names and what they have started. */
class AppClient
{
public:
    virtual ~AppClient() = default;
};

} // namespace baander::client
