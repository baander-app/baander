#include "baander/client/media/audio_outputs.h"

#include <algorithm>
#include <utility>

namespace baander::client {

void AudioOutputs::setApiClient(ApiClient *api)
{
    api_ = api;
    reading_.restart();
    assignments_.clear();
    applied_.clear();
}

void AudioOutputs::setDeviceId(std::string deviceId)
{
    if (deviceId_ == deviceId) return;
    deviceId_ = std::move(deviceId);
    refresh();
    deviceIdChanged();
}

void AudioOutputs::restore(const Json &state)
{
    selected_ = {.name = state["name"].string(), .label = state["label"].string()};
    connected_ = false;
    known_ = false;
    missing_ = false;
    refresh();
    auto then = scope_.callback([this] { useAssignment(); });
    selectedChanged();
    then();
}

Json AudioOutputs::state() const
{
    if (selected_.name.empty()) return Json::object();
    return Json::object({{"name", selected_.name}, {"label", selected_.label}});
}

void AudioOutputs::setAvailable(std::vector<AudioOutput> outputs)
{
    known_ = true;
    auto then = scope_.callback([this] { followSelected(); });
    if (std::exchange(available_, outputs) != outputs) availableChanged();
    then();
}

void AudioOutputs::followSelected()
{
    if (selected_.name.empty()) return;
    const bool present = std::ranges::contains(available_, selected_.name, &AudioOutput::name);
    if (present == connected_ && missing_ == !present) return;
    connected_ = present;
    const bool returning = std::exchange(missing_, !present) && present;
    auto use = scope_.callback([this] { useAssignment(); });
    auto tell = scope_.callback([this, present, returning] {
        if (!present) lost(selected_.label);
        else if (returning) returned(selected_.label);
    });
    selectedChanged();
    use();
    tell();
}

void AudioOutputs::select(const std::string &name)
{
    const auto output = std::ranges::find(available_, name, &AudioOutput::name);
    if (!name.empty() && output == available_.end()) return;
    selected_ = name.empty() ? AudioOutput() : *output;
    connected_ = !name.empty();
    missing_ = false;
    refresh();
    auto then = scope_.callback([this] { useAssignment(); });
    selectedChanged();
    then();
}

void AudioOutputs::useAssignment()
{
    const auto found = assignments_.find(output());
    const Assignment assignment = found == assignments_.end() ? Assignment() : found->second;
    const std::string applying = output().empty() ? std::string() : output() + '\n' + assignment.profileId;
    if (std::exchange(applied_, applying) != applying
        || (!assignment.profileId.empty() && settings_.profileId() == assignment.profileId)) {
        settings_.useProfile(assignment.profileId, assignment.payload);
    }
}

void AudioOutputs::read(std::string path, std::function<void(const Json &data)> done)
{
    ApiRequest request;
    request.path = std::move(path);
    api_->send(std::move(request), reading_.callback([done = std::move(done)](const ApiAnswer &answer) {
        // Without an answer the assignments read before stay in use.
        if (answer.ok()) done(answer.json()["data"]);
    }));
}

void AudioOutputs::refresh()
{
    if (api_ == nullptr || deviceId_.empty() || selected_.name.empty()) return;
    reading_.restart();
    read("/api/devices", [this](const Json &devices) {
        const auto own = std::ranges::find_if(devices.items(), [this](const Json &row) { return row["deviceId"].string() == deviceId_; });
        const std::string device = own == devices.items().end() ? std::string() : (*own)["publicId"].string();
        read("/api/user/eq-output-assignments/", [this, device](const Json &assigned) {
            read("/api/user/eq-profiles/", [this, device, assignments = assigned["assignments"]](const Json &stored) {
                readAssignments(device, assignments, stored["profiles"]);
            });
        });
    });
}

void AudioOutputs::readAssignments(const std::string &device, const Json &assignments, const Json &profiles)
{
    std::map<std::string, Json> payloads;
    for (const Json &profile : profiles.items()) payloads.insert_or_assign(profile["publicId"].string(), profile["payload"]);
    assignments_.clear();
    for (const Json &assignment : assignments.items()) {
        const auto profile = payloads.find(assignment["profilePublicId"].string());
        if (device.empty() || assignment["devicePublicId"].string() != device || profile == payloads.end()) continue;
        assignments_.insert_or_assign(assignment["outputKey"].string(), Assignment{.profileId = profile->first, .payload = profile->second});
    }
    useAssignment();
}

} // namespace baander::client
