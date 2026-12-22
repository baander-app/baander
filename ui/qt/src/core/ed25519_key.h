#pragma once

#include "core/key_store.h"

#include <QByteArray>
#include <QByteArrayView>
#include <QString>

#include <memory>

struct evp_pkey_st;

namespace baander::core {

/**
 * Ed25519 DPoP key material used by the file, macOS Keychain and Windows Credential
 * Manager stores. It owns one OpenSSL EVP_PKEY and keeps the raw public coordinate for
 * the JWK header; all Ed25519 backends share the signing code.
 */
class Ed25519DpopKey final : public DpopKey
{
public:
    ~Ed25519DpopKey() override;

    static std::shared_ptr<Ed25519DpopKey> generate(QString *error = nullptr);
    static std::shared_ptr<Ed25519DpopKey> fromPkcs8Der(QByteArrayView der, QString *error = nullptr);
    static std::shared_ptr<Ed25519DpopKey> fromPem(QByteArrayView pem, QString *error = nullptr);

    QByteArray pkcs8Der(QString *error = nullptr) const;
    QByteArray pem(QString *error = nullptr) const;

    std::string algorithm() const override { return "EdDSA"; }
    client::Json publicJwk() const override;
    std::expected<std::string, std::string> sign(std::string_view input) override;

private:
    explicit Ed25519DpopKey(evp_pkey_st *key);
    static std::shared_ptr<Ed25519DpopKey> fromOwnedEvp(evp_pkey_st *key, QString *error);

    evp_pkey_st *key_ = nullptr;
    std::string publicX_;
};

} // namespace baander::core
