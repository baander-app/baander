#pragma once

#include "baander/client/downloads/requests.h"

#include "library/live_data_fixture.h"
#include "support/print.h"

#include <algorithm>
#include <map>
#include <string>
#include <utility>
#include <vector>

namespace baander::client::test {

/** Keeps no files, and records what it is asked for. */
class FakeLocalDownloads final : public LocalDownloads
{
public:
    bool online() const override { return isOnline; }
    const std::vector<DownloadRow> &rows() const override { return files; }
    std::string folder() const override { return "/videos"; }
    std::int64_t storedBytes() const override { return 1536; }
    std::optional<std::int64_t> freeBytes() const override { return free; }
    void rememberTitle(std::string_view downloadId, DownloadTitle title) override { titles.insert_or_assign(std::string(downloadId), std::move(title)); }
    std::optional<DownloadTitle> titleOf(std::string_view downloadId) const override
    {
        const auto title = titles.find(downloadId);
        return title == titles.end() ? std::nullopt : std::optional(title->second);
    }
    DownloadIds deleted() const override { return deletedIds; }
    void setDeleted(DownloadIds downloadIds) override { deletedIds = std::move(downloadIds); }
    std::expected<void, Failure> start(const Json &download, std::optional<DownloadTitle>) override { return act("start", download["id"].string()); }
    std::expected<void, Failure> resume(std::string_view downloadId) override { return act("resume", downloadId); }
    std::expected<void, Failure> remove(std::string_view downloadId) override
    {
        const auto removed = act("remove", downloadId);
        if (removed) std::erase_if(files, [&](const DownloadRow &file) { return file.downloadId == downloadId; });
        return removed;
    }

    bool isOnline = true;
    std::vector<DownloadRow> files;
    std::optional<std::int64_t> free = 10'737'418'240;
    std::map<std::string, DownloadTitle, std::less<>> titles;
    DownloadIds deletedIds;
    /** The calls and their downloads, `start a` for example. */
    std::vector<std::string> calls;
    std::optional<Failure> refusal;

private:
    std::expected<void, Failure> act(std::string call, std::string_view downloadId)
    {
        calls.push_back(call.append(" ").append(downloadId));
        if (refusal) return std::unexpected(*refusal);
        return {};
    }
};

inline const std::string kInstallation = "11111111-1111-4111-8111-111111111111";

inline Json thisDevice() { return Json::object({{"publicId", "dev-1"}, {"deviceId", kInstallation}, {"name", "Desk"}}); }
inline Json tablet() { return Json::object({{"publicId", "dev-2"}, {"deviceId", "22222222-2222-4222-8222-222222222222"}, {"name", "Tablet"}}); }

/** An item of `GET /api/downloads`. */
inline Json serverDownload(const std::string &id, const char *state, const Json &more = {})
{
    Json download = Json::object({{"id", id}, {"video", "video-" + id}, {"device", "dev-1"}, {"state", state}, {"createdAt", "2026-01-01T00:00:00Z"}});
    for (const auto &[name, value] : more.members()) download.set(name, value);
    return download;
}

/** One whose file this device can fetch. */
inline Json readyDownload(const std::string &id, const Json &more = {})
{
    Json download = serverDownload(id, "ready", Json::object({{"fileBytes", 1'073'741'824}, {"sha256", "ab"}, {"transferUrl", "/file?token=secret"}}));
    for (const auto &[name, value] : more.members()) download.set(name, value);
    return download;
}

inline DownloadRow localDownload(const std::string &id, const char *status)
{
    return {
        .downloadId = id, .videoId = "video-" + id, .title = {.kind = "movie", .id = "movie-1", .name = "Night Signal"},
        .folder = "/videos", .fileName = "Night Signal.mp4", .path = "/videos/Night Signal.mp4", .status = status,
        .sizeBytes = 1'073'741'824, .receivedBytes = 536'870'912,
    };
}

/** A signed-in member's requests about downloads, on a server that announces changes when goLive() was called. */
struct DownloadRequestsFixture : LiveDataFixture
{
    DownloadRequestsFixture() { families = {"downloads"}; }

    using LiveFixture::asked;
    /** `POST /api/downloads` of the last request. */
    std::string asked()
    {
        const HttpRequest &request = http.last().request;
        return request.method + ' ' + std::string(request.url.path());
    }
    void answer(const Json &data, int status = 200) { http.last().answer(status, Json::object({{"data", data}})); }
    /** Answers with a list of downloads, the next one after `cursor`, and how many never reached a device. */
    void answerList(const Json &downloads, int undelivered = 0, const Json &cursor = {})
    {
        http.last().answer(200, Json::object({{"data", downloads}, {"meta", Json::object({{"nextCursor", cursor}, {"undelivered", undelivered}})}}));
    }
    void refuse(int status, const char *reason = "", const char *message = "The request failed.")
    {
        http.last().answer(status, Json::object({{"error", Json::object({
            {"code", "ERR"}, {"message", message}, {"details", Json::object({{"reason", reason}})}})}}));
    }

    FakeLocalDownloads local;
    DownloadDevice device{.id = kInstallation, .name = "Desk", .capabilities = [] { return Json::object({{"screenClass", "desktop"}}); }};
};

} // namespace baander::client::test
