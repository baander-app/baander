#pragma once

#include "baander/client/downloads/transfers.h"

#include "support/fake_files.h"
#include "support/fake_http.h"
#include "support/fake_storage.h"
#include "support/manual_host.h"

#include <doctest/doctest.h>

#include <string>
#include <vector>

namespace baander::client::test {

inline const std::string kServer = "https://media.baander.app";
inline const std::string kDownload = "download_000000000001";

inline DownloadAccount memberOf(std::string userId, std::string server = kServer)
{
    return {.serverOrigin = std::move(server), .userId = std::move(userId)};
}

inline std::string digestOf(std::string_view content)
{
    return hexEncode(sha256(content));
}

/** A request for a file with this content, as the server's row describes it. */
inline TransferRequest requestFor(std::string_view content, std::string title = "A Film", std::string id = kDownload)
{
    return {
        .downloadId = id,
        .videoId = "video_000000000000001",
        .title = {.kind = "movie", .id = "movie_000000000000001", .name = std::move(title)},
        .url = "/api/downloads/" + id + "/file?chain=chain&token=token",
        .sha256 = digestOf(content),
        .original = false,
        .sizeBytes = static_cast<std::int64_t>(content.size()),
    };
}

/** Plays a server that sends one file, as the route for transfers does. */
struct FileServer
{
    FakeHttp::Exchange &last() { return http.last(); }

    /** Sends the head for the request that came last, with the file or the rest of it. */
    void head(std::string_view content, std::string etag = "\"one\"", HttpHeaders more = {})
    {
        const std::string range = last().header("Range");
        const std::string condition = last().header("If-Range");
        const bool partial = !range.empty() && (condition.empty() || condition == etag);
        const std::size_t start = partial ? static_cast<std::size_t>(std::stoll(range.substr(6))) : 0;
        const std::string total = std::to_string(content.size());
        if (partial && start >= content.size()) return last().answer(416, {}, {{"Content-Range", "bytes */" + total}});
        more.emplace_back("ETag", std::move(etag));
        more.emplace_back("Content-Length", std::to_string(content.size() - start));
        if (partial) more.emplace_back("Content-Range", "bytes " + std::to_string(start) + '-' + std::to_string(content.size() - 1) + '/' + total);
        rest = content.substr(start);
        last().head(partial ? 206 : 200, std::move(more));
    }

    /** Sends some bytes of the body, which the client writes. */
    void send(std::size_t bytes)
    {
        REQUIRE_FALSE(files.open.empty());
        CHECK(last().place == HttpBody::Sink);
        files.contents[files.open.back()] += rest.substr(0, bytes);
        rest.erase(0, bytes);
        last().stored(bytes);
    }

    void finish(HttpError error = HttpError::None) { last().done({.error = error, .detail = {}, .body = {}}); }

    /** Sends the whole answer. */
    void serve(std::string_view content, std::string etag = "\"one\"", HttpHeaders more = {})
    {
        head(content, std::move(etag), std::move(more));
        if (!last().isOpen()) return;
        send(rest.size());
        finish();
    }

    FakeHttp &http;
    FakeFiles &files;
    std::string rest;
};

/** The transfers of one client. The files and the stored entries outlive it when a test restarts it. */
struct TransferFixture
{
    void restart()
    {
        transfers.reset();
        manifest.reset();
        manifest.emplace(clock.loop, storage, files, log, "/videos");
        transfers.emplace(clock.loop, http, files, *manifest, log);
    }

    TransferFixture() { restart(); }

    bool start(std::string_view content, std::string title = "A Film", std::string id = kDownload)
    {
        return transfers->start(anna, requestFor(content, std::move(title), std::move(id))).has_value();
    }
    /** Starts a download and stops it when it has this many bytes. */
    void startAndPause(std::string_view content, std::size_t bytes)
    {
        REQUIRE(start(content));
        server.head(content);
        server.send(bytes);
        transfers->pause(anna, kDownload);
    }
    /** Fetches a file to its end and restarts the client, whose last state could not be stored. */
    void quitBeforeReadyIsStored(std::string_view content)
    {
        REQUIRE(start(content));
        server.serve(content);
        storage.writeFailure = "No space left on device";
        files.finishDigests();
        storage.writeFailure.clear();
        restart();
        REQUIRE(entry().status == DownloadStatus::Paused);
        REQUIRE(file(entry().path()) == content);
    }
    DownloadEntry entry(std::string_view id = kDownload) const { return manifest->entry(anna, id).value_or(DownloadEntry()); }
    std::string file(const std::string &path) const
    {
        const auto found = files.contents.find(path);
        return found == files.contents.end() ? "(no file)" : found->second;
    }

    ManualLoop clock;
    FakeHttp http;
    FakeStorage storage;
    FakeFiles files;
    FakeLog log;
    FileServer server{http, files, {}};
    std::optional<DownloadManifest> manifest;
    std::optional<DownloadTransfers> transfers;
    DownloadAccount anna = memberOf("member_00000000000001");
};

} // namespace baander::client::test
