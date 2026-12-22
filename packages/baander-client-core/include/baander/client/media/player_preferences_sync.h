#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

namespace baander::client {

/**
 * Keeps one member's player preferences in step with `/api/user/player-preferences/`. A change is
 * sent after a short pause and stays pending until the server takes it. Another client's version
 * replaces every field that has no pending change here, also after a 409.
 */
class PlayerPreferencesSync
{
public:
    PlayerPreferencesSync(Loop &loop, ApiClient &api);

    /** Reads the saved preferences; `loaded` follows, with an unchanged payload after a failure. */
    void load();
    /** Marks each field of `values` that differs from the payload as changed and sends it. */
    void change(const Json &values);
    Json payload() const;

    Signal<const Json &> loaded;

private:
    void send();
    void sent(const Json &payload, const ApiAnswer &answer);
    void retryLater();

    ApiClient &api_;
    Json saved_ = Json::object();
    Json pending_ = Json::object();
    int version_ = 0;
    /** The version is the server's as far as this client can tell. */
    bool known_ = false;
    bool saving_ = false;
    milliseconds retry_{0};
    Timer timer_;
    Scope scope_;
};

} // namespace baander::client
