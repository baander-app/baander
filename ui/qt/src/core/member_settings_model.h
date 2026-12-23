#pragma once

#include "core/key_storage.h"
#include "core/member_store.h"
#include "core/pin_service.h"
#include "core/pin_store.h"

#include "baander/client/base/scope.h"
#include "baander/client/members/member_settings.h"

#include <QObject>
#include <QString>

namespace baander::core {

/** The client core's MemberSettings in Qt's types, with where this device keeps new sign-in keys. */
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
    MemberSettingsModel(MemberStore &store, PinStore &pins, PinService &pinService, KeyStorage &keyStorage, QObject *parent = nullptr);

    QString memberId() const;
    void setMemberId(const QString &memberId);
    QString displayName() const;
    QString avatar() const;
    bool hasPin() const;
    bool pinLocked() const { return lockedForSeconds() > 0; }
    int lockedForSeconds() const;
    QString keyStorageBackend() const;
    QString keyStorageSummary() const;
    QString errorMessage() const;
    bool clearingPin() const { return settings_.isClearingPin(); }

    Q_INVOKABLE bool setPin(const QString &newPin) { return changePin({}, newPin); }
    Q_INVOKABLE bool changePin(const QString &currentPin, const QString &newPin);
    Q_INVOKABLE void clearPin() { settings_.clearPin(); }

signals:
    void changed();
    void keyStorageChanged();
    void errorMessageChanged();
    void clearingPinChanged();
    void clearPinFinished(bool ok, const QString &error);

private:
    PinStore &pins_;
    KeyStorage &keyStorage_;
    client::MemberSettings settings_;
    client::Scope scope_;
};

} // namespace baander::core
