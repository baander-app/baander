#include "core/file_key_store.h"

#include "core/ed25519_key.h"
#include "core/secure_file.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QStandardPaths>
#include <QString>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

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

    const auto key = Ed25519DpopKey::generate(KeyBackend::File, error);
    if (!key) return nullptr;
    const QByteArray encoded = key->pem(error);
    if (encoded.isEmpty()) return nullptr;
    if (!writePrivateFile(path, encoded, false, error)) return nullptr;
    return key;
}

std::shared_ptr<DpopKey> FileKeyStore::load(const QString &keyId, QString *error)
{
    const auto contents = readPrivateFile(keyFilePath(keyId), error);
    if (!contents) return nullptr;
    return Ed25519DpopKey::fromPem(*contents, KeyBackend::File, error);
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
