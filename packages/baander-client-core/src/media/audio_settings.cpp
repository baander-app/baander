#include "baander/client/media/audio_settings.h"

#include <utility>

namespace baander::client {

void AudioSettings::announce(std::vector<Signal<> *> changed, const Json &previouslyAudible)
{
    if (audible() != previouslyAudible) changed.push_back(&audibleChanged);
    auto emit = scope_.callback([](Signal<> *signal) { (*signal)(); });
    for (Signal<> *signal : changed) emit(signal);
}

void AudioSettings::setSaved(Json payload, int version)
{
    if (saved_ == payload && savedVersion_ == version) return;
    const Json before = audible();
    saved_ = std::move(payload);
    savedVersion_ = version;
    announce({&savedChanged}, before);
}

void AudioSettings::useProfile(std::string id, const Json &payload)
{
    if (id.empty()) return useSaved();
    Json complete = payload.contains("schemaVersion") ? Json::object() : saved_;
    for (const auto &[name, value] : payload.members()) complete.set(name, value);
    if (profileId_ == id && profile_ == complete) return;
    const Json before = audible();
    profileId_ = std::move(id);
    profile_ = std::move(complete);
    announce({&profileChanged}, before);
}

void AudioSettings::useSaved()
{
    if (profileId_.empty()) return;
    const Json before = audible();
    profileId_.clear();
    profile_ = Json::object();
    announce({&profileChanged}, before);
}

void AudioSettings::setDraft(Json payload, int version, std::string profileId)
{
    if (payload.empty()) return;
    const Json before = audible();
    draft_ = std::move(payload);
    draftVersion_ = version;
    draftProfileId_ = std::move(profileId);
    announce({&draftChanged}, before);
}

void AudioSettings::discardDraft()
{
    if (draft_.empty()) return;
    const Json before = audible();
    draft_ = Json::object();
    draftVersion_ = 0;
    draftProfileId_.clear();
    announce({&draftChanged}, before);
}

void AudioSettings::reset()
{
    const Json before = audible();
    std::vector<Signal<> *> changed;
    if (!std::exchange(draft_, Json::object()).empty()) changed.push_back(&draftChanged);
    draftVersion_ = 0;
    draftProfileId_.clear();
    if (!std::exchange(profileId_, {}).empty()) changed.push_back(&profileChanged);
    profile_ = Json::object();
    if (!std::exchange(saved_, Json::object()).empty()) changed.push_back(&savedChanged);
    savedVersion_ = 0;
    announce(std::move(changed), before);
}

} // namespace baander::client
