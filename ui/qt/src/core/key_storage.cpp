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

QString nativeBackendSummary(KeyBackend backend)
{
    switch (backend) {
    case KeyBackend::Keychain:
        return QStringLiteral("macOS Keychain (Ed25519)");
    case KeyBackend::WinCred:
        return QStringLiteral("Windows Credential Manager (Ed25519)");
    case KeyBackend::Tpm:
        return QStringLiteral("TPM 2.0 (ES256)");
    case KeyBackend::File:
        break;
    }
    return QStringLiteral("Files");
}

} // namespace

KeyStorage::KeyStorage(KeyStore &fileStore, KeyStore &tpmStore, ProbeFunction probe,
                       KeyStore *nativeStore)
    : fileStore_(fileStore)
    , tpmStore_(&tpmStore)
    , nativeStore_(nativeStore)
    , probe_(std::move(probe))
{
    this->probe();
}

KeyStore &KeyStorage::storeFor(KeyBackend backend)
{
    if (backend == KeyBackend::Tpm && tpmStore_ != nullptr) return *tpmStore_;
    if (nativeStore_ != nullptr && backend == nativeStore_->backend()) return *nativeStore_;
    return fileStore_;
}

const KeyStore &KeyStorage::storeFor(KeyBackend backend) const
{
    if (backend == KeyBackend::Tpm && tpmStore_ != nullptr) return *tpmStore_;
    if (nativeStore_ != nullptr && backend == nativeStore_->backend()) return *nativeStore_;
    return fileStore_;
}

KeyStorageStatus KeyStorage::probe()
{
    KeyStorageStatus status;
    const QString overrideValue = qEnvironmentVariable("BAANDER_KEY_STORAGE").trimmed();
    const std::optional<KeyBackend> forced = keyBackendFromName(overrideValue);
    if (forced && *forced == KeyBackend::File) {
        status.newKeyBackend = KeyBackend::File;
        status.summary = overrideValue.compare(QStringLiteral("file"), Qt::CaseInsensitive) == 0
            ? QStringLiteral("Files (selected by BAANDER_KEY_STORAGE)")
            : QStringLiteral("Files (selected by BAANDER_KEY_STORAGE=%1)").arg(overrideValue);
        status_ = status;
        probed_ = true;
        return status_;
    }

    if (nativeStore_ != nullptr) {
        QString detail;
        const bool available = nativeStore_->isAvailable(&detail);
        const KeyBackend nativeBackend = nativeStore_->backend();
        status.newKeyBackend = available ? nativeBackend : KeyBackend::File;
        if (available) {
            status.summary = nativeBackendSummary(nativeBackend);
        } else {
            status.error = true;
            status.summary = detail.isEmpty()
                ? QStringLiteral("Files (%1 unavailable)").arg(keyBackendName(nativeBackend))
                : QStringLiteral("Files (%1)").arg(detail);
        }
        if (forced && *forced != nativeBackend && *forced != KeyBackend::File) {
            status.newKeyBackend = KeyBackend::File;
            status.error = true;
            status.summary = QStringLiteral("Files (%1 is unavailable on this platform)")
                                 .arg(keyBackendName(*forced));
        }
        status_ = status;
        probed_ = true;
        return status_;
    }

    const TpmProbeResult result = probe_ ? probe_() : TpmKeyStore::probeSigning();
    status.tpm = result;
    status.newKeyBackend = result.usable() ? KeyBackend::Tpm : KeyBackend::File;
    status.summary = describeStatus(result);
    if (forced && *forced == KeyBackend::Tpm && !result.usable()) {
        status.newKeyBackend = KeyBackend::File;
        status.error = true;
        status.summary = result.detail.isEmpty()
            ? QStringLiteral("Files (TPM 2.0 unavailable)")
            : QStringLiteral("Files (TPM 2.0 unavailable: %1)").arg(result.detail);
    } else if (forced && *forced != KeyBackend::Tpm && *forced != KeyBackend::File) {
        status.newKeyBackend = KeyBackend::File;
        status.error = true;
        status.summary = QStringLiteral("Files (%1 is unavailable on this platform)")
                             .arg(keyBackendName(*forced));
    }
    status_ = status;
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
    KeyStore &target = storeFor(backend);
    std::shared_ptr<DpopKey> key = target.create(keyId, error);
    if (!key && nativeStore_ != nullptr && backend == nativeStore_->backend()) {
        const QString nativeError = error != nullptr ? *error : QString();
        QString fallbackError;
        key = fileStore_.create(keyId, &fallbackError);
        if (key) {
            status_.newKeyBackend = KeyBackend::File;
            status_.error = true;
            status_.summary = nativeError.isEmpty()
                ? QStringLiteral("Files (%1 unavailable)").arg(keyBackendName(backend))
                : QStringLiteral("Files (%1 unavailable: %2)").arg(keyBackendName(backend), nativeError);
            setError(error, {});
            if (chosenBackend != nullptr) *chosenBackend = KeyBackend::File;
            return key;
        }
        if (error != nullptr && !fallbackError.isEmpty()) {
            *error = nativeError.isEmpty() ? fallbackError
                                           : nativeError + QStringLiteral(" ") + fallbackError;
        }
    }
    return key;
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
