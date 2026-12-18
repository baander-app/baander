#include "core/member_settings_model.h"

#include <QPointer>

namespace baander::core {

namespace {

QString describePinFailure(const PinStore::Result &result)
{
    switch (result.status) {
    case PinStore::Status::InvalidPin:
        return QStringLiteral("A PIN is 4 to 12 digits.");
    case PinStore::Status::Wrong:
        if (result.remainingAttempts > 0) {
            return QStringLiteral("That PIN is incorrect. %1 attempts left.").arg(result.remainingAttempts);
        }
        return QStringLiteral("That PIN is incorrect.");
    case PinStore::Status::Locked:
        return QStringLiteral("Locked for %1 seconds.").arg(result.lockedForSeconds);
    case PinStore::Status::NoPin:
        return QStringLiteral("This member has no PIN.");
    case PinStore::Status::Error:
        return result.error.isEmpty() ? QStringLiteral("The PIN could not be checked.") : result.error;
    case PinStore::Status::Ok:
        break;
    }
    return {};
}

} // namespace

MemberSettingsModel::MemberSettingsModel(MemberStore &store, PinStore &pins, PinService &pinService,
                                         KeyStorage &keyStorage, QObject *parent)
    : QObject(parent)
    , store_(store)
    , pins_(pins)
    , pinService_(pinService)
    , keyStorage_(keyStorage)
{
    connect(&store_, &MemberStore::membersChanged, this, [this] {
        if (!memberId_.isEmpty() && !store_.find(memberId_)) memberId_.clear();
        emit changed();
    });
    connect(&pins_, &PinStore::pinChanged, this, [this](const QString &memberId) {
        if (memberId_.isEmpty() || memberId == memberId_) emit changed();
    });
}

void MemberSettingsModel::setMemberId(const QString &memberId)
{
    if (memberId_ == memberId) return;
    memberId_ = memberId;
    setErrorMessage({});
    emit changed();
}

QString MemberSettingsModel::displayName() const
{
    const auto member = store_.find(memberId_);
    if (!member) return {};
    return member->displayName.isEmpty() ? member->id : member->displayName;
}

QString MemberSettingsModel::avatar() const
{
    const auto member = store_.find(memberId_);
    return member ? member->avatar : QString();
}

bool MemberSettingsModel::hasPin() const
{
    if (memberId_.isEmpty()) return false;
    return pins_.hasPin(memberId_);
}

bool MemberSettingsModel::pinLocked() const
{
    return lockedForSeconds() > 0;
}

int MemberSettingsModel::lockedForSeconds() const
{
    if (memberId_.isEmpty()) return 0;
    int seconds = 0;
    pins_.isLocked(memberId_, &seconds);
    return seconds;
}

QString MemberSettingsModel::keyStorageBackend() const
{
    return keyStorage_.status().newKeyBackend == KeyBackend::Tpm ? QStringLiteral("tpm") : QStringLiteral("file");
}

QString MemberSettingsModel::keyStorageSummary() const
{
    return keyStorage_.status().summary;
}

void MemberSettingsModel::setErrorMessage(const QString &message)
{
    if (errorMessage_ == message) return;
    errorMessage_ = message;
    emit errorMessageChanged();
}

bool MemberSettingsModel::applyPinResult(const PinStore::Result &result)
{
    if (result.ok()) {
        setErrorMessage({});
        emit changed();
        return true;
    }
    setErrorMessage(describePinFailure(result));
    emit changed();
    return false;
}

bool MemberSettingsModel::setPin(const QString &newPin)
{
    if (memberId_.isEmpty()) {
        setErrorMessage(QStringLiteral("No member is selected."));
        return false;
    }
    return applyPinResult(pinService_.setPin(memberId_, newPin));
}

bool MemberSettingsModel::changePin(const QString &currentPin, const QString &newPin)
{
    if (memberId_.isEmpty()) {
        setErrorMessage(QStringLiteral("No member is selected."));
        return false;
    }
    return applyPinResult(pinService_.changePin(memberId_, currentPin, newPin));
}

void MemberSettingsModel::clearPin()
{
    if (memberId_.isEmpty()) {
        setErrorMessage(QStringLiteral("No member is selected."));
        return;
    }
    if (clearingPin_) return;
    if (!pins_.hasPin(memberId_)) {
        setErrorMessage(QStringLiteral("This member has no PIN to clear."));
        return;
    }
    clearingPin_ = true;
    setErrorMessage({});
    emit clearingPinChanged();
    QPointer<MemberSettingsModel> self(this);
    pinService_.requestClearPin(memberId_, QString(), [self](bool ok, const QString &error) {
        if (!self) return;
        self->clearingPin_ = false;
        self->setErrorMessage(ok ? QString() : error);
        emit self->clearingPinChanged();
        emit self->changed();
        emit self->clearPinFinished(ok, error);
    });
}

} // namespace baander::core
