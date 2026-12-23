#include "core/member_settings_model.h"

#include "core/bridge/convert.h"

namespace baander::core {

MemberSettingsModel::MemberSettingsModel(MemberStore &store, PinStore &pins, PinService &pinService, KeyStorage &keyStorage, QObject *parent)
    : QObject(parent)
    , pins_(pins)
    , keyStorage_(keyStorage)
    , settings_(store.core(), pins.core(), pinService.core())
{
    scope_.connect(settings_.changed, [this] {
        emit errorMessageChanged();
        emit clearingPinChanged();
        emit changed();
    });
    scope_.connect(settings_.pinCleared, [this](const std::optional<client::Failure> &failure) {
        emit clearPinFinished(!failure, failure ? toQt(failure->message) : QString());
    });
}

QString MemberSettingsModel::memberId() const
{
    return toQt(settings_.memberId());
}

void MemberSettingsModel::setMemberId(const QString &memberId)
{
    settings_.select(toCore(memberId));
}

QString MemberSettingsModel::displayName() const
{
    const auto member = settings_.member();
    return member ? toQt(member->shownName()) : QString();
}

QString MemberSettingsModel::avatar() const
{
    const auto member = settings_.member();
    return member ? toQt(member->avatar) : QString();
}

bool MemberSettingsModel::hasPin() const
{
    return settings_.member() && pins_.hasPin(memberId());
}

int MemberSettingsModel::lockedForSeconds() const
{
    int seconds = 0;
    if (settings_.member()) pins_.isLocked(memberId(), &seconds);
    return seconds;
}

QString MemberSettingsModel::keyStorageBackend() const
{
    return keyBackendName(keyStorage_.status().newKeyBackend);
}

QString MemberSettingsModel::keyStorageSummary() const
{
    return keyStorage_.status().summary;
}

QString MemberSettingsModel::errorMessage() const
{
    return toQt(settings_.message());
}

bool MemberSettingsModel::changePin(const QString &currentPin, const QString &newPin)
{
    return settings_.changePin(toCore(currentPin), toCore(newPin));
}

} // namespace baander::core
