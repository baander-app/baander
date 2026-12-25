#include "baander/client/downloads/download_rows.h"

#include "baander/client/api/fetch.h"
#include "baander/client/downloads/download_text.h"
#include "baander/client/downloads/transfers.h"
#include "baander/client/library/media_facts.h"

#include <algorithm>
#include <initializer_list>
#include <utility>

namespace baander::client {

namespace {

bool isOneOf(std::string_view value, std::initializer_list<std::string_view> values)
{
    return std::ranges::find(values, value) != values.end();
}

/** Whether the server has not finished it, so that deleting it is cancelling it. */
bool isPrepared(std::string_view state)
{
    return isOneOf(state, {"queued", "preparing", "paused"});
}

std::string wordFor(std::initializer_list<std::pair<std::string_view, std::string_view>> words, std::string_view code)
{
    const auto known = std::ranges::find(words, code, [](const auto &word) { return word.first; });
    return known == words.end() ? std::string() : std::string(known->second);
}

std::string stateText(std::string_view state)
{
    return wordFor({
        {"queued", "Queued"}, {"preparing", "Preparing"}, {"paused", "Paused"}, {"toFetch", "Ready to save"},
        {"elsewhere", "Ready for another device"}, {"transferring", "Saving"}, {"verifying", "Verifying"}, {"transferPaused", "Paused"},
        {"transferFailed", "Not saved"}, {"missing", "File missing"}, {"saved", "On this computer"}, {"failed", "Failed"},
        {"cancelled", "Cancelled"}, {"released", "Removed"},
    }, state);
}

std::string pauseText(std::string_view reason)
{
    const std::string text = wordFor({
        {"low_space", "Paused because the downloads folder is low on space"},
        {"interrupted", "Paused after an interruption"},
    }, reason);
    return text.empty() ? "Paused" : text;
}

std::string transferFailureText(std::string_view failure)
{
    const std::string text = wordFor({
        {transfer_failure::kChecksumMismatch, "The downloaded file does not match the server’s checksum"},
        {transfer_failure::kUrlRefused, "The server refused the transfer"},
        {transfer_failure::kSourceChanged, "The source file changed on the server"},
        {transfer_failure::kReleased, "The server no longer keeps the file"},
        {transfer_failure::kHttpError, "The server did not answer with the file"},
        {transfer_failure::kNetworkError, "The transfer was interrupted"},
        {transfer_failure::kStorageError, "The file could not be written to the downloads folder"},
    }, failure);
    return text.empty() ? downloadReason(failure) : text;
}

std::string stageText(std::string_view stage)
{
    const std::string text = wordFor({
        {"sampling", "Measuring quality"},
        {"audio", "Encoding audio"},
        {"video", "Encoding video"},
        {"finishing", "Finishing the file"},
        {"checksum", "Verifying the file"},
    }, stage);
    return text.empty() ? "Preparing" : text;
}

std::string stateOf(const Json &server, const DownloadRow *local, bool isForThis)
{
    const std::string state = server["state"].string();
    if (local != nullptr && local->status == "ready") return "saved";
    if (isOneOf(state, {"queued", "preparing", "paused", "failed"})) return state;
    if (local == nullptr) return isReadyOnServer(server) ? isForThis ? "toFetch" : "elsewhere" : state;
    if (local->status == "paused") return "transferPaused";
    if (local->status == "failed") return "transferFailed";
    if (local->status == "missing") return "missing";
    return local->sizeBytes > 0 && local->receivedBytes >= local->sizeBytes ? "verifying" : "transferring";
}

std::string receivedText(const DownloadRow &local)
{
    return bytesText(local.receivedBytes) + (local.sizeBytes > 0 ? " of " + bytesText(local.sizeBytes) : "");
}

std::string statusText(std::string_view state, const Json &server, const DownloadRow *local)
{
    const std::string reason = server["reason"].string();
    if (state == "queued") {
        const auto position = server["queuePosition"].integer();
        return dotted({downloadReason(reason.empty() ? "slot" : reason), position > 0 ? "position " + std::to_string(position) : ""});
    }
    if (state == "preparing") return stageText(server["stage"].string()) + " · " + std::to_string(server["progressPercent"].integer()) + '%';
    if (state == "paused") return downloadReason(reason.empty() ? "live_playback" : reason);
    if (state == "elsewhere") return "That device fetches the file itself";
    if (state == "transferring") return (local->failure.empty() ? "" : "Waiting for the connection at ") + receivedText(*local);
    if (state == "transferPaused") return pauseText(local->pauseReason) + (local->sizeBytes > 0 ? " at " + receivedText(*local) : "");
    if (state == "transferFailed") return transferFailureText(local->failure);
    if (state == "missing") return "The file is no longer in " + local->folder;
    if (state == "failed" || state == "cancelled") return downloadReason(reason);
    if (state == "released") return "The server removed the file before it was fetched";
    return {};
}

/** From 0 to 1, or null for a state without any. */
Json progressOf(std::string_view state, const Json &server, const DownloadRow *local)
{
    if (state == "preparing") return std::clamp(server["progressPercent"].number() / 100, 0.0, 1.0);
    if (!isOneOf(state, {"transferring", "transferPaused"})) return {};
    return local->sizeBytes > 0 ? static_cast<double>(local->receivedBytes) / static_cast<double>(local->sizeBytes) : 0.0;
}

Json action(const char *name, const char *label)
{
    return Json::object({{"name", name}, {"label", label}});
}

Json actionsOf(std::string_view state, const Json &server)
{
    const Json remove = action("delete", "Delete");
    if (isPrepared(state)) return Json::array({action("delete", "Cancel")});
    if (state == "toFetch") return Json::array({action("fetch", "Save to this computer"), remove});
    if (isOneOf(state, {"elsewhere", "verifying"})) return Json::array({remove});
    if (state == "transferring") return Json::array({action("pause", "Pause"), remove});
    if (state == "transferPaused") return Json::array({action("resume", "Resume"), remove});
    if (state == "transferFailed") return Json::array({action("retryTransfer", "Try again"), remove});
    if (state == "missing") {
        Json actions = Json::array();
        if (isReadyOnServer(server)) actions.append(action("fetch", "Save again"));
        return actions.append(action("delete", "Remove"));
    }
    if (state == "saved") return Json::array({action("play", "Play"), action("reveal", "Show in folder"), remove});
    if (state == "failed") return Json::array({action("retry", "Try again"), action("dismiss", "Hide")});
    return Json::array({action("dismiss", "Hide")});
}

std::string titleOf(const KnownDownload &download)
{
    if (!download.title.empty()) return download.title;
    if (std::string name = titleInItem(download.server).name; !name.empty()) return name;
    if (download.local != nullptr && !download.local->title.name.empty()) return download.local->title.name;
    const std::string video = download.local != nullptr ? download.local->videoId : download.server["video"].string();
    return video.empty() ? "A deleted video" : "Video " + video;
}

std::string sizeText(std::string_view state, const KnownDownload &download)
{
    const std::int64_t size = state == "saved" ? download.local->sizeBytes : download.server["fileBytes"].integer();
    if (size > 0) return bytesText(size);
    const Json &estimate = download.server["estimate"];
    return estimate.isObject() ? "about " + bytesText(estimate["estimatedBytes"].maybeInteger()) : std::string();
}

std::string scoreText(std::optional<double> meanScore)
{
    return meanScore ? "quality score " + ratingText(*meanScore) : std::string();
}

std::string deleteText(std::string_view state, const KnownDownload &download)
{
    const std::string title = "“" + titleOf(download) + "”";
    if (isPrepared(state)) return "The server stops preparing " + title + '.';
    if (download.local == nullptr) return "The server deletes its copy of " + title + '.';
    const std::string here = title + (state == "missing" ? " leaves the list" : " is deleted from this computer");
    if (download.unread) return here + ", and the server deletes its copy if it has one.";
    return here + (isKeptByServer(download.server) ? ", and the server deletes its copy." : ".");
}

} // namespace

Json describeDevice(const Json &device, std::string_view installationId)
{
    const std::string id = device["publicId"].string();
    const std::string name = device["name"].string();
    return Json::object({{"publicId", id}, {"name", name.empty() ? id : name}, {"isThis", device["deviceId"].string() == installationId}});
}

DownloadTitle titleInItem(const Json &server)
{
    const Json &title = server["title"];
    const std::string kind = title["kind"].string();
    const std::string id = title["id"].string();
    const auto season = maybeInt(title["seasonNumber"]);
    const auto episode = maybeInt(title["episodeNumber"]);
    const bool canBeReported = isOneOf(kind, {"movie", "episode", "extra"}) && isServerId(id);
    return {
        .kind = canBeReported ? kind : std::string(),
        .id = canBeReported ? id : std::string(),
        .name = dotted({title["series"].string(), season && episode ? episodeLabel(season, episode) : std::string(), title["name"].string()}),
    };
}

DownloadOrder orderInItem(const Json &server)
{
    return {
        .choice = selectionText(server["selection"]),
        .meanScore = server["estimate"]["meanScore"].maybeNumber(),
        .requestedAt = parseIsoTime(server["createdAt"].string()),
    };
}

bool isKeptByServer(const Json &server)
{
    return isOneOf(server["state"].string(), {"queued", "preparing", "paused", "ready", "fetched"});
}

bool isReadyOnServer(const Json &server)
{
    return isOneOf(server["state"].string(), {"ready", "fetched"});
}

Json describeDownload(const KnownDownload &download, const Json::Array &devices)
{
    const Json &server = download.server;
    const DownloadRow *local = download.local;
    const auto self = std::ranges::find_if(devices, [](const Json &device) { return device["isThis"].boolean(); });
    const std::string own = self == devices.end() ? std::string() : (*self)["publicId"].string();
    const std::string deviceId = server.isNull() ? own : server["device"].string();
    const bool isForThis = deviceId == own;

    const std::string state = stateOf(server, local, isForThis);

    std::string deviceText;
    if (!isForThis) {
        const auto device = std::ranges::find(devices, deviceId, [](const Json &entry) { return entry["publicId"].string(); });
        deviceText = "for " + (device == devices.end() ? "another device" : (*device)["name"].string());
    }
    DownloadOrder order = server.isNull() ? local->order : orderInItem(server);
    if (order.choice.empty() && local != nullptr && local->original) order.choice = "Original";
    return Json::object({
        {"id", server.isNull() ? local->downloadId : server["id"].string()},
        {"title", titleOf(download)},
        {"deviceId", deviceId},
        {"state", state},
        {"stateText", stateText(state)},
        {"statusText", statusText(state, server, local)},
        {"failed", isOneOf(state, {"failed", "transferFailed", "missing"})},
        {"progress", progressOf(state, server, local)},
        {"factsText", dotted({sizeText(state, download), order.choice, scoreText(order.meanScore), deviceText})},
        {"addedAt", server.isNull() ? isoTime(order.requestedAt.value_or(local->createdAt)) : server["createdAt"].string()},
        {"keptUntil", isReadyOnServer(server) ? server["purgeAfter"].string() : std::string()},
        {"actions", actionsOf(state, server)},
        {"cancels", isPrepared(state)},
        {"deleteText", deleteText(state, download)},
    });
}

} // namespace baander::client
