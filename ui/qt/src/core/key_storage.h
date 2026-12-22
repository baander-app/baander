#pragma once

#include "core/key_store.h"
#include "core/tpm_key_store.h"

#include "baander/client/auth/key_storage.h"

#include <QString>

#include <functional>
#include <memory>
#include <optional>
#include <utility>
#include <vector>

namespace baander::core {

struct KeyStorageStatus {
    KeyBackend newKeyBackend = KeyBackend::File;
    TpmProbeResult tpm;
    QString summary;
    bool error = false;

    bool hasError() const { return error || tpm.isError(); }
};

/**
 * The client core's KeyStorage over the stores of this platform. New keys go to the Keychain or the
 * Credential Manager where there is one, or else to a TPM 2.0 that signs fast enough, or else to 0600
 * files. BAANDER_KEY_STORAGE=file selects the files for tests and headless sessions.
 */
class KeyStorage
{
public:
    using ProbeFunction = std::function<TpmProbeResult()>;

    KeyStorage(KeyStore &fileStore, KeyStore &tpmStore, ProbeFunction probe = {},
               KeyStore *nativeStore = nullptr);
    KeyStorage(const KeyStorage &) = delete;
    KeyStorage &operator=(const KeyStorage &) = delete;

    client::KeyStorage &core() { return storage_; }

    KeyStorageStatus probe();
    KeyStorageStatus status() const;

    std::shared_ptr<DpopKey> createKey(const QString &keyId, KeyBackend *chosenBackend = nullptr,
                                       QString *error = nullptr);
    std::shared_ptr<DpopKey> loadKey(const QString &keyId, KeyBackend recordedBackend, QString *error = nullptr);
    bool removeKey(const QString &keyId, KeyBackend backend, QString *error = nullptr);

private:
    /** A key store of this app as the core asks for it. */
    class Store final : public client::KeyStore
    {
    public:
        Store(core::KeyStore &store, std::function<client::KeyStoreState()> probe)
            : store_(store), probe_(std::move(probe)) {}

        std::string name() const override;
        client::KeyStoreState probe() override { return probe_(); }
        std::expected<std::shared_ptr<DpopKey>, std::string> create(std::string_view id) override;
        std::expected<std::shared_ptr<DpopKey>, std::string> load(std::string_view id) override;
        std::expected<void, std::string> remove(std::string_view id) override;

    private:
        core::KeyStore &store_;
        std::function<client::KeyStoreState()> probe_;
    };

    std::vector<client::KeyStore *> stores();
    client::KeyStoreState probeNative() const;
    client::KeyStoreState probeTpm();

    ProbeFunction probeTpmSigning_;
    KeyStore *nativeStore_ = nullptr;
    TpmProbeResult tpm_;
    std::optional<Store> native_;
    Store tpmKeys_;
    Store files_;
    client::KeyStorage storage_;
};

} // namespace baander::core
