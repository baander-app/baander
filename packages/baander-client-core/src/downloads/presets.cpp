#include "baander/client/downloads/presets.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <utility>

namespace baander::client {

Json::Array withPreset(Json::Array presets, const Json &preset)
{
    bool known = false;
    for (Json &entry : presets) {
        const bool isSame = entry["id"] == preset["id"];
        known |= isSame;
        if (isSame) entry = preset;
        else if (preset["isDefault"].boolean()) entry.set("isDefault", false);
    }
    if (!known) presets.push_back(preset);
    return presets;
}

DownloadPresets::DownloadPresets(ApiClient &api, DownloadRequests &requests) : api_(api), requests_(requests)
{
    scope_.connect(requests.presetSaved, [this](const std::string &deviceId, const Json &preset) {
        if (!shows(deviceId)) return;
        state_.rows = withPreset(std::move(state_.rows), preset);
        changed();
    });
    scope_.connect(requests.presetDeleted, [this](const std::string &deviceId, const std::string &presetId) {
        if (!shows(deviceId)) return;
        std::erase_if(state_.rows, [&](const Json &preset) { return preset["id"].string() == presetId; });
        changed();
    });
}

bool DownloadPresets::shows(const std::string &deviceId) const
{
    return !state_.loading && !state_.failure && deviceId == (deviceId_.empty() ? requests_.deviceId() : deviceId_);
}

void DownloadPresets::open(std::string deviceId, bool mayBeKnown)
{
    deviceId_ = std::move(deviceId);
    state_ = {.loading = true};
    ++read_;
    changed();
    if (!deviceId_.empty()) return read(deviceId_);
    if (mayBeKnown && !requests_.deviceId().empty()) return read(requests_.deviceId());
    requests_.readDevices(scope_.callback([this, id = read_](const std::optional<Failure> &failure) {
        if (id != read_) return;
        if (failure) return fail(*failure);
        if (!requests_.deviceId().empty()) return read(requests_.deviceId());
        state_.loading = false;
        changed();
    }));
}

void DownloadPresets::read(const std::string &deviceId)
{
    api_.send(getRequest("/api/devices/" + percentEncoded(deviceId) + "/download-presets"), scope_.callback([this, id = read_](const ApiAnswer &answer) {
        if (id != read_) return;
        if (!answer.ok()) return fail(failureOf(answer, {}));
        state_.rows = answer.json()["data"].items();
        state_.loading = false;
        changed();
    }));
}

void DownloadPresets::fail(Failure failure)
{
    failure.message = "Could not load the presets.";
    state_.failure = std::move(failure);
    state_.loading = false;
    changed();
}

ResourceState DownloadPresets::state() const
{
    ResourceState state = state_;
    state.total = static_cast<std::int64_t>(state.rows.size());
    const auto preferred = std::ranges::find_if(state.rows, [](const Json &preset) { return preset["isDefault"].boolean(); });
    state.value = Json::object({
        {"devices", requests_.devices()},
        {"defaultPreset", preferred == state.rows.end() ? Json() : *preferred},
    });
    return state;
}

} // namespace baander::client
