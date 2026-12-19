#pragma once

#include "core/key_store.h"
#include "core/tpm_key_store.h"

#include <QString>

#include <functional>
#include <memory>

namespace baander::core {

struct KeyStorageStatus {
    KeyBackend newKeyBackend = KeyBackend::File;
    TpmProbeResult tpm;
    QString summary;
    bool error = false;

    bool hasError() const { return error || tpm.isError(); }
};

/**
 * Chooses the backend for new keys from the startup probe and loads existing keys from
 * the backend recorded with each member. On Linux the TPM 2.0 ES256 store is preferred
 * when its signing probe fits the budget; on macOS and Windows the platform-native
 * Keychain or Credential Manager store is preferred and falls back to the 0600 file store.
 * BAANDER_KEY_STORAGE=file forces the file backend for tests and headless sessions.
 */
class KeyStorage
{
public:
    using ProbeFunction = std::function<TpmProbeResult()>;

    KeyStorage(KeyStore &fileStore, KeyStore &tpmStore, ProbeFunction probe = {},
               KeyStore *nativeStore = nullptr);

    KeyStorageStatus probe();
    const KeyStorageStatus &status() const;

    std::shared_ptr<DpopKey> createKey(const QString &keyId, KeyBackend *chosenBackend = nullptr,
                                       QString *error = nullptr);
    std::shared_ptr<DpopKey> loadKey(const QString &keyId, KeyBackend recordedBackend, QString *error = nullptr);
    bool removeKey(const QString &keyId, KeyBackend backend, QString *error = nullptr);

private:
    KeyStore &storeFor(KeyBackend backend);
    const KeyStore &storeFor(KeyBackend backend) const;

    KeyStore &fileStore_;
    KeyStore *tpmStore_ = nullptr;
    KeyStore *nativeStore_ = nullptr;
    ProbeFunction probe_;
    bool probed_ = false;
    KeyStorageStatus status_;
};

} // namespace baander::core
