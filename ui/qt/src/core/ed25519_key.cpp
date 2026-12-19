#include "core/ed25519_key.h"

#include "core/base64url.h"

#include <QByteArray>

#include <openssl/bio.h>
#include <openssl/err.h>
#include <openssl/evp.h>
#include <openssl/pem.h>
#include <openssl/x509.h>

#include <memory>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

QString opensslError()
{
    const unsigned long code = ERR_get_error();
    if (code == 0) return QStringLiteral("unknown OpenSSL error");
    char buffer[256];
    ERR_error_string_n(code, buffer, sizeof(buffer));
    return QString::fromLatin1(buffer);
}

struct BioDeleter {
    void operator()(BIO *bio) const
    {
        if (bio != nullptr) BIO_free(bio);
    }
};
using BioPtr = std::unique_ptr<BIO, BioDeleter>;

struct MdContextDeleter {
    void operator()(EVP_MD_CTX *ctx) const
    {
        if (ctx != nullptr) EVP_MD_CTX_free(ctx);
    }
};
using MdContextPtr = std::unique_ptr<EVP_MD_CTX, MdContextDeleter>;

struct PkeyDeleter {
    void operator()(EVP_PKEY *key) const
    {
        if (key != nullptr) EVP_PKEY_free(key);
    }
};
using PkeyPtr = std::unique_ptr<EVP_PKEY, PkeyDeleter>;

} // namespace

Ed25519DpopKey::Ed25519DpopKey(evp_pkey_st *key, KeyBackend backend)
    : key_(key)
    , backend_(backend)
{
    unsigned char raw[32];
    size_t rawLength = sizeof(raw);
    if (key_ != nullptr && EVP_PKEY_get_raw_public_key(key_, raw, &rawLength) == 1
        && rawLength == sizeof(raw)) {
        publicX_ = base64UrlEncode(QByteArrayView(reinterpret_cast<const char *>(raw),
                                                  static_cast<qsizetype>(rawLength)));
    }
}

Ed25519DpopKey::~Ed25519DpopKey()
{
    if (key_ != nullptr) EVP_PKEY_free(key_);
}

std::shared_ptr<Ed25519DpopKey> Ed25519DpopKey::fromOwnedEvp(evp_pkey_st *key,
                                                             KeyBackend backend, QString *error)
{
    if (key == nullptr || EVP_PKEY_is_a(key, "ED25519") != 1) {
        if (key != nullptr) EVP_PKEY_free(key);
        setError(error, QStringLiteral("The key is not an Ed25519 key."));
        return nullptr;
    }
    unsigned char raw[32];
    size_t length = sizeof(raw);
    if (EVP_PKEY_get_raw_public_key(key, raw, &length) != 1 || length != sizeof(raw)) {
        EVP_PKEY_free(key);
        setError(error, QStringLiteral("Could not read the Ed25519 public key."));
        return nullptr;
    }
    return std::shared_ptr<Ed25519DpopKey>(new Ed25519DpopKey(key, backend));
}

std::shared_ptr<Ed25519DpopKey> Ed25519DpopKey::generate(KeyBackend backend, QString *error)
{
    std::unique_ptr<EVP_PKEY_CTX, decltype(&EVP_PKEY_CTX_free)> context(
        EVP_PKEY_CTX_new_id(EVP_PKEY_ED25519, nullptr), &EVP_PKEY_CTX_free);
    if (!context || EVP_PKEY_keygen_init(context.get()) != 1) {
        setError(error, QStringLiteral("Could not initialize Ed25519 key generation: %1").arg(opensslError()));
        return nullptr;
    }
    EVP_PKEY *rawKey = nullptr;
    if (EVP_PKEY_keygen(context.get(), &rawKey) != 1 || rawKey == nullptr) {
        setError(error, QStringLiteral("Could not generate an Ed25519 key: %1").arg(opensslError()));
        return nullptr;
    }
    return fromOwnedEvp(rawKey, backend, error);
}

std::shared_ptr<Ed25519DpopKey> Ed25519DpopKey::fromPkcs8Der(QByteArrayView der, KeyBackend backend,
                                                              QString *error)
{
    if (der.isEmpty()) {
        setError(error, QStringLiteral("The Ed25519 key data is empty."));
        return nullptr;
    }
    const unsigned char *cursor = reinterpret_cast<const unsigned char *>(der.data());
    const unsigned char *end = cursor + der.size();
    PKCS8_PRIV_KEY_INFO *info = d2i_PKCS8_PRIV_KEY_INFO(nullptr, &cursor,
                                                        static_cast<long>(der.size()));
    if (info == nullptr || cursor != end) {
        if (info != nullptr) PKCS8_PRIV_KEY_INFO_free(info);
        setError(error, QStringLiteral("Could not read the PKCS#8 Ed25519 key: %1").arg(opensslError()));
        return nullptr;
    }
    EVP_PKEY *rawKey = EVP_PKCS82PKEY(info);
    PKCS8_PRIV_KEY_INFO_free(info);
    if (rawKey == nullptr) {
        setError(error, QStringLiteral("Could not decode the PKCS#8 Ed25519 key: %1").arg(opensslError()));
        return nullptr;
    }
    return fromOwnedEvp(rawKey, backend, error);
}

std::shared_ptr<Ed25519DpopKey> Ed25519DpopKey::fromPem(QByteArrayView pem, KeyBackend backend,
                                                        QString *error)
{
    if (pem.isEmpty()) {
        setError(error, QStringLiteral("The Ed25519 key data is empty."));
        return nullptr;
    }
    BioPtr bio(BIO_new_mem_buf(pem.data(), static_cast<int>(pem.size())));
    if (!bio) {
        setError(error, QStringLiteral("Could not allocate an OpenSSL buffer."));
        return nullptr;
    }
    EVP_PKEY *rawKey = PEM_read_bio_PrivateKey(bio.get(), nullptr, nullptr, nullptr);
    if (rawKey == nullptr) {
        setError(error, QStringLiteral("Could not read the Ed25519 key: %1").arg(opensslError()));
        return nullptr;
    }
    return fromOwnedEvp(rawKey, backend, error);
}

QByteArray Ed25519DpopKey::pkcs8Der(QString *error) const
{
    if (key_ == nullptr) {
        setError(error, QStringLiteral("The Ed25519 key is not loaded."));
        return {};
    }
    PKCS8_PRIV_KEY_INFO *info = EVP_PKEY2PKCS8(key_);
    if (info == nullptr) {
        setError(error, QStringLiteral("Could not encode the Ed25519 key: %1").arg(opensslError()));
        return {};
    }
    unsigned char *encoded = nullptr;
    const int length = i2d_PKCS8_PRIV_KEY_INFO(info, &encoded);
    PKCS8_PRIV_KEY_INFO_free(info);
    if (length <= 0 || encoded == nullptr) {
        if (encoded != nullptr) OPENSSL_free(encoded);
        setError(error, QStringLiteral("Could not encode the Ed25519 key: %1").arg(opensslError()));
        return {};
    }
    QByteArray result(reinterpret_cast<const char *>(encoded), length);
    OPENSSL_free(encoded);
    return result;
}

QByteArray Ed25519DpopKey::pem(QString *error) const
{
    if (key_ == nullptr) {
        setError(error, QStringLiteral("The Ed25519 key is not loaded."));
        return {};
    }
    BioPtr bio(BIO_new(BIO_s_mem()));
    if (!bio || PEM_write_bio_PrivateKey(bio.get(), key_, nullptr, nullptr, 0, nullptr, nullptr) != 1) {
        setError(error, QStringLiteral("Could not encode the Ed25519 key: %1").arg(opensslError()));
        return {};
    }
    BUF_MEM *buffer = nullptr;
    BIO_get_mem_ptr(bio.get(), &buffer);
    if (buffer == nullptr || buffer->data == nullptr) {
        setError(error, QStringLiteral("Could not read the encoded Ed25519 key."));
        return {};
    }
    return QByteArray(buffer->data, static_cast<qsizetype>(buffer->length));
}

QJsonObject Ed25519DpopKey::publicJwk() const
{
    return QJsonObject{
        {QStringLiteral("kty"), QStringLiteral("OKP")},
        {QStringLiteral("crv"), QStringLiteral("Ed25519")},
        {QStringLiteral("x"), publicX_},
    };
}

QByteArray Ed25519DpopKey::sign(QByteArrayView signingInput, QString *error)
{
    if (key_ == nullptr || publicX_.isEmpty()) {
        setError(error, QStringLiteral("The Ed25519 key is not loaded."));
        return {};
    }
    MdContextPtr context(EVP_MD_CTX_new());
    if (!context) {
        setError(error, QStringLiteral("Could not allocate an OpenSSL signing context."));
        return {};
    }
    if (EVP_DigestSignInit(context.get(), nullptr, nullptr, nullptr, key_) != 1) {
        setError(error, QStringLiteral("Could not initialize Ed25519 signing: %1").arg(opensslError()));
        return {};
    }
    QByteArray signature(64, '\0');
    size_t signatureLength = static_cast<size_t>(signature.size());
    const unsigned char empty = 0;
    const unsigned char *data = signingInput.isEmpty()
                                    ? &empty
                                    : reinterpret_cast<const unsigned char *>(signingInput.data());
    if (EVP_DigestSign(context.get(), reinterpret_cast<unsigned char *>(signature.data()),
                       &signatureLength, data, static_cast<size_t>(signingInput.size())) != 1) {
        setError(error, QStringLiteral("Could not sign with the Ed25519 key: %1").arg(opensslError()));
        return {};
    }
    signature.resize(static_cast<qsizetype>(signatureLength));
    return signature;
}

} // namespace baander::core
