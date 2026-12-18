#include "core/pin_store.h"

#include "core/secure_file.h"

#include <QCryptographicHash>
#include <QDir>
#include <QFile>
#include <QFileInfo>
#include <QJsonDocument>
#include <QJsonObject>
#include <QStandardPaths>
#include <QString>

#include <openssl/core_names.h>
#include <openssl/crypto.h>
#include <openssl/evp.h>
#include <openssl/kdf.h>
#include <openssl/params.h>
#include <openssl/rand.h>

#include <algorithm>
#include <cmath>

namespace baander::core {

namespace {

void setError(QString *error, const QString &message)
{
    if (error != nullptr) *error = message;
}

int lockSecondsRemaining(qint64 lockedUntilMs, qint64 nowMs)
{
    if (lockedUntilMs <= nowMs) return 0;
    const double seconds = double(lockedUntilMs - nowMs) / 1000.0;
    return std::max(1, static_cast<int>(std::ceil(seconds)));
}

} // namespace

PinStore::PinStore(QString directory, QObject *parent)
    : QObject(parent)
    , directory_(directory.isEmpty()
                     ? QStandardPaths::writableLocation(QStandardPaths::AppDataLocation) + QStringLiteral("/pins")
                     : std::move(directory))
{
}

QString PinStore::pinFilePath(const QString &memberId) const
{
    const QByteArray digest = QCryptographicHash::hash(memberId.toUtf8(), QCryptographicHash::Sha256).toHex();
    return QDir(directory_).filePath(QString::fromLatin1(digest) + QStringLiteral(".pin.json"));
}

bool PinStore::isValidPin(const QString &pin)
{
    if (pin.size() < kMinLength || pin.size() > kMaxLength) return false;
    for (const QChar character : pin) {
        if (character < QLatin1Char('0') || character > QLatin1Char('9')) return false;
    }
    return true;
}

QDateTime PinStore::now() const
{
    return clock_ ? clock_() : QDateTime::currentDateTimeUtc();
}

bool PinStore::hasPin(const QString &memberId) const
{
    if (memberId.isEmpty()) return false;
    const QString path = pinFilePath(memberId);
    const QFileInfo info(path);
    return info.exists() || info.isSymLink();
}

bool PinStore::readStored(const QString &memberId, Stored &stored, bool *found, QString *error) const
{
    if (found != nullptr) *found = false;
    const QString path = pinFilePath(memberId);
    const QFileInfo info(path);
    if (!info.exists() && !info.isSymLink()) {
        setError(error, {});
        return true;
    }
    QString readError;
    const auto contents = readPrivateFile(path, &readError);
    if (!contents) {
        setError(error, readError);
        return false;
    }
    QJsonParseError parseError{};
    const QJsonDocument document = QJsonDocument::fromJson(*contents, &parseError);
    if (parseError.error != QJsonParseError::NoError || !document.isObject()) {
        setError(error, QStringLiteral("The PIN file for member %1 is malformed.").arg(memberId));
        return false;
    }
    const QJsonObject json = document.object();
    if (json.value(QStringLiteral("version")).toInt() != 1) {
        setError(error, QStringLiteral("The PIN file for member %1 has an unknown version.").arg(memberId));
        return false;
    }
    stored.salt = QByteArray::fromBase64(json.value(QStringLiteral("salt")).toString().toLatin1());
    stored.hash = QByteArray::fromBase64(json.value(QStringLiteral("hash")).toString().toLatin1());
    stored.memoryKiB = static_cast<quint32>(json.value(QStringLiteral("memoryKiB")).toDouble(kMemoryKiB));
    stored.iterations = static_cast<quint32>(json.value(QStringLiteral("iterations")).toDouble(kIterations));
    stored.lanes = static_cast<quint32>(json.value(QStringLiteral("lanes")).toDouble(kLanes));
    stored.failedAttempts = json.value(QStringLiteral("failedAttempts")).toInt(0);
    stored.lockedUntilMs = static_cast<qint64>(json.value(QStringLiteral("lockedUntilMs")).toDouble(0));
    const bool parametersValid = stored.memoryKiB >= 8 * stored.lanes && stored.memoryKiB <= 1024 * 1024
                                 && stored.iterations >= 1 && stored.iterations <= 100
                                 && stored.lanes >= 1 && stored.lanes <= 16;
    if (stored.salt.size() != kSaltBytes || stored.hash.size() != kHashBytes || !parametersValid
        || stored.failedAttempts < 0 || stored.lockedUntilMs < 0) {
        setError(error, QStringLiteral("The PIN file for member %1 is malformed.").arg(memberId));
        return false;
    }
    if (found != nullptr) *found = true;
    setError(error, {});
    return true;
}

bool PinStore::saveStored(const QString &memberId, const Stored &stored, QString *error) const
{
    const QJsonObject json{
        {QStringLiteral("version"), 1},
        {QStringLiteral("salt"), QString::fromLatin1(stored.salt.toBase64())},
        {QStringLiteral("hash"), QString::fromLatin1(stored.hash.toBase64())},
        {QStringLiteral("memoryKiB"), static_cast<double>(stored.memoryKiB)},
        {QStringLiteral("iterations"), static_cast<double>(stored.iterations)},
        {QStringLiteral("lanes"), static_cast<double>(stored.lanes)},
        {QStringLiteral("failedAttempts"), stored.failedAttempts},
        {QStringLiteral("lockedUntilMs"), static_cast<double>(stored.lockedUntilMs)},
    };
    return writePrivateFile(pinFilePath(memberId), QJsonDocument(json).toJson(QJsonDocument::Compact), true, error);
}

std::optional<QByteArray> PinStore::derive(const QString &pin, const Stored &stored, QString *error) const
{
    EVP_KDF *kdf = EVP_KDF_fetch(nullptr, "ARGON2ID", nullptr);
    if (kdf == nullptr) {
        setError(error, QStringLiteral("OpenSSL does not provide Argon2id."));
        return std::nullopt;
    }
    EVP_KDF_CTX *context = EVP_KDF_CTX_new(kdf);
    EVP_KDF_free(kdf);
    if (context == nullptr) {
        setError(error, QStringLiteral("Could not open the Argon2id context."));
        return std::nullopt;
    }

    const QByteArray pass = pin.toUtf8();
    QByteArray salt = stored.salt;
    quint32 memoryKiB = stored.memoryKiB;
    quint32 iterations = stored.iterations;
    quint32 lanes = stored.lanes;
    quint32 threads = 1;
    OSSL_PARAM params[8];
    int index = 0;
    params[index++] = OSSL_PARAM_construct_octet_string(OSSL_KDF_PARAM_PASSWORD,
                                                        const_cast<char *>(pass.constData()),
                                                        static_cast<size_t>(pass.size()));
    params[index++] = OSSL_PARAM_construct_octet_string(OSSL_KDF_PARAM_SALT, salt.data(),
                                                        static_cast<size_t>(salt.size()));
    params[index++] = OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_ARGON2_MEMCOST, &memoryKiB);
    params[index++] = OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_ITER, &iterations);
    params[index++] = OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_ARGON2_LANES, &lanes);
    params[index++] = OSSL_PARAM_construct_uint32(OSSL_KDF_PARAM_THREADS, &threads);
    params[index++] = OSSL_PARAM_construct_end();

    QByteArray derived(kHashBytes, Qt::Uninitialized);
    const int result = EVP_KDF_derive(context, reinterpret_cast<unsigned char *>(derived.data()),
                                      static_cast<size_t>(derived.size()), params);
    EVP_KDF_CTX_free(context);
    if (result <= 0) {
        setError(error, QStringLiteral("Could not derive the Argon2id hash."));
        return std::nullopt;
    }
    setError(error, {});
    return derived;
}

PinStore::Result PinStore::verifyStored(const QString &memberId, Stored &stored, const QString &pin, bool *matched)
{
    if (matched != nullptr) *matched = false;
    const qint64 nowMs = now().toUTC().toMSecsSinceEpoch();
    if (stored.lockedUntilMs > nowMs) {
        Result result;
        result.status = Status::Locked;
        result.remainingAttempts = 0;
        result.lockedForSeconds = lockSecondsRemaining(stored.lockedUntilMs, nowMs);
        return result;
    }
    bool dirty = false;
    if (stored.lockedUntilMs != 0) {
        stored.lockedUntilMs = 0;
        stored.failedAttempts = 0;
        dirty = true;
    }
    if (stored.failedAttempts >= kMaxFailedAttempts) {
        stored.lockedUntilMs = nowMs + qint64(kLockoutSeconds) * 1000;
        dirty = true;
        QString saveError;
        if (!saveStored(memberId, stored, &saveError)) {
            Result result;
            result.status = Status::Error;
            result.error = saveError;
            return result;
        }
        Result result;
        result.status = Status::Locked;
        result.remainingAttempts = 0;
        result.lockedForSeconds = kLockoutSeconds;
        return result;
    }

    QString deriveError;
    const auto derived = derive(pin, stored, &deriveError);
    if (!derived) {
        Result result;
        result.status = Status::Error;
        result.error = deriveError;
        return result;
    }
    const bool equals = derived->size() == stored.hash.size()
                        && CRYPTO_memcmp(derived->constData(), stored.hash.constData(),
                                         static_cast<size_t>(stored.hash.size())) == 0;
    if (equals) {
        if (matched != nullptr) *matched = true;
        if (dirty || stored.failedAttempts != 0 || stored.lockedUntilMs != 0) {
            stored.failedAttempts = 0;
            stored.lockedUntilMs = 0;
            QString saveError;
            if (!saveStored(memberId, stored, &saveError)) {
                Result result;
                result.status = Status::Error;
                result.error = saveError;
                return result;
            }
        }
        Result result;
        result.status = Status::Ok;
        result.remainingAttempts = kMaxFailedAttempts;
        return result;
    }

    ++stored.failedAttempts;
    if (stored.failedAttempts >= kMaxFailedAttempts) {
        stored.lockedUntilMs = nowMs + qint64(kLockoutSeconds) * 1000;
        QString saveError;
        if (!saveStored(memberId, stored, &saveError)) {
            Result result;
            result.status = Status::Error;
            result.error = saveError;
            return result;
        }
        Result result;
        result.status = Status::Locked;
        result.remainingAttempts = 0;
        result.lockedForSeconds = kLockoutSeconds;
        return result;
    }
    QString saveError;
    if (!saveStored(memberId, stored, &saveError)) {
        Result result;
        result.status = Status::Error;
        result.error = saveError;
        return result;
    }
    Result result;
    result.status = Status::Wrong;
    result.remainingAttempts = kMaxFailedAttempts - stored.failedAttempts;
    return result;
}

PinStore::Result PinStore::verifyPin(const QString &memberId, const QString &pin)
{
    Result result;
    if (memberId.isEmpty()) {
        result.status = Status::Error;
        result.error = QStringLiteral("No member was named.");
        return result;
    }
    Stored stored;
    bool found = false;
    QString loadError;
    if (!readStored(memberId, stored, &found, &loadError)) {
        result.status = Status::Error;
        result.error = loadError;
        return result;
    }
    if (!found) {
        result.status = Status::NoPin;
        result.remainingAttempts = kMaxFailedAttempts;
        return result;
    }
    bool matched = false;
    return verifyStored(memberId, stored, pin, &matched);
}

PinStore::Result PinStore::changePin(const QString &memberId, const QString &currentPin, const QString &newPin)
{
    Result result;
    if (memberId.isEmpty()) {
        result.status = Status::Error;
        result.error = QStringLiteral("No member was named.");
        return result;
    }
    if (!isValidPin(newPin)) {
        result.status = Status::InvalidPin;
        result.error = QStringLiteral("A PIN is 4 to 12 digits.");
        return result;
    }
    Stored stored;
    bool found = false;
    QString loadError;
    if (!readStored(memberId, stored, &found, &loadError)) {
        result.status = Status::Error;
        result.error = loadError;
        return result;
    }
    if (found) {
        Result checked = verifyPin(memberId, currentPin);
        if (!checked.ok()) {
            if (checked.status == Status::Wrong) {
                checked.error = QStringLiteral("The current PIN is incorrect.");
            }
            return checked;
        }
    }

    Stored next;
    next.memoryKiB = kMemoryKiB;
    next.iterations = kIterations;
    next.lanes = kLanes;
    next.salt = QByteArray(kSaltBytes, Qt::Uninitialized);
    if (RAND_bytes(reinterpret_cast<unsigned char *>(next.salt.data()), next.salt.size()) != 1) {
        result.status = Status::Error;
        result.error = QStringLiteral("Could not generate a PIN salt.");
        return result;
    }
    QString deriveError;
    const auto hash = derive(newPin, next, &deriveError);
    if (!hash) {
        result.status = Status::Error;
        result.error = deriveError;
        return result;
    }
    next.hash = *hash;
    QString saveError;
    if (!saveStored(memberId, next, &saveError)) {
        result.status = Status::Error;
        result.error = saveError;
        return result;
    }
    emit pinChanged(memberId);
    result.status = Status::Ok;
    result.remainingAttempts = kMaxFailedAttempts;
    return result;
}

bool PinStore::erasePin(const QString &memberId, QString *error)
{
    if (memberId.isEmpty()) {
        setError(error, {});
        return true;
    }
    const QString path = pinFilePath(memberId);
    const QFileInfo info(path);
    if (!info.exists() && !info.isSymLink()) {
        setError(error, {});
        return true;
    }
    if (!QFile::remove(path)) {
        setError(error, QStringLiteral("Could not remove the PIN file %1.").arg(path));
        return false;
    }
    emit pinChanged(memberId);
    setError(error, {});
    return true;
}

bool PinStore::isLocked(const QString &memberId, int *lockedForSeconds) const
{
    if (lockedForSeconds != nullptr) *lockedForSeconds = 0;
    if (memberId.isEmpty()) return false;
    Stored stored;
    bool found = false;
    QString error;
    if (!readStored(memberId, stored, &found, &error) || !found) return false;
    const qint64 nowMs = now().toUTC().toMSecsSinceEpoch();
    const int seconds = lockSecondsRemaining(stored.lockedUntilMs, nowMs);
    if (lockedForSeconds != nullptr) *lockedForSeconds = seconds;
    return seconds > 0;
}

int PinStore::remainingAttempts(const QString &memberId) const
{
    if (memberId.isEmpty()) return kMaxFailedAttempts;
    Stored stored;
    bool found = false;
    QString error;
    if (!readStored(memberId, stored, &found, &error) || !found) return kMaxFailedAttempts;
    const qint64 nowMs = now().toUTC().toMSecsSinceEpoch();
    if (stored.lockedUntilMs > nowMs) return 0;
    return std::max(0, kMaxFailedAttempts - stored.failedAttempts);
}

void PinStore::setClock(std::function<QDateTime()> clock)
{
    clock_ = std::move(clock);
}

} // namespace baander::core
