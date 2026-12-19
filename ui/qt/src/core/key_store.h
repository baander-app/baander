#pragma once

#include <QByteArray>
#include <QByteArrayView>
#include <QJsonObject>
#include <QString>

#include <memory>
#include <optional>

namespace baander::core {

/** Which store holds a member's DPoP key. The choice is recorded with the member's entry. */
enum class KeyBackend {
    Tpm,
    File,
    Keychain,
    WinCred,
};

/** Canonical display/persistence name: tpm2, file, macos-keychain or windows-credential-manager. */
QString keyBackendName(KeyBackend backend);
/** Parses canonical names and legacy aliases (tpm, keychain, wincred) into a key backend. */
std::optional<KeyBackend> keyBackendFromName(const QString &name);

/** A loaded DPoP private key. Signing returns the raw JWS signature (Ed25519 or ES256 r||s). */
class DpopKey
{
public:
    virtual ~DpopKey() = default;

    virtual KeyBackend backend() const = 0;
    virtual QString algorithm() const = 0;
    virtual QJsonObject publicJwk() const = 0;
    virtual QByteArray sign(QByteArrayView signingInput, QString *error = nullptr) = 0;
};

/** Creates, loads and removes DPoP keys for member key ids. */
class KeyStore
{
public:
    virtual ~KeyStore() = default;

    virtual KeyBackend backend() const = 0;
    virtual std::shared_ptr<DpopKey> create(const QString &keyId, QString *error = nullptr) = 0;
    virtual std::shared_ptr<DpopKey> load(const QString &keyId, QString *error = nullptr) = 0;
    virtual bool remove(const QString &keyId, QString *error = nullptr) = 0;
    virtual bool contains(const QString &keyId) const = 0;

    /**
     * Reports whether this backend can be used in the current session. Stores that may be
     * locked or restricted (the login Keychain, restricted Windows services) override this
     * and leave file fallback to KeyStorage.
     */
    virtual bool isAvailable(QString *detail = nullptr) const
    {
        Q_UNUSED(detail);
        return true;
    }

    QString backendName() const { return keyBackendName(backend()); }
    std::shared_ptr<DpopKey> generateKey(const QString &keyId, QString *error = nullptr)
    {
        return create(keyId, error);
    }
    std::shared_ptr<DpopKey> loadKey(const QString &keyId, QString *error = nullptr)
    {
        return load(keyId, error);
    }
    bool deleteKey(const QString &keyId, QString *error = nullptr) { return remove(keyId, error); }
};

} // namespace baander::core
