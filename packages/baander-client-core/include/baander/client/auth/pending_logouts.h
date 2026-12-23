#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/base/timer.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <deque>
#include <memory>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** A session that ended on this device and whose server has yet to hear of it. */
struct PendingLogout
{
    WallTime createdAt{};
    Url server;
    KeyRef key;
    Tokens tokens;
};

/**
 * Tells servers of logouts after the sessions are gone from the device. Each one is a private entry
 * `logouts/<key id>.json`, and its key is removed after it. One ends when its server confirms the logout
 * or refuses to refresh the tokens, or when its key cannot sign; any other answer keeps it for a later
 * attempt. All but the newest 20, and one that could not be stored, get one attempt. The requests carry nothing of the current session and go only to the logout's own server.
 */
class PendingLogouts
{
public:
    PendingLogouts(Loop &loop, Http &http, Storage &storage, KeyStorage &keys, Log &log);

    /** Stores and sends a logout, which owns the session's key from here on. */
    void add(PendingLogout logout);
    /** Sends every stored logout, the oldest first. */
    void deliver();

private:
    struct Entry
    {
        PendingLogout logout;
        /** It is dropped after this attempt whatever the server answers. */
        bool lastAttempt = false;
    };

    static std::string entryName(const PendingLogout &logout);
    bool save(const PendingLogout &logout);
    std::vector<Entry> load();
    void remove(const PendingLogout &logout);
    void startPass();
    void sendNext();
    void answered(const ApiAnswer &answer);

    Loop &loop_;
    Http &http_;
    Storage &storage_;
    KeyStorage &keys_;
    Log &log_;

    milliseconds delay_{0};
    /** The longest wait a server asked for in this pass. */
    milliseconds retryAfter_{0};
    bool passRequested_ = false;
    bool kept_ = false;
    /** Logouts that could not be stored, which have only the next pass. */
    std::vector<PendingLogout> unsaved_;
    std::deque<Entry> queue_;
    Entry current_;
    bool refused_ = false;
    Timer retry_;
    /** Sends the current logout. Its callbacks end with it, and it ends with this object. */
    std::unique_ptr<ApiClient> client_;
    Connection tokensChanged_;
    Connection refreshRejected_;
};

} // namespace baander::client
