#pragma once

#include "core/key_store.h"

#include <QByteArray>
#include <QByteArrayView>
#include <QJsonObject>
#include <QString>

#include <memory>

struct evp_pkey_st;

namespace baander::core {

/**
 * Ed25519 DPoP key material used by the file, macOS Keychain and Windows Credential
 * Manager stores. It owns one OpenSSL EVP_PKEY and keeps the raw public coordinate for
 * the JWK header; all Ed25519 backends share the exact signing and thumbprint code.
 */
class Ed25519DpopKey final : public DpopKey
{
public:
    ~Ed25519DpopKey() override;

    static std::shared_ptr<Ed25519DpopKey> generate(KeyBackend backend,
                                                     QString *error = nullptr);
    static std::shared_ptr<Ed25519DpopKey> fromPkcs8Der(QByteArrayView der, KeyBackend backend,
                                                        QString *error = nullptr);
    static std::shared_ptr<Ed25519DpopKey> fromPem(QByteArrayView pem, KeyBackend backend,
                                                   QString *error = nullptr);

    QByteArray pkcs8Der(QString *error = nullptr) const;
    QByteArray pem(QString *error = nullptr) const;

    KeyBackend backend() const override { return backend_; }
    QString algorithm() const override { return QStringLiteral("EdDSA"); }
    QJsonObject publicJwk() const override;
    QByteArray sign(QByteArrayView signingInput, QString *error = nullptr) override;

private:
    Ed25519DpopKey(evp_pkey_st *key, KeyBackend backend);
    static std::shared_ptr<Ed25519DpopKey> fromOwnedEvp(evp_pkey_st *key, KeyBackend backend,
                                                       QString *error);

    evp_pkey_st *key_ = nullptr;
    QString publicX_;
    KeyBackend backend_;
};

} // namespace baander::core
