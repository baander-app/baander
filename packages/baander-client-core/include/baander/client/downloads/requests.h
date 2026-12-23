#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/downloads/local_downloads.h"

#include <expected>
#include <functional>
#include <map>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/** This installation as one of the account's devices. */
struct DownloadDevice
{
    /** The installation's own id. The server gives the device another, public one. */
    std::string id;
    /** The name it registers under. */
    std::string name;
    /** What it plays, as a request's `device`. Asked for each request, because screens come and go. */
    std::function<Json()> capabilities;
};

/**
 * What the signed-in account asks the server about downloads and their presets from this device, which
 * registers itself with its first download or preset. A request goes on when the screen that asked for it
 * has gone.
 */
class DownloadRequests
{
public:
    using Done = std::function<void(std::expected<Json, Failure>)>;
    using Answered = std::function<void(const ApiAnswer &)>;

    /** The services and the downloads have to outlive it. */
    DownloadRequests(Loop &loop, ApiClient &api, LocalDownloads &local, DownloadDevice device);

    /** Sends it for the account that is shown now. Once another one is, the answer is NotSent::AccountChanged. */
    void send(ApiRequest request, Answered answered);

    /** The account's devices as they were read last, described. */
    const Json::Array &devices() const { return devices_; }
    void readDevices(std::function<void(const std::optional<Failure> &)> done);
    /** This device's public id, empty while it is unknown or not registered. */
    const std::string &deviceId() const { return deviceId_; }
    /** The body of a request about what this device plays. */
    Json withCapabilities(Json body) const { return body.set("device", device_.capabilities ? device_.capabilities() : Json::object()); }

    /** Whether the server has the file of this item for this device. */
    bool canFetch(const Json &download) const;

    /** What the server can make of the `video` for this device. */
    void readChoices(const Json &parameters, Done done);
    /**
     * Asks for the `video` with a `selection` or a `presetId`, for the device with the public id `deviceId`
     * or this one. `title`, `titleKind` and `titleId` are kept with it. A file that is ready is fetched at
     * once. Answers with its `id`, and with a `message` when there is something to say: that it is being
     * prepared, or as a `problem` why the file cannot be fetched. The same request after a lost answer is
     * for the same download.
     */
    void create(const Json &parameters, Done done);

    /** Each answers with the preset. Those without a `deviceId` are this device's. */
    void savePreset(const Json &parameters, Done done);
    void changePreset(Json parameters, Done done);
    /** One that has gone already is deleted. */
    void deletePreset(const Json &parameters, Done done);

    /** The server has made this download. */
    Signal<const Json &> created;
    /** A preset of the device with this public id has been saved or changed. */
    Signal<const std::string &, const Json &> presetSaved;
    /** The device's public id, then the preset's. */
    Signal<const std::string &, const std::string &> presetDeleted;

private:
    /** Finds this device's public id, and registers it when the account does not know it. */
    void withDevice(std::function<void(std::expected<std::string, Failure>)> done);
    std::unexpected<Failure> refused(const ApiAnswer &answer, std::string_view otherwise) const;
    void ask(const std::string &deviceId, Json body, const DownloadTitle &title, Done done);
    /** Another account has nothing of the one before. */
    void forget();

    Loop &loop_;
    ApiClient &api_;
    LocalDownloads &local_;
    DownloadDevice device_;
    Json::Array devices_;
    std::string deviceId_;
    /** The request ids of the downloads that were asked for without an answer, by what was asked. */
    std::map<std::string, std::string> unanswered_;
    /** Counts the accounts: the answer to an earlier one is not for this one. */
    int account_ = 0;
    Scope scope_;
};

} // namespace baander::client
