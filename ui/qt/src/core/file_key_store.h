#pragma once

#include "core/key_store.h"

#include <QString>

namespace baander::core {

/**
 * Stores each Ed25519 DPoP key in its own OpenSSL private-key file with mode 0600.
 * Loading refuses a file whose mode is wider, is a symlink, or belongs to another user.
 */
class FileKeyStore : public KeyStore
{
public:
    explicit FileKeyStore(QString directory = {});

    KeyBackend backend() const override;
    std::shared_ptr<DpopKey> create(const QString &keyId, QString *error = nullptr) override;
    std::shared_ptr<DpopKey> load(const QString &keyId, QString *error = nullptr) override;
    bool remove(const QString &keyId, QString *error = nullptr) override;
    bool contains(const QString &keyId) const override;

    QString directory() const;
    QString keyFilePath(const QString &keyId) const;

private:
    QString directory_;
};

} // namespace baander::core
