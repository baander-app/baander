#include "playback/audio_settings.h"

#include "core/bridge/convert.h"

namespace baander::playback {

namespace {

client::Json payloadToCore(const QVariantMap &payload)
{
    return core::jsonToCore(QJsonObject::fromVariantMap(payload));
}

QVariantMap payloadToQt(const client::Json &payload)
{
    return core::objectToQt(payload).toVariantMap();
}

} // namespace

AudioSettings::AudioSettings(QObject *parent)
    : QObject(parent)
{
    scope_.connect(settings_.savedChanged, [this] { emit savedChanged(); });
    scope_.connect(settings_.profileChanged, [this] { emit profileChanged(); });
    scope_.connect(settings_.draftChanged, [this] { emit draftChanged(); });
    scope_.connect(settings_.audibleChanged, [this] { emit audibleChanged(); });
}

QVariantMap AudioSettings::saved() const
{
    return payloadToQt(settings_.saved());
}

QString AudioSettings::profileId() const
{
    return core::toQt(settings_.profileId());
}

QVariantMap AudioSettings::profile() const
{
    return payloadToQt(settings_.profile());
}

QVariantMap AudioSettings::draft() const
{
    return payloadToQt(settings_.draft());
}

QString AudioSettings::draftProfileId() const
{
    return core::toQt(settings_.draftProfileId());
}

QVariantMap AudioSettings::audible() const
{
    return payloadToQt(settings_.audible());
}

void AudioSettings::setSaved(const QVariantMap &payload, int version)
{
    settings_.setSaved(payloadToCore(payload), version);
}

void AudioSettings::useProfile(const QString &id, const QVariantMap &payload)
{
    settings_.useProfile(core::toCore(id), payloadToCore(payload));
}

void AudioSettings::setDraft(const QVariantMap &payload, int version, const QString &profileId)
{
    settings_.setDraft(payloadToCore(payload), version, core::toCore(profileId));
}

} // namespace baander::playback
