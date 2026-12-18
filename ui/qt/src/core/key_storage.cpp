#include "core/key_storage.h"

#include <QString>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString describeStatus(const TpmProbeResult &tpm)
{
    switch (tpm.state) {
    case TpmProbeState::Ready:
        return QStringLiteral("TPM (%1 proofs in %2 ms)")
            .arg(tpm.proofs)
            .arg(tpm.elapsedMs, 0, 'f', 1);
    case TpmProbeState::TooSlow:
        return QStringLiteral("Files (TPM too slow: %1 proofs took %2 ms, over the %3 ms limit)")
            .arg(tpm.proofs)
            .arg(tpm.elapsedMs, 0, 'f', 1)
            .arg(kTpmProbeBudgetMs);
    case TpmProbeState::Unopenable:
        return QStringLiteral("Files (TPM present but could not be opened: %1)").arg(tpm.detail);
    case TpmProbeState::Missing:
        return tpm.detail.isEmpty() ? QStringLiteral("Files (no TPM found)")
                                    : QStringLiteral("Files (no TPM found: %1)").arg(tpm.detail);
    }
    return QStringLiteral("Files");
}

} // namespace

KeyStorage::KeyStorage(KeyStore &fileStore, KeyStore &tpmStore, ProbeFunction probe)
    : fileStore_(fileStore)
    , tpmStore_(tpmStore)
    , probe_(std::move(probe))
{
    this->probe();
}

KeyStore &KeyStorage::storeFor(KeyBackend backend)
{
    return backend == KeyBackend::Tpm ? tpmStore_ : fileStore_;
}

const KeyStore &KeyStorage::storeFor(KeyBackend backend) const
{
    return backend == KeyBackend::Tpm ? tpmStore_ : fileStore_;
}

KeyStorageStatus KeyStorage::probe()
{
    const TpmProbeResult result = probe_ ? probe_() : TpmKeyStore::probeSigning();
    status_.tpm = result;
    status_.newKeyBackend = result.usable() ? KeyBackend::Tpm : KeyBackend::File;
    status_.summary = describeStatus(result);
    probed_ = true;
    return status_;
}

const KeyStorageStatus &KeyStorage::status() const
{
    return status_;
}

std::shared_ptr<DpopKey> KeyStorage::createKey(const QString &keyId, KeyBackend *chosenBackend, QString *error)
{
    if (!probed_) probe();
    const KeyBackend backend = status_.newKeyBackend;
    if (chosenBackend != nullptr) *chosenBackend = backend;
    return storeFor(backend).create(keyId, error);
}

std::shared_ptr<DpopKey> KeyStorage::loadKey(const QString &keyId, KeyBackend recordedBackend, QString *error)
{
    return storeFor(recordedBackend).load(keyId, error);
}

bool KeyStorage::removeKey(const QString &keyId, KeyBackend backend, QString *error)
{
    return storeFor(backend).remove(keyId, error);
}

} // namespace baander::core
