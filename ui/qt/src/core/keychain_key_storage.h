#pragma once

#include "core/key_store.h"

#include <QString>

namespace baander::core {

/**
 * macOS login Keychain backend for Ed25519 DPoP keys. Each key is a generic-password item
 * with service `app.baander.dpop` and account equal to the key slot id, marked
 * AfterFirstUnlockThisDeviceOnly and not synchronizable so it never leaves the device.
 */
class KeychainKeyStorage final : public KeyStore
{
public:
    explicit KeychainKeyStorage(QString service = {});

    QString service() const { return service_; }
    KeyBackend backend() const override;
    bool isAvailable(QString *detail = nullptr) const override;
    std::shared_ptr<DpopKey> create(const QString &keyId, QString *error = nullptr) override;
    std::shared_ptr<DpopKey> load(const QString &keyId, QString *error = nullptr) override;
    bool remove(const QString &keyId, QString *error = nullptr) override;
    bool contains(const QString &keyId) const override;

private:
    QString service_;
};

} // namespace baander::core
