#include "desktop/desktop_auth_store.h"

#include "core/bridge/convert.h"

namespace baander::desktop {

using baander::core::toCore;
using baander::core::toQt;

namespace {

bool succeeded(const std::expected<void, std::string> &result, QString *error)
{
    if (error != nullptr) *error = result ? QString() : toQt(result.error());
    return result.has_value();
}

} // namespace

bool DesktopAuthStore::load(DesktopPersistedSession &session, QString *error, const QUrl &configuredServer)
{
    const auto stored = store_.load(core::urlToCore(configuredServer).value_or(client::Url()));
    if (error != nullptr) *error = stored ? QString() : toQt(stored.error());
    if (!stored || !*stored) return false;
    const client::StoredSession &found = **stored;
    session = {
        .keyId = toQt(found.key.id),
        .keyBackend = core::keyBackendFromName(toQt(found.key.store)).value_or(core::KeyBackend::File),
        .tokens = core::tokensToQt(found.tokens),
        .profile = core::objectToQt(found.profile),
        .nonce = toQt(found.nonce),
        .server = toQt(found.server),
    };
    return true;
}

bool DesktopAuthStore::save(const DesktopPersistedSession &session, QString *error)
{
    return succeeded(store_.save({
                         .key = {.id = toCore(session.keyId), .store = toCore(core::keyBackendName(session.keyBackend))},
                         .tokens = core::tokensToCore(session.tokens),
                         .profile = core::jsonToCore(session.profile),
                         .nonce = toCore(session.nonce),
                         .server = toCore(session.server),
                     }), error);
}

bool DesktopAuthStore::clear(QString *error)
{
    return succeeded(store_.clear(), error);
}

} // namespace baander::desktop
