#pragma once

#include "core/bridge/openssl_pin_hasher.h"
#include "core/bridge/qt_storage.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/pin_store.h"

#include <QObject>
#include <QString>

namespace baander::core {

/** The PINs of the client core's PinStore, in 0600 files beside the member store. */
class PinStore : public QObject
{
    Q_OBJECT

public:
    static constexpr int kMaxFailedAttempts = client::PinStore::kAttempts;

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
        /** What to show, empty when all is well. */
        QString error;

        bool ok() const { return status == Status::Ok; }
    };

    /** The directory is the `pins` one of the data directory, as for the member store. */
    explicit PinStore(const QString &directory = {}, QObject *parent = nullptr);

    client::PinStore &core() { return pins_; }

    QString directory() const { return storage_.path("pins"); }
    QString pinFilePath(const QString &memberId) const;

    bool hasPin(const QString &memberId) const;
    Result verifyPin(const QString &memberId, const QString &pin);
    Result changePin(const QString &memberId, const QString &currentPin, const QString &newPin);
    Result setPin(const QString &memberId, const QString &newPin) { return changePin(memberId, {}, newPin); }

    /** Removes a PIN file. Call only after phone re-approval or when the member leaves the box. */
    bool erasePin(const QString &memberId, QString *error = nullptr);

    bool isLocked(const QString &memberId, int *lockedForSeconds = nullptr) const;
    int remainingAttempts(const QString &memberId) const;

signals:
    void pinChanged(const QString &memberId);

private:
    QtPrivateStorage storage_;
    OpenSslPinHasher hasher_;
    client::PinStore pins_;
    client::Scope scope_;
};

} // namespace baander::core
