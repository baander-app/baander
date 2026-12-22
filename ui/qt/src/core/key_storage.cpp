#include "core/key_storage.h"

#include "core/bridge/convert.h"

#include <QString>

namespace baander::core {

namespace {

QString forcedName()
{
    return qEnvironmentVariable("BAANDER_KEY_STORAGE").trimmed();
}

QString selectedByEnvironment()
{
    const QString name = forcedName();
    return name.compare(QStringLiteral("file"), Qt::CaseInsensitive) == 0
        ? QStringLiteral("selected by BAANDER_KEY_STORAGE")
        : QStringLiteral("selected by BAANDER_KEY_STORAGE=%1").arg(name);
}

client::KeyStoreState usable(const QString &summary)
{
    return {.usable = true, .faulty = false, .summary = toCore(summary)};
}

client::KeyStoreState unusable(const QString &reason, bool faulty)
{
    return {.usable = false, .faulty = faulty, .summary = toCore(reason)};
}

client::KeyStoreState notOnThisPlatform(KeyBackend backend)
{
    return unusable(QStringLiteral("%1 is unavailable on this platform").arg(keyBackendName(backend)), true);
}

client::KeyStoreState tpmState(const TpmProbeResult &tpm)
{
    switch (tpm.state) {
    case TpmProbeState::Ready:
        return usable(QStringLiteral("TPM (%1 proofs in %2 ms)").arg(tpm.proofs).arg(tpm.elapsedMs, 0, 'f', 1));
    case TpmProbeState::TooSlow:
        return unusable(QStringLiteral("TPM too slow: %1 proofs took %2 ms, over the %3 ms limit")
                            .arg(tpm.proofs)
                            .arg(tpm.elapsedMs, 0, 'f', 1)
                            .arg(kTpmProbeBudgetMs), false);
    case TpmProbeState::Unopenable:
        return unusable(QStringLiteral("TPM present but could not be opened: %1").arg(tpm.detail), true);
    case TpmProbeState::Missing:
        break;
    }
    return unusable(tpm.detail.isEmpty() ? QStringLiteral("no TPM found") : QStringLiteral("no TPM found: %1").arg(tpm.detail),
                    false);
}

QString nativeTitle(KeyBackend backend)
{
    return backend == KeyBackend::Keychain ? QStringLiteral("macOS Keychain (Ed25519)")
                                           : QStringLiteral("Windows Credential Manager (Ed25519)");
}

client::KeyRef keyRef(const QString &keyId, KeyBackend backend)
{
    return {.id = toCore(keyId), .store = toCore(keyBackendName(backend))};
}

/** Copies the error out and returns the value, or a default one when there is none. */
template<class T>
T valueOr(std::expected<T, std::string> result, QString *error)
{
    if (error != nullptr) *error = result ? QString() : toQt(result.error());
    return result ? std::move(*result) : T();
}

} // namespace

std::string KeyStorage::Store::name() const
{
    return toCore(store_.backendName());
}

std::expected<std::shared_ptr<DpopKey>, std::string> KeyStorage::Store::create(std::string_view id)
{
    QString error;
    if (auto key = store_.create(toQt(id), &error)) return key;
    return std::unexpected(toCore(error));
}

std::expected<std::shared_ptr<DpopKey>, std::string> KeyStorage::Store::load(std::string_view id)
{
    QString error;
    if (auto key = store_.load(toQt(id), &error)) return key;
    return std::unexpected(toCore(error));
}

std::expected<void, std::string> KeyStorage::Store::remove(std::string_view id)
{
    QString error;
    if (store_.remove(toQt(id), &error)) return {};
    return std::unexpected(toCore(error));
}

KeyStorage::KeyStorage(KeyStore &fileStore, KeyStore &tpmStore, ProbeFunction probe, KeyStore *nativeStore)
    : probeTpmSigning_(probe ? std::move(probe) : [] { return TpmKeyStore::probeSigning(); })
    , nativeStore_(nativeStore)
    , tpmKeys_(tpmStore, [this] { return probeTpm(); })
    , files_(fileStore, [] { return usable(QStringLiteral("Files")); })
    , storage_(stores())
{
}

std::vector<client::KeyStore *> KeyStorage::stores()
{
    if (nativeStore_ == nullptr) return {&tpmKeys_, &files_};
    native_.emplace(*nativeStore_, [this] { return probeNative(); });
    return {&*native_, &tpmKeys_, &files_};
}

client::KeyStoreState KeyStorage::probeNative() const
{
    const KeyBackend backend = nativeStore_->backend();
    const std::optional<KeyBackend> forced = keyBackendFromName(forcedName());
    if (forced == KeyBackend::File) return unusable(selectedByEnvironment(), false);
    if (forced && forced != backend) return notOnThisPlatform(*forced);
    QString detail;
    if (nativeStore_->isAvailable(&detail)) return usable(nativeTitle(backend));
    return unusable(detail.isEmpty() ? QStringLiteral("%1 unavailable").arg(keyBackendName(backend)) : detail, true);
}

client::KeyStoreState KeyStorage::probeTpm()
{
    tpm_ = {};
    // It loads the keys it has, but a platform with a store of its own creates none in a TPM.
    if (nativeStore_ != nullptr) return unusable({}, false);
    const std::optional<KeyBackend> forced = keyBackendFromName(forcedName());
    if (forced == KeyBackend::File) return unusable(selectedByEnvironment(), false);
    tpm_ = probeTpmSigning_();
    if (forced == KeyBackend::Tpm && !tpm_.usable()) {
        return unusable(tpm_.detail.isEmpty() ? QStringLiteral("TPM 2.0 unavailable")
                                              : QStringLiteral("TPM 2.0 unavailable: %1").arg(tpm_.detail), true);
    }
    if (forced && forced != KeyBackend::Tpm) return notOnThisPlatform(*forced);
    return tpmState(tpm_);
}

KeyStorageStatus KeyStorage::probe()
{
    storage_.probe();
    return status();
}

KeyStorageStatus KeyStorage::status() const
{
    const client::KeyStorage::Status &status = storage_.status();
    return {
        .newKeyBackend = keyBackendFromName(toQt(status.store)).value_or(KeyBackend::File),
        .tpm = tpm_,
        .summary = toQt(status.summary),
        .error = status.faulty,
    };
}

std::shared_ptr<DpopKey> KeyStorage::createKey(const QString &keyId, KeyBackend *chosenBackend, QString *error)
{
    const client::KeyStorage::NewKey created = valueOr(storage_.create(toCore(keyId)), error);
    if (created.key && chosenBackend != nullptr) *chosenBackend = keyBackendFromName(toQt(created.ref.store)).value_or(KeyBackend::File);
    return created.key;
}

std::shared_ptr<DpopKey> KeyStorage::loadKey(const QString &keyId, KeyBackend recordedBackend, QString *error)
{
    return valueOr(storage_.load(keyRef(keyId, recordedBackend)), error);
}

bool KeyStorage::removeKey(const QString &keyId, KeyBackend backend, QString *error)
{
    const auto removed = storage_.remove(keyRef(keyId, backend));
    if (error != nullptr) *error = removed ? QString() : toQt(removed.error());
    return removed.has_value();
}

} // namespace baander::core
