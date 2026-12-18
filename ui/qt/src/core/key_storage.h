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

    bool hasError() const { return tpm.isError(); }
};

/**
 * Chooses the backend for new member keys from the startup TPM probe and loads existing keys
 * from the backend recorded with each member, whatever the current probe says.
 */
class KeyStorage
{
public:
    using ProbeFunction = std::function<TpmProbeResult()>;

    KeyStorage(KeyStore &fileStore, KeyStore &tpmStore, ProbeFunction probe = {});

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
    KeyStore &tpmStore_;
    ProbeFunction probe_;
    bool probed_ = false;
    KeyStorageStatus status_;
};

} // namespace baander::core
