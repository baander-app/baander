#include "baander/client/auth/session_store.h"

#include <string_view>
#include <tuple>
#include <utility>

namespace baander::client {

namespace {

constexpr std::string_view kEntry = "session.json";

} // namespace

std::expected<std::optional<StoredSession>, std::string> SessionStore::load(const Url &configuredServer)
{
    const auto bytes = storage_.read(kEntry);
    if (!bytes) return std::unexpected(bytes.error());
    if (!*bytes) return std::nullopt;
    const auto json = Json::parse(**bytes);
    if (!json || !json->isObject()) return std::unexpected("The saved session file is malformed.");

    StoredSession session{
        .key = {.id = (*json)["keyId"].string(), .store = (*json)["keyBackend"].string()},
        .tokens = tokensFromJson((*json)["tokens"]),
        .profile = (*json)["profile"],
        .nonce = (*json)["nonce"].string(),
        .server = (*json)["server"].string(),
    };
    if (session.key.id.empty() || session.tokens.empty()) {
        return std::unexpected("The saved session file does not hold a complete session.");
    }
    if (session.server.empty() && !configuredServer.origin().empty()) {
        session.server = configuredServer.origin();
        // The next save tries again.
        std::ignore = save(session);
    }
    return session;
}

std::expected<void, std::string> SessionStore::save(const StoredSession &session)
{
    return storage_.write(kEntry, Json::object({
                                      {"keyId", session.key.id},
                                      {"keyBackend", session.key.store},
                                      {"tokens", tokensToJson(session.tokens)},
                                      {"profile", session.profile},
                                      {"nonce", session.nonce},
                                      {"server", session.server},
                                  }).dump());
}

std::expected<void, std::string> SessionStore::clear()
{
    return storage_.remove(kEntry);
}

} // namespace baander::client
