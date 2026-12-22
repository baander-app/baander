#pragma once

#include "core/api_client.h"
#include "core/key_store.h"

#include <QJsonObject>
#include <QString>

namespace baander::desktop {

struct DesktopPersistedSession {
    QString keyId;
    baander::core::KeyBackend keyBackend = baander::core::KeyBackend::File;
    baander::core::TokenPair tokens;
    QJsonObject profile;
    QString nonce;
};

QJsonObject tokensToJson(const baander::core::TokenPair &tokens);
baander::core::TokenPair tokensFromJson(const QJsonObject &json);

/**
 * Stores the first-party desktop session (DPoP key reference, tokens, profile and nonce) in
 * one 0600 file. Keys live beside it in the injected key store directories.
 */
class DesktopAuthStore
{
public:
    explicit DesktopAuthStore(QString directory = {});

    QString directory() const { return directory_; }
    QString sessionFilePath() const;
    bool exists() const;

    bool load(DesktopPersistedSession &session, QString *error = nullptr) const;
    bool save(const DesktopPersistedSession &session, QString *error = nullptr) const;
    bool clear(QString *error = nullptr) const;

private:
    QString directory_;
};

} // namespace baander::desktop
