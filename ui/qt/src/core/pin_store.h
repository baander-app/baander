#pragma once

#include <QByteArray>
#include <QDateTime>
#include <QObject>
#include <QString>

#include <functional>
#include <optional>

namespace baander::core {

/**
 * Per-member entry PINs kept as salted Argon2id hashes in 0600 files beside the member store.
 * Five wrong attempts lock only that member's entry for 60 seconds, and the lock persists
 * across restarts. Changing an existing PIN requires the current PIN; clearing one is reserved
 * for the phone re-approval flow in PinService or member removal.
 */
class PinStore : public QObject
{
    Q_OBJECT

public:
    static constexpr int kMinLength = 4;
    static constexpr int kMaxLength = 12;
    static constexpr int kMaxFailedAttempts = 5;
    static constexpr int kLockoutSeconds = 60;
    static constexpr quint32 kMemoryKiB = 19456;
    static constexpr quint32 kIterations = 2;
    static constexpr quint32 kLanes = 1;
    static constexpr int kSaltBytes = 16;
    static constexpr int kHashBytes = 32;

    enum class Status {
        Ok,
        NoPin,
        Wrong,
        Locked,
        InvalidPin,
        Error,
    };
    Q_ENUM(Status)

    struct Result
    {
        Status status = Status::Error;
        int remainingAttempts = kMaxFailedAttempts;
        int lockedForSeconds = 0;
        QString error;

        bool ok() const { return status == Status::Ok; }
    };

    explicit PinStore(QString directory = {}, QObject *parent = nullptr);

    QString directory() const { return directory_; }
    QString pinFilePath(const QString &memberId) const;

    static bool isValidPin(const QString &pin);

    bool hasPin(const QString &memberId) const;
    Result verifyPin(const QString &memberId, const QString &pin);
    Result changePin(const QString &memberId, const QString &currentPin, const QString &newPin);
    Result setPin(const QString &memberId, const QString &newPin) { return changePin(memberId, {}, newPin); }

    /** Removes a PIN file. Call only after phone re-approval or when the member leaves the box. */
    bool erasePin(const QString &memberId, QString *error = nullptr);

    bool isLocked(const QString &memberId, int *lockedForSeconds = nullptr) const;
    int remainingAttempts(const QString &memberId) const;

    void setClock(std::function<QDateTime()> clock);

signals:
    void pinChanged(const QString &memberId);

private:
    struct Stored
    {
        QByteArray salt;
        QByteArray hash;
        quint32 memoryKiB = kMemoryKiB;
        quint32 iterations = kIterations;
        quint32 lanes = kLanes;
        int failedAttempts = 0;
        qint64 lockedUntilMs = 0;
    };

    bool readStored(const QString &memberId, Stored &stored, bool *found, QString *error) const;
    bool saveStored(const QString &memberId, const Stored &stored, QString *error) const;
    Result verifyStored(const QString &memberId, Stored &stored, const QString &pin, bool *matched);
    std::optional<QByteArray> derive(const QString &pin, const Stored &stored, QString *error) const;
    QDateTime now() const;

    QString directory_;
    std::function<QDateTime()> clock_;
};

} // namespace baander::core
