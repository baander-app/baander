#pragma once

#include <QByteArray>
#include <QByteArrayView>
#include <QJsonObject>
#include <QString>

#include <memory>

namespace baander::core {

/** Which store holds a member's DPoP key. The choice is recorded with the member's entry. */
enum class KeyBackend {
    Tpm,
    File,
};

QString keyBackendName(KeyBackend backend);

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
};

} // namespace baander::core
