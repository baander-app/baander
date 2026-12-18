#pragma once

#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/pin_service.h"
#include "core/pin_store.h"

#include <QObject>
#include <QString>

namespace baander::core {

/**
 * Member settings for one entry: its PIN state and change/clear actions, plus the box's key
 * storage backend and summary in use for new sign-in keys.
 */
class MemberSettingsModel : public QObject
{
    Q_OBJECT
    Q_PROPERTY(QString memberId READ memberId WRITE setMemberId NOTIFY changed)
    Q_PROPERTY(QString displayName READ displayName NOTIFY changed)
    Q_PROPERTY(QString avatar READ avatar NOTIFY changed)
    Q_PROPERTY(bool hasPin READ hasPin NOTIFY changed)
    Q_PROPERTY(bool pinLocked READ pinLocked NOTIFY changed)
    Q_PROPERTY(int lockedForSeconds READ lockedForSeconds NOTIFY changed)
    Q_PROPERTY(QString keyStorageBackend READ keyStorageBackend NOTIFY keyStorageChanged)
    Q_PROPERTY(QString keyStorageSummary READ keyStorageSummary NOTIFY keyStorageChanged)
    Q_PROPERTY(QString errorMessage READ errorMessage NOTIFY errorMessageChanged)
    Q_PROPERTY(bool clearingPin READ clearingPin NOTIFY clearingPinChanged)

public:
    MemberSettingsModel(MemberStore &store, PinStore &pins, PinService &pinService,
                        KeyStorage &keyStorage, QObject *parent = nullptr);

    QString memberId() const { return memberId_; }
    void setMemberId(const QString &memberId);
    QString displayName() const;
    QString avatar() const;
    bool hasPin() const;
    bool pinLocked() const;
    int lockedForSeconds() const;
    QString keyStorageBackend() const;
    QString keyStorageSummary() const;
    QString errorMessage() const { return errorMessage_; }
    bool clearingPin() const { return clearingPin_; }

    Q_INVOKABLE bool setPin(const QString &newPin);
    Q_INVOKABLE bool changePin(const QString &currentPin, const QString &newPin);
    Q_INVOKABLE void clearPin();

signals:
    void changed();
    void keyStorageChanged();
    void errorMessageChanged();
    void clearingPinChanged();
    void clearPinFinished(bool ok, const QString &error);

private:
    bool applyPinResult(const PinStore::Result &result);
    void setErrorMessage(const QString &message);

    MemberStore &store_;
    PinStore &pins_;
    PinService &pinService_;
    KeyStorage &keyStorage_;
    QString memberId_;
    QString errorMessage_;
    bool clearingPin_ = false;
};

} // namespace baander::core
