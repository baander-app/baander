#include "playback/audio_settings.h"

#include "core/bridge/convert.h"

namespace baander::playback {

AudioSettings::AudioSettings(QObject *parent)
    : QObject(parent)
{
    scope_.connect(settings_.savedChanged, [this] { emit savedChanged(); });
    scope_.connect(settings_.profileChanged, [this] { emit profileChanged(); });
    scope_.connect(settings_.draftChanged, [this] { emit draftChanged(); });
}

QVariantMap AudioSettings::saved() const
{
    return core::mapToQt(settings_.saved());
}

QString AudioSettings::profileId() const
{
    return core::toQt(settings_.profileId());
}

QVariantMap AudioSettings::profile() const
{
    return core::mapToQt(settings_.profile());
}

QVariantMap AudioSettings::draft() const
{
    return core::mapToQt(settings_.draft());
}

QString AudioSettings::draftProfileId() const
{
    return core::toQt(settings_.draftProfileId());
}

void AudioSettings::setSaved(const QVariantMap &payload, int version)
{
    settings_.setSaved(core::mapToCore(payload), version);
}

void AudioSettings::useProfile(const QString &id, const QVariantMap &payload)
{
    settings_.useProfile(core::toCore(id), core::mapToCore(payload));
}

void AudioSettings::setDraft(const QVariantMap &payload, int version, const QString &profileId)
{
    settings_.setDraft(core::mapToCore(payload), version, core::toCore(profileId));
}

} // namespace baander::playback
