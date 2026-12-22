#pragma once

#include "core/api_client.h"
#include "core/bridge/qt_storage.h"
#include "core/key_store.h"

#include "baander/client/auth/session_store.h"

#include <QJsonObject>
#include <QString>
#include <QUrl>

namespace baander::desktop {

struct DesktopPersistedSession {
    QString keyId;
    baander::core::KeyBackend keyBackend = baander::core::KeyBackend::File;
    baander::core::TokenPair tokens;
    QJsonObject profile;
    QString nonce;
    /** The origin of the server that gave the tokens. */
    QString server;
};

/** The client core's SessionStore for the desktop session, in Qt's types. */
class DesktopAuthStore
{
public:
    explicit DesktopAuthStore(baander::core::QtPrivateStorage &storage) : storage_(storage), store_(storage) {}

    QString sessionFilePath() const { return storage_.path("session.json"); }

    /** Fails without an error when no session is stored. */
    bool load(DesktopPersistedSession &session, QString *error = nullptr, const QUrl &configuredServer = {});
    bool save(const DesktopPersistedSession &session, QString *error = nullptr);
    bool clear(QString *error = nullptr);

private:
    baander::core::QtPrivateStorage &storage_;
    client::SessionStore store_;
};

} // namespace baander::desktop
