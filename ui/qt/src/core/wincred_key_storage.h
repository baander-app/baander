#pragma once

#include "core/key_store.h"

#include <QString>

namespace baander::core {

/**
 * Windows Credential Manager backend for Ed25519 DPoP keys. Each key is a generic
 * credential target named `app.baander.dpop/<slot>` persisted to the local machine
 * (DPAPI-protected per user, non-roaming), with the PKCS#8 private key in its blob.
 */
class WinCredKeyStorage final : public KeyStore
{
public:
    explicit WinCredKeyStorage(QString targetPrefix = {});

    QString targetPrefix() const { return targetPrefix_; }
    KeyBackend backend() const override;
    bool isAvailable(QString *detail = nullptr) const override;
    std::shared_ptr<DpopKey> create(const QString &keyId, QString *error = nullptr) override;
    std::shared_ptr<DpopKey> load(const QString &keyId, QString *error = nullptr) override;
    bool remove(const QString &keyId, QString *error = nullptr) override;
    bool contains(const QString &keyId) const override;

private:
    QString targetName(const QString &keyId) const;
    QString targetPrefix_;
};

} // namespace baander::core
