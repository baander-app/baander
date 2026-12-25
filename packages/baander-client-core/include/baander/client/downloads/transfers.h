#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"
#include "baander/client/downloads/manifest.h"
#include "baander/client/platform/files.h"
#include "baander/client/platform/http.h"
#include "baander/client/platform/log.h"

#include <cstdint>
#include <expected>
#include <memory>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The codes in DownloadEntry::failure. */
namespace transfer_failure {
inline constexpr std::string_view kChecksumMismatch = "checksum_mismatch";
/** 403: the sign-in that got the address ended, or the member may no longer download the video. */
inline constexpr std::string_view kUrlRefused = "url_refused";
/** 409: the library file of an original changed after its checksum was taken. */
inline constexpr std::string_view kSourceChanged = "source_changed";
/** 410: the server no longer keeps the file. */
inline constexpr std::string_view kReleased = "released";
/** Any other answer that is not the file, a redirect included. */
inline constexpr std::string_view kHttpError = "http_error";
inline constexpr std::string_view kNetworkError = "network_error";
/** The partial or finished file could not be written, read or renamed. */
inline constexpr std::string_view kStorageError = "storage_error";
} // namespace transfer_failure

struct TransferRequest
{
    std::string downloadId;
    std::string videoId;
    /** What is empty in it stays as an existing entry has it. */
    DownloadTitle title;
    DownloadOrder order{};
    /** What the server calls the file, with its extension. The file is named after the title without it. */
    std::string fileName;
    /** Absolute, or a path on the account's server. */
    std::string url;
    std::string sha256;
    bool original = false;
    /** 0 when the server did not say. */
    std::int64_t sizeBytes = 0;
};

/**
 * Moves files from servers into the downloads folder. A transfer writes `<name>.part`, goes on with an
 * earlier part by Range and If-Range, checks the SHA-256 of the whole and then gives it its name. The
 * address is a capability, so a request carries no credentials, stays on the account's server and
 * follows no redirect.
 *
 * A transfer that loses the connection, or whose server is away, goes on by itself after a pause. It fails
 * when that has brought no byte for about half an hour.
 *
 * A transfer that runs when this object goes keeps its part, and the manifest loads it as interrupted.
 * The file gets its name before the entry is stored as ready, so an unfinished entry without a part can
 * have the whole file. Its checksum decides that, before a request and before a deletion.
 *
 * No signal is emitted before the call that caused it has returned.
 */
class DownloadTransfers
{
public:
    DownloadTransfers(Loop &loop, Http &http, Files &files, DownloadManifest &manifest, Log &log);

    /**
     * Starts a new entry, or goes on with an existing one by this request's address and checksum. A
     * transfer that runs and a finished file are left as they are; one that waits for the connection
     * goes on at once. The failure's code is
     * `download_not_ready`, `download_elsewhere` or `download_not_stored`.
     */
    std::expected<void, Failure> start(const DownloadAccount &account, const TransferRequest &request);
    /** Goes on with a paused or failed entry by the address it has. False without such an entry. */
    bool resume(const DownloadAccount &account, std::string_view downloadId);
    void pause(const DownloadAccount &account, std::string_view downloadId);
    /**
     * Deletes the entry and its file. False, with the entry kept, when the file cannot be deleted. An entry
     * whose file has to be checked first goes after the check, unless it is started or resumed until then.
     */
    bool remove(const DownloadAccount &account, std::string_view downloadId);

    /** An entry was added or removed, or its status changed. */
    Signal<const DownloadAccount &, const std::string &> changed;
    Signal<const DownloadAccount &, const std::string &, std::int64_t, std::int64_t> progressed;

private:
    struct Transfer
    {
        DownloadAccount account;
        DownloadEntry entry;
        /** It only checks whether the file is the entry's, to delete both. */
        bool removing = false;
        bool startedAgain = false;
        std::int64_t bytesSinceSpaceCheck = 0;
        /** Attempts that have brought no byte since the last one that did. */
        int failures = 0;
        /** Active while it waits for its next attempt. */
        std::optional<Timer> next;
        MonotonicTime lastProgress{};
        /** Outlives the request that writes into it. */
        std::unique_ptr<FileWriter> file;
        std::unique_ptr<HttpCall> call;
        std::unique_ptr<FileDigest> digest;
    };

    /** One that runs, not a deletion. */
    Transfer *find(const DownloadAccount &account, std::string_view downloadId);
    /** Pauses one that waits for its next attempt, so that it can be started anew. */
    void endWaiting(const DownloadAccount &account, std::string_view downloadId);
    /** Takes the place of a deletion that is on its way. */
    Transfer &add(const DownloadAccount &account, DownloadEntry entry);
    void launch(const DownloadAccount &account, DownloadEntry entry);
    /** Whether the file with the entry's name can be its own, by all but the checksum. */
    bool mayBeFinished(const DownloadEntry &entry) const;
    void removeFinished(Transfer &transfer);
    /** Removes the entry only. */
    void forget(const DownloadAccount &account, const std::string &downloadId);
    void request(Transfer &transfer);
    void fetch(Transfer &transfer);
    void answered(Transfer &transfer, const HttpHead &head);
    void stored(Transfer &transfer, std::size_t bytes);
    void received(Transfer &transfer, const HttpResult &result);
    void verify(Transfer &transfer);
    void verified(Transfer &transfer, const std::optional<std::string> &sha256);
    bool lacksSpace(const DownloadEntry &entry) const;
    void discardPart(DownloadEntry &entry);
    /** Ends the request and the work on the file, and counts the bytes the partial file has. */
    void release(Transfer &transfer);
    /** Waits for another attempt. After too many of them the transfer fails for this reason, and is gone. */
    void tryLater(Transfer &transfer, std::string_view code, milliseconds atLeast = milliseconds(0));
    // Each of these ends the transfer, which is gone after the call.
    void endReady(Transfer &transfer);
    void endPaused(Transfer &transfer, DownloadPause reason);
    void endFailed(Transfer &transfer, std::string_view code);
    void end(Transfer &transfer);
    void drop(Transfer &transfer);
    void save(Transfer &transfer);

    Loop &loop_;
    Http &http_;
    Files &files_;
    DownloadManifest &manifest_;
    Log &log_;
    std::vector<std::unique_ptr<Transfer>> transfers_;
    Scope scope_;
};

} // namespace baander::client
