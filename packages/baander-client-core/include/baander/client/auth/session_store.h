#pragma once

#include "baander/client/api/tokens.h"
#include "baander/client/auth/key_storage.h"
#include "baander/client/base/json.h"
#include "baander/client/base/url.h"
#include "baander/client/platform/storage.h"

#include <expected>
#include <optional>
#include <string>

namespace baander::client {

/** The account that is signed in on a device for one person. */
struct StoredSession
{
    KeyRef key;
    Tokens tokens;
    Json profile;
    /** What the server wants in the next proof. */
    std::string nonce;
    /** The origin of the server the tokens are for. */
    std::string server;

    friend bool operator==(const StoredSession &, const StoredSession &) = default;
};

/** Keeps the session in the private entry `session.json`. */
class SessionStore
{
public:
    explicit SessionStore(Storage &storage) : storage_(storage) {}

    /**
     * Nothing when no session is stored. The session may be of another server than the configured one:
     * the caller compares before it sends anything. One that was stored without its server is taken to be
     * of the configured server, and stored again with it.
     */
    std::expected<std::optional<StoredSession>, std::string> load(const Url &configuredServer);
    std::expected<void, std::string> save(const StoredSession &session);
    std::expected<void, std::string> clear();

private:
    Storage &storage_;
};

} // namespace baander::client
