#include "baander/client/downloads/requests.h"

#include "baander/client/api/fetch.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/downloads/download_rows.h"
#include "baander/client/downloads/download_text.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr const char *kNotRegistered = "Could not register this computer for downloads. Try again.";

std::string presetsPath(const std::string &deviceId)
{
    return "/api/devices/" + percentEncoded(deviceId) + "/download-presets";
}

std::unexpected<Failure> nameMissing()
{
    return client::refused("name_missing", "Enter a name for the preset.");
}

} // namespace

DownloadRequests::DownloadRequests(Loop &loop, ApiClient &api, LocalDownloads &local, DownloadDevice device)
    : loop_(loop), api_(api), local_(local), device_(std::move(device))
{
    scope_.connect(local.accountChanged, [this] { forget(); });
}

void DownloadRequests::forget()
{
    ++account_;
    devices_.clear();
    deviceId_.clear();
    unanswered_.clear();
}

void DownloadRequests::send(ApiRequest request, Answered answered)
{
    api_.send(std::move(request), scope_.callback([this, answered = std::move(answered), account = account_](const ApiAnswer &answer) {
        if (account == account_) return answered(answer);
        ApiAnswer late;
        late.notSent = NotSent::AccountChanged;
        answered(late);
    }));
}

std::unexpected<Failure> DownloadRequests::refused(const ApiAnswer &answer, std::string_view otherwise) const
{
    return std::unexpected(downloadFailure(failureOf(answer, loop_.wallNow()), otherwise));
}

void DownloadRequests::readDevices(std::function<void(const std::optional<Failure> &)> done)
{
    send(getRequest("/api/devices"), [this, done = std::move(done)](const ApiAnswer &answer) {
        if (!answer.ok()) return done(failureOf(answer, loop_.wallNow()));
        devices_.clear();
        deviceId_.clear();
        for (const Json &device : answer.json()["data"].items()) {
            devices_.push_back(describeDevice(device, device_.id));
            if (devices_.back()["isThis"].boolean()) deviceId_ = devices_.back()["publicId"].string();
        }
        done({});
    });
}

void DownloadRequests::withDevice(std::function<void(std::expected<std::string, Failure>)> done)
{
    if (!deviceId_.empty()) return done(deviceId_);
    const auto refuse = [done](Failure failure) {
        failure.message = kNotRegistered;
        done(std::unexpected(std::move(failure)));
    };
    readDevices([this, done, refuse](const std::optional<Failure> &failure) {
        if (failure) return refuse(*failure);
        if (!deviceId_.empty()) return done(deviceId_);
        send(jsonRequest("POST", "/api/devices", Json::object({{"deviceId", device_.id}, {"name", device_.name}})),
             [this, done, refuse](const ApiAnswer &answer) {
            if (!answer.ok()) return refuse(failureOf(answer, loop_.wallNow()));
            // The answer does not have the device's public id, only the list has.
            readDevices([this, done, refuse](const std::optional<Failure> &unread) {
                if (unread || deviceId_.empty()) return refuse(unread.value_or(client::failure("device_not_registered", kNotRegistered)));
                done(deviceId_);
            });
        });
    });
}

bool DownloadRequests::canFetch(const Json &download) const
{
    return !deviceId_.empty() && download["device"].string() == deviceId_ && isReadyOnServer(download)
        && !download["transferUrl"].string().empty() && !download["sha256"].string().empty() && !download["video"].string().empty();
}

void DownloadRequests::readChoices(const Json &parameters, Done done)
{
    const Json body = withCapabilities(Json::object({{"video", parameters["video"]}}));
    send(jsonRequest("POST", "/api/downloads/choices", body), [this, done = std::move(done)](const ApiAnswer &answer) {
        if (!answer.ok()) return done(refused(answer, "Could not load the download choices."));
        done(answer.json()["data"]);
    });
}

void DownloadRequests::create(const Json &parameters, Done done)
{
    Json body = Json::object({{"video", parameters["video"]}});
    const char *what = parameters["presetId"].string().empty() ? "selection" : "presetId";
    body.set(what, parameters[what]);
    const DownloadTitle title{
        .kind = parameters["titleKind"].string(),
        .id = parameters["titleId"].string(),
        .name = parameters["title"].string(),
    };
    if (const auto device = parameters["deviceId"].maybeString()) return ask(*device, std::move(body), title, std::move(done));
    withDevice([this, body = std::move(body), title, done = std::move(done)](const std::expected<std::string, Failure> &device) {
        if (!device) return done(std::unexpected(device.error()));
        ask(*device, body, title, done);
    });
}

void DownloadRequests::ask(const std::string &deviceId, Json body, const DownloadTitle &title, Done done)
{
    const std::string asked = body.set("deviceId", deviceId).dump();
    body.set("requestId", unanswered_.try_emplace(asked, loop_.uuid()).first->second);
    const bool isForThis = deviceId == deviceId_;
    send(jsonRequest("POST", "/api/downloads", withCapabilities(std::move(body))),
         [this, asked, isForThis, title, done = std::move(done)](const ApiAnswer &answer) {
        if (!isTransientStatus(answer.status)) unanswered_.erase(asked);
        if (!answer.ok()) {
            const auto refusal = refused(answer, "Could not start the download. Try again.");
            // The next download registers it again.
            if (refusal.error().reason == "unknown_device") deviceId_.clear();
            return done(refusal);
        }
        const Json &download = answer.json()["data"];
        const std::string id = download["id"].string();
        if (!title.name.empty()) local_.rememberTitle(id, title);
        std::string message;
        bool problem = false;
        if (canFetch(download)) {
            const auto started = local_.start(download);
            problem = !started;
            if (!started) message = started.error().message;
        } else {
            message = (title.name.empty() ? "The download" : "“" + title.name + "”") + " is being prepared. "
                + (isForThis ? "The file is saved to this computer when it is ready." : "The other device fetches the file itself.");
        }
        created(download);
        done(Json::object({{"id", id}, {"message", std::move(message)}, {"problem", problem}}));
    });
}

void DownloadRequests::savePreset(const Json &parameters, Done done)
{
    const std::string name(trimmed(parameters["name"].string()));
    if (name.empty()) return done(nameMissing());
    const Json body = Json::object({{"name", name}, {"isDefault", parameters["isDefault"].boolean()}, {"choices", parameters["choices"]}});
    const auto save = [this, body, done](const std::string &deviceId) {
        send(jsonRequest("POST", presetsPath(deviceId), body), [this, deviceId, done](const ApiAnswer &answer) {
            if (!answer.ok()) return done(refused(answer, "Could not save the preset. Try again."));
            const Json preset = answer.json()["data"];
            presetSaved(deviceId, preset);
            done(preset);
        });
    };
    if (const auto device = parameters["deviceId"].maybeString()) return save(*device);
    withDevice([save, done](const std::expected<std::string, Failure> &device) {
        if (!device) return done(std::unexpected(device.error()));
        save(*device);
    });
}

void DownloadRequests::changePreset(Json parameters, Done done)
{
    if (parameters.contains("name")) {
        std::string name(trimmed(parameters["name"].string()));
        if (name.empty()) return done(nameMissing());
        parameters.set("name", std::move(name));
    }
    const std::string deviceId = parameters["deviceId"].maybeString().value_or(deviceId_);
    const std::string path = presetsPath(deviceId) + '/' + percentEncoded(parameters["presetId"].string());
    parameters.remove("deviceId");
    parameters.remove("presetId");
    send(jsonRequest("PATCH", path, parameters), [this, deviceId, done = std::move(done)](const ApiAnswer &answer) {
        if (!answer.ok()) return done(refused(answer, "Could not change the preset. Try again."));
        const Json preset = answer.json()["data"];
        presetSaved(deviceId, preset);
        done(preset);
    });
}

void DownloadRequests::deletePreset(const Json &parameters, Done done)
{
    const std::string deviceId = parameters["deviceId"].maybeString().value_or(deviceId_);
    const std::string presetId = parameters["presetId"].string();
    send(deleteRequest(presetsPath(deviceId) + '/' + percentEncoded(presetId)), [this, deviceId, presetId, done = std::move(done)](const ApiAnswer &answer) {
        if (!answer.ok() && answer.status != 404) return done(refused(answer, "Could not delete the preset. Try again."));
        presetDeleted(deviceId, presetId);
        done(Json());
    });
}

} // namespace baander::client
