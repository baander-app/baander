#include "core/file_key_store.h"

#include "core/base64url.h"
#include "core/secure_file.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QStandardPaths>
#include <QString>

#include <openssl/bio.h>
#include <openssl/err.h>
#include <openssl/evp.h>
#include <openssl/pem.h>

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

class Ed25519FileKey final : public DpopKey
{
public:
    explicit Ed25519FileKey(EVP_PKEY *key)
        : key_(key)
    {
        unsigned char raw[32];
        size_t rawLength = sizeof(raw);
        if (key_ != nullptr && EVP_PKEY_get_raw_public_key(key_, raw, &rawLength) == 1 && rawLength == sizeof(raw)) {
            publicX_ = base64UrlEncode(QByteArrayView(reinterpret_cast<const char *>(raw), static_cast<qsizetype>(rawLength)));
        }
    }

    ~Ed25519FileKey() override
    {
        if (key_ != nullptr) EVP_PKEY_free(key_);
    }

    KeyBackend backend() const override { return KeyBackend::File; }
    QString algorithm() const override { return QStringLiteral("EdDSA"); }

    QJsonObject publicJwk() const override
    {
        return QJsonObject{
            {QStringLiteral("kty"), QStringLiteral("OKP")},
            {QStringLiteral("crv"), QStringLiteral("Ed25519")},
            {QStringLiteral("x"), publicX_},
        };
    }

    QByteArray sign(QByteArrayView signingInput, QString *error) override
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
        if (EVP_DigestSign(context.get(), reinterpret_cast<unsigned char *>(signature.data()), &signatureLength,
                           data, static_cast<size_t>(signingInput.size())) != 1) {
            setError(error, QStringLiteral("Could not sign with the Ed25519 key: %1").arg(opensslError()));
            return {};
        }
        signature.resize(static_cast<qsizetype>(signatureLength));
        return signature;
    }

private:
    EVP_PKEY *key_ = nullptr;
    QString publicX_;
};

} // namespace

FileKeyStore::FileKeyStore(QString directory)
    : directory_(directory.isEmpty()
                     ? QStandardPaths::writableLocation(QStandardPaths::AppDataLocation) + QStringLiteral("/keys")
                     : std::move(directory))
{
}

KeyBackend FileKeyStore::backend() const
{
    return KeyBackend::File;
}

QString FileKeyStore::directory() const
{
    return directory_;
}

QString FileKeyStore::keyFilePath(const QString &keyId) const
{
    const QByteArray digest = QCryptographicHash::hash(keyId.toUtf8(), QCryptographicHash::Sha256).toHex();
    return QDir(directory_).filePath(QString::fromLatin1(digest) + QStringLiteral(".key"));
}

bool FileKeyStore::contains(const QString &keyId) const
{
    return QFile::exists(keyFilePath(keyId));
}

std::shared_ptr<DpopKey> FileKeyStore::create(const QString &keyId, QString *error)
{
    if (keyId.isEmpty()) {
        setError(error, QStringLiteral("A key id is required."));
        return nullptr;
    }
    const QString path = keyFilePath(keyId);
    if (QFile::exists(path)) {
        setError(error, QStringLiteral("A key for this id already exists."));
        return nullptr;
    }

    std::unique_ptr<EVP_PKEY_CTX, decltype(&EVP_PKEY_CTX_free)> context(EVP_PKEY_CTX_new_id(EVP_PKEY_ED25519, nullptr),
                                                                       &EVP_PKEY_CTX_free);
    if (!context || EVP_PKEY_keygen_init(context.get()) != 1) {
        setError(error, QStringLiteral("Could not initialize Ed25519 key generation: %1").arg(opensslError()));
        return nullptr;
    }
    EVP_PKEY *rawKey = nullptr;
    if (EVP_PKEY_keygen(context.get(), &rawKey) != 1 || rawKey == nullptr) {
        setError(error, QStringLiteral("Could not generate an Ed25519 key: %1").arg(opensslError()));
        return nullptr;
    }
    std::unique_ptr<EVP_PKEY, decltype(&EVP_PKEY_free)> key(rawKey, &EVP_PKEY_free);

    BioPtr bio(BIO_new(BIO_s_mem()));
    if (!bio || PEM_write_bio_PrivateKey(bio.get(), key.get(), nullptr, nullptr, 0, nullptr, nullptr) != 1) {
        setError(error, QStringLiteral("Could not encode the Ed25519 key: %1").arg(opensslError()));
        return nullptr;
    }
    BUF_MEM *buffer = nullptr;
    BIO_get_mem_ptr(bio.get(), &buffer);
    if (buffer == nullptr || buffer->data == nullptr) {
        setError(error, QStringLiteral("Could not read the encoded Ed25519 key."));
        return nullptr;
    }
    const QByteArray encoded(buffer->data, static_cast<qsizetype>(buffer->length));
    if (!writePrivateFile(path, encoded, false, error)) return nullptr;

    return std::make_shared<Ed25519FileKey>(key.release());
}

std::shared_ptr<DpopKey> FileKeyStore::load(const QString &keyId, QString *error)
{
    const auto contents = readPrivateFile(keyFilePath(keyId), error);
    if (!contents) return nullptr;

    BioPtr bio(BIO_new_mem_buf(contents->constData(), static_cast<int>(contents->size())));
    if (!bio) {
        setError(error, QStringLiteral("Could not allocate an OpenSSL buffer."));
        return nullptr;
    }
    EVP_PKEY *rawKey = PEM_read_bio_PrivateKey(bio.get(), nullptr, nullptr, nullptr);
    if (rawKey == nullptr) {
        setError(error, QStringLiteral("Could not read the Ed25519 key: %1").arg(opensslError()));
        return nullptr;
    }
    std::unique_ptr<EVP_PKEY, decltype(&EVP_PKEY_free)> key(rawKey, &EVP_PKEY_free);
    if (EVP_PKEY_is_a(key.get(), "ED25519") != 1) {
        setError(error, QStringLiteral("The key file does not hold an Ed25519 key."));
        return nullptr;
    }
    return std::make_shared<Ed25519FileKey>(key.release());
}

bool FileKeyStore::remove(const QString &keyId, QString *error)
{
    const QString path = keyFilePath(keyId);
    if (!QFile::exists(path)) return true;
    if (!QFile::remove(path)) {
        setError(error, QStringLiteral("Could not remove key file %1.").arg(path));
        return false;
    }
    return true;
}

} // namespace baander::core
