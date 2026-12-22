#include "playback/audio_settings.h"

#include <utility>

namespace baander::playback {

void AudioSettings::publish(const QVariantMap &previouslyAudible)
{
    if (audible() != previouslyAudible) emit audibleChanged();
}

void AudioSettings::setSaved(const QVariantMap &payload, int version)
{
    if (saved_ == payload && savedVersion_ == version) return;
    const QVariantMap before = audible();
    saved_ = payload;
    savedVersion_ = version;
    emit savedChanged();
    publish(before);
}

void AudioSettings::useProfile(const QString &id, const QVariantMap &payload)
{
    if (id.isEmpty()) {
        useSaved();
        return;
    }
    QVariantMap complete = payload.contains(QStringLiteral("schemaVersion")) ? QVariantMap() : saved_;
    complete.insert(payload);
    if (profileId_ == id && profile_ == complete) return;
    const QVariantMap before = audible();
    profileId_ = id;
    profile_ = complete;
    emit profileChanged();
    publish(before);
}

void AudioSettings::useSaved()
{
    if (profileId_.isEmpty()) return;
    const QVariantMap before = audible();
    profileId_.clear();
    profile_.clear();
    emit profileChanged();
    publish(before);
}

void AudioSettings::setDraft(const QVariantMap &payload, int version, const QString &profileId)
{
    if (payload.isEmpty()) return;
    const QVariantMap before = audible();
    draft_ = payload;
    draftVersion_ = version;
    draftProfileId_ = profileId;
    emit draftChanged();
    publish(before);
}

void AudioSettings::discardDraft()
{
    if (draft_.isEmpty()) return;
    const QVariantMap before = audible();
    draft_.clear();
    draftVersion_ = 0;
    draftProfileId_.clear();
    emit draftChanged();
    publish(before);
}

void AudioSettings::reset()
{
    const QVariantMap before = audible();
    const bool hadDraft = !std::exchange(draft_, {}).isEmpty();
    draftVersion_ = 0;
    draftProfileId_.clear();
    const bool hadProfile = !std::exchange(profileId_, {}).isEmpty();
    profile_.clear();
    const bool hadSaved = !std::exchange(saved_, {}).isEmpty();
    savedVersion_ = 0;
    if (hadDraft) emit draftChanged();
    if (hadProfile) emit profileChanged();
    if (hadSaved) emit savedChanged();
    publish(before);
}

} // namespace baander::playback
