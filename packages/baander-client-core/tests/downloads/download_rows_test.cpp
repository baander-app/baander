#include "baander/client/downloads/download_rows.h"
#include "baander/client/downloads/download_text.h"

#include "downloads/download_requests_fixture.h"

using namespace baander::client;
using namespace baander::client::test;

namespace {

const Json::Array kDevices{describeDevice(thisDevice(), kInstallation), describeDevice(tablet(), kInstallation)};

Json rowOf(const Json &server, const std::optional<DownloadRow> &local = {}, std::string title = {})
{
    return describeDownload({.server = server, .local = local ? &*local : nullptr, .title = std::move(title)}, kDevices);
}

std::string actionsOf(const Json &row)
{
    std::string names;
    for (const Json &action : row["actions"].items()) names += (names.empty() ? "" : " ") + action["name"].string();
    return names;
}

DownloadRow with(DownloadRow row, const std::function<void(DownloadRow &)> &change)
{
    change(row);
    return row;
}

} // namespace

TEST_CASE("each state of a download has its words and actions")
{
    const auto paused = [](const char *reason) { return with(localDownload("a", "paused"), [reason](DownloadRow &row) { row.pauseReason = reason; }); };
    struct Example
    {
        Json server;
        std::optional<DownloadRow> local;
        const char *state;
        const char *stateText;
        const char *statusText;
        const char *actions;
    };
    const Example examples[] = {
        {serverDownload("a", "queued", Json::object({{"reason", "slot"}, {"queuePosition", 2}})), {}, "queued", "Queued", "Waiting for a slot · position 2", "delete"},
        {serverDownload("a", "queued"), {}, "queued", "Queued", "Waiting for a slot", "delete"},
        {serverDownload("a", "preparing", Json::object({{"stage", "video"}, {"progressPercent", 42}})), {}, "preparing", "Preparing", "Encoding video · 42%", "delete"},
        {serverDownload("a", "paused", Json::object({{"reason", "live_playback"}})), {}, "paused", "Paused", "Paused for live playback", "delete"},
        {serverDownload("a", "failed", Json::object({{"reason", "encode_failed"}})), {}, "failed", "Failed", "Encoding failed", "retry dismiss"},
        {serverDownload("a", "failed", Json::object({{"reason", "a_newer_code"}})), {}, "failed", "Failed", "a newer code", "retry dismiss"},
        {readyDownload("a", Json::object({{"state", "fetched"}})), {}, "toFetch", "Ready to save", "", "fetch delete"},
        {readyDownload("a", Json::object({{"device", "dev-2"}})), {}, "elsewhere", "Ready for another device", "That device fetches the file itself", "delete"},
        {serverDownload("a", "released"), {}, "released", "Removed", "The server removed the file before it was fetched", "dismiss"},
        {serverDownload("a", "cancelled", Json::object({{"reason", "admin"}})), {}, "cancelled", "Cancelled", "Cancelled by an administrator", "dismiss"},
        {readyDownload("a"), localDownload("a", "transferring"), "transferring", "Saving", "512.0 MB of 1.0 GB", "pause delete"},
        {readyDownload("a"), with(localDownload("a", "transferring"), [](DownloadRow &row) { row.receivedBytes = row.sizeBytes; }), "verifying", "Verifying", "", "delete"},
        {readyDownload("a"), with(localDownload("a", "transferring"), [](DownloadRow &row) { row.sizeBytes = 0; }), "transferring", "Saving", "512.0 MB", "pause delete"},
        {readyDownload("a"), with(localDownload("a", "transferring"), [](DownloadRow &row) { row.failure = "network_error"; }), "transferring", "Saving",
         "Waiting for the connection at 512.0 MB of 1.0 GB", "pause delete"},
        {readyDownload("a"), paused("user"), "transferPaused", "Paused", "Paused at 512.0 MB of 1.0 GB", "resume delete"},
        {readyDownload("a"), paused("low_space"), "transferPaused", "Paused", "Paused because the downloads folder is low on space at 512.0 MB of 1.0 GB", "resume delete"},
        {readyDownload("a"), with(localDownload("a", "failed"), [](DownloadRow &row) { row.failure = "checksum_mismatch"; }), "transferFailed", "Not saved",
         "The downloaded file does not match the server’s checksum", "retryTransfer delete"},
        {serverDownload("a", "fetched"), localDownload("a", "ready"), "saved", "On this computer", "", "play reveal delete"},
        {readyDownload("a", Json::object({{"state", "fetched"}})), localDownload("a", "missing"), "missing", "File missing", "The file is no longer in /videos", "fetch delete"},
        {{}, localDownload("a", "missing"), "missing", "File missing", "The file is no longer in /videos", "delete"},
        {{}, localDownload("a", "ready"), "saved", "On this computer", "", "play reveal delete"},
    };
    for (const Example &example : examples) {
        CAPTURE(example.stateText);
        CAPTURE(example.statusText);
        const Json row = rowOf(example.server, example.local);
        CHECK(row["id"] == Json("a"));
        CHECK(row["state"] == Json(example.state));
        CHECK(row["stateText"] == Json(example.stateText));
        CHECK(row["statusText"] == Json(example.statusText));
        CHECK(actionsOf(row) == example.actions);
    }
}

TEST_CASE("a row names the title as well as it is known")
{
    CHECK(rowOf(serverDownload("a", "queued"), {}, "Kept")["title"] == Json("Kept"));
    CHECK(rowOf(readyDownload("a"), localDownload("a", "ready"))["title"] == Json("Night Signal"));
    const Json served = Json::object({{"title", *Json::parse(R"({"name": "Pilot", "kind": "episode", "id": "episode-1", "year": null, "series": "Night Signal",
        "seasonNumber": 1, "episodeNumber": 2})")}});
    CHECK(rowOf(serverDownload("a", "queued", served))["title"] == Json("Night Signal · S01 E02 · Pilot"));
    CHECK(rowOf(serverDownload("a", "queued", served), {}, "Kept")["title"] == Json("Kept"));
    CHECK(rowOf(readyDownload("a", served), localDownload("a", "ready"))["title"] == Json("Night Signal · S01 E02 · Pilot"));
    const Json extra = Json::object({{"title", *Json::parse(R"({"name": "Trailer", "kind": "extra", "id": "placement-1", "year": null, "series": "Night Signal",
        "seasonNumber": null, "episodeNumber": null})")}});
    CHECK(rowOf(serverDownload("a", "queued", extra))["title"] == Json("Night Signal · Trailer"));
    CHECK(rowOf(serverDownload("a", "queued", Json::object({{"title", {}}})))["title"] == Json("Video video-a"));
    CHECK(rowOf(serverDownload("a", "queued"))["title"] == Json("Video video-a"));
    CHECK(rowOf(serverDownload("a", "failed", Json::object({{"video", {}}})))["title"] == Json("A deleted video"));
}

TEST_CASE("the facts of a row are its size, what was asked for and for whom")
{
    const Json selection = Json::object({{"resolution", "1080p"}, {"videoCodec", "h264"}, {"rateMode", "quality"}, {"rateValue", 3}});
    const Json estimate = Json::object({{"estimatedBytes", 2'147'483'648}, {"meanScore", 95.46}});
    CHECK(rowOf(serverDownload("a", "queued", Json::object({{"selection", selection}, {"estimate", estimate}})))["factsText"]
          == Json("about 2.0 GB · 1080p · H.264 · quality 3 · quality score 95.5"));
    CHECK(rowOf(readyDownload("a", Json::object({{"device", "dev-2"}, {"selection", Json::object({{"original", true}})}})))["factsText"]
          == Json("1.0 GB · Original · for Tablet"));
    CHECK(rowOf(readyDownload("a", Json::object({{"device", "dev-9"}})))["factsText"] == Json("1.0 GB · for another device"));

    // The file here describes itself when the server has let go of its copy.
    const DownloadRow file = with(localDownload("a", "ready"), [&](DownloadRow &row) {
        row.order = orderInItem(serverDownload("a", "fetched", Json::object({{"selection", selection}, {"estimate", estimate}})));
    });
    CHECK(rowOf({}, file)["factsText"] == Json("1.0 GB · 1080p · H.264 · quality 3 · quality score 95.5"));
    CHECK(rowOf({}, file)["addedAt"] == Json("2026-01-01T00:00:00.000Z"));
    CHECK(rowOf({}, localDownload("a", "ready"))["factsText"] == Json("1.0 GB"));

    const Json bitrate = Json::object({{"resolution", "source"}, {"videoCodec", "hevc"}, {"rateMode", "bitrate"}, {"rateValue", 2'500'000}, {"keepHdr", true}});
    CHECK(selectionText(bitrate) == "Source size · HEVC · 2.5 Mbps · HDR");
    CHECK(selectionText(Json::object({{"resolution", "720p"}, {"rateMode", "size"}, {"rateValue", 1'610'612'736}})) == "720p · 1.5 GB target");
}

TEST_CASE("a row says how long the server keeps the file and since when it is there")
{
    const Json purge = Json::object({{"purgeAfter", "2026-02-01T00:00:00Z"}});
    CHECK(rowOf(readyDownload("a", purge))["keptUntil"] == Json("2026-02-01T00:00:00Z"));
    CHECK(rowOf(serverDownload("a", "released", purge))["keptUntil"] == Json(""));
    CHECK(rowOf(readyDownload("a", purge))["addedAt"] == Json("2026-01-01T00:00:00Z"));
}

TEST_CASE("progress goes from nothing to one")
{
    CHECK(rowOf(serverDownload("a", "preparing", Json::object({{"progressPercent", 25}})))["progress"] == Json(0.25));
    CHECK(rowOf(readyDownload("a"), localDownload("a", "transferring"))["progress"] == Json(0.5));
    CHECK(rowOf(serverDownload("a", "queued"))["progress"].isNull());
}

TEST_CASE("the question before deleting says what goes")
{
    CHECK(rowOf(serverDownload("a", "preparing"), {}, "Night Signal")["deleteText"] == Json("The server stops preparing “Night Signal”."));
    CHECK(rowOf(serverDownload("a", "preparing"))["cancels"] == Json(true));
    CHECK(rowOf(readyDownload("a"), {}, "Night Signal")["deleteText"] == Json("The server deletes its copy of “Night Signal”."));
    CHECK(rowOf({}, localDownload("a", "ready"))["deleteText"] == Json("“Night Signal” is deleted from this computer."));
    CHECK(rowOf(readyDownload("a"), localDownload("a", "ready"))["deleteText"]
          == Json("“Night Signal” is deleted from this computer, and the server deletes its copy."));
    CHECK(rowOf({}, localDownload("a", "missing"))["deleteText"]
          == Json("“Night Signal” leaves the list."));
}

TEST_CASE("a row does not tell the address of the file")
{
    CHECK(rowOf(readyDownload("a")).dump().find("secret") == std::string::npos);
}

TEST_CASE("bytes are counted in steps of 1024")
{
    CHECK(bytesText({}) == "Unknown");
    CHECK(bytesText(-1) == "Unknown");
    CHECK(bytesText(0) == "0 B");
    CHECK(bytesText(1023) == "1023 B");
    CHECK(bytesText(1536) == "1.5 KB");
    CHECK(bytesText(1'610'612'736) == "1.5 GB");
    CHECK(bytesText(std::int64_t(1) << 52) == "4096.0 TB");
}

TEST_CASE("a refusal is told by its reason, then by the server, then by the screen")
{
    Failure failure{.message = "Conflict.", .code = {}, .reason = "active_limit", .explained = true};
    CHECK(downloadFailure(failure, "Try again.").message == "You already have as many active downloads as your limit allows.");
    failure.reason.clear();
    CHECK(downloadFailure(failure, "Try again.").message == "Conflict.");
    failure.explained = false;
    CHECK(downloadFailure(failure, "Try again.").message == "Try again.");
}
