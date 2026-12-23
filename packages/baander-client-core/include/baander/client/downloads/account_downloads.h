#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/timer.h"
#include "baander/client/downloads/offline_progress.h"
#include "baander/client/downloads/transfers.h"

#include <cstdint>
#include <expected>
#include <initializer_list>
#include <memory>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <utility>
#include <vector>

namespace baander::client {

/** What a screen shows of a download. It has no transfer address, which nobody but the transfer may see. */
struct DownloadRow
{
    std::string downloadId;
    std::string videoId;
    DownloadTitle title;
    std::string folder;
    std::string fileName;
    std::string path;
    bool original = false;
    /** `transferring`, `paused`, `ready`, `failed`, or `missing` when a finished file is no longer in its folder */
    std::string status;
    /** `user`, `low_space` or `interrupted` */
    std::string pauseReason;
    /** One of the codes in `transfer_failure`. */
    std::string failure;
    std::int64_t sizeBytes = 0;
    /** 0 for a file that is missing. */
    std::int64_t receivedBytes = 0;
    WallTime createdAt{};
    WallTime updatedAt{};

    friend bool operator==(const DownloadRow &, const DownloadRow &) = default;
};

struct AccountDownloadsOptions
{
    /** Used until the person picks a folder. */
    std::string defaultFolder;
    /** How long an undelivered confirmation or progress report waits for the next attempt. */
    milliseconds retryInterval = std::chrono::minutes(1);
};

/**
 * The downloads on this device as one account sees them. That is the signed-in member; signed out it is
 * the only account with downloads here, or the one passed to show(). Nothing of another account is
 * shown, changed or sent.
 *
 * It tells the server about verified files and sends it the progress made offline: when a member signs
 * in, after each finished file or new report, and again after `retryInterval` while a delivery fails.
 *
 * A device without lasting files has no downloads: it passes no Files, available() is false, and every
 * action is refused.
 */
class AccountDownloads
{
public:
    using Options = AccountDownloadsOptions;

    AccountDownloads(Loop &loop, ApiClient &api, Http &http, Storage &storage, Files *files, Log &log, Options options);
    ~AccountDownloads();

    bool available() const { return noFiles_ == nullptr; }

    /** The public id of the member who signed in at the client's server, or nothing after a sign-out. */
    void setMember(std::optional<std::string> userId);
    /** Shows one of accounts() while nobody is signed in, until somebody is. */
    void show(std::optional<DownloadAccount> account);

    const std::optional<DownloadAccount> &shown() const { return shown_; }
    /** Whether the shown account is the signed-in one, so that its server can be asked about it. */
    bool online() const { return online_; }
    /** Those with downloads or undelivered progress on this device. */
    const std::vector<DownloadAccount> &accounts() const { return accounts_; }
    /** Those of the shown account, the oldest first. One that transfers and has every byte is being verified. */
    const std::vector<DownloadRow> &rows() const { return rows_; }
    const DownloadRow *find(std::string_view downloadId) const;
    const std::string &folder() const { return manifest_.folder(); }
    std::int64_t storedBytes() const { return storedBytes_; }
    /** Free bytes in the folder, nothing when unknown. */
    std::optional<std::int64_t> freeBytes() const { return freeBytes_; }

    /**
     * Keeps the title of a download that the signed-in member has just asked for: the server's row names
     * only the video, and the file may be ready hours later.
     */
    void rememberTitle(std::string_view downloadId, DownloadTitle title);
    std::optional<DownloadTitle> titleOf(std::string_view downloadId) const;

    /**
     * Fetches the file of a download in the form of an item of `GET /api/downloads`, whose state is
     * `ready` or `fetched`. For an entry that exists it goes on with the address in it, as after a new
     * sign-in. Without a title it takes the remembered one.
     */
    std::expected<void, Failure> start(const Json &download, std::optional<DownloadTitle> title = {});
    void pause(std::string_view downloadId);
    std::expected<void, Failure> resume(std::string_view downloadId);
    /** Deletes the file and the entry on this device. The server's copy is another matter. */
    std::expected<void, Failure> remove(std::string_view downloadId);
    /** The path of a finished file that is still there. */
    std::expected<std::string, Failure> file(std::string_view downloadId);
    /** Stores later downloads in this folder. Files that exist stay where they are. */
    std::expected<void, Failure> setFolder(std::string folder);
    /** Looks for files that went or came back without the app, and at the free space. */
    void refresh();

    /**
     * Keeps the place of an offline playback, observed now, and sends it when the file's account is
     * signed in. The action is `pause` or `end`. False when the title behind the file is unknown, which
     * the server needs.
     */
    bool reportProgress(std::string_view downloadId, double positionSeconds, std::string_view action);
    /** Delivers what waits for the signed-in member now. */
    void sync();

    /** shown() or online(). */
    Signal<> accountChanged;
    Signal<> accountsChanged;
    /** Bytes that arrive change a row without this signal. */
    Signal<> rowsChanged;
    Signal<> folderChanged;
    Signal<> storageChanged;
    Signal<const std::string &, std::int64_t, std::int64_t> progressed;
    /** The server knows that the file is here, so its own row changed. */
    Signal<const std::string &> confirmed;
    /** The server refused a progress report for good, as for a deleted video. */
    Signal<const std::string &> progressDropped;

private:
    std::optional<DownloadAccount> signedIn() const;
    std::optional<DownloadAccount> accountToShow() const;
    std::optional<DownloadAccount> ownerOf(std::string_view downloadId) const;
    /** Whether the stored or the free bytes are others than before. */
    bool measure();
    void announce(std::initializer_list<std::pair<bool, const Signal<> *>> changes);
    void entryChanged(const DownloadAccount &account, const std::string &downloadId);
    void entryProgressed(const DownloadAccount &account, const std::string &downloadId, std::int64_t received, std::int64_t size);
    void confirm(const DownloadAccount &account, const DownloadEntry &entry);
    void sendNextReport(const DownloadAccount &account);
    void deliverLater();

    Loop &loop_;
    ApiClient &api_;
    milliseconds retryInterval_;
    /** Stands in where the app has none. */
    std::unique_ptr<Files> noFiles_;
    Files &files_;
    DownloadManifest manifest_;
    OfflineProgress progress_;
    DownloadTransfers transfers_;
    Timer retry_;

    /** Set while somebody is signed in. */
    std::optional<std::string> member_;
    std::optional<DownloadAccount> chosen_;
    std::optional<DownloadAccount> shown_;
    bool online_ = false;
    std::vector<DownloadAccount> accounts_;
    std::vector<DownloadRow> rows_;
    std::int64_t storedBytes_ = 0;
    std::optional<std::int64_t> freeBytes_;

    /** Counts sign-ins and sign-outs: the answer to an earlier session starts nothing in this one. */
    std::uint64_t session_ = 0;
    std::set<std::string, std::less<>> confirming_;
    bool sendingReport_ = false;
    Scope scope_;
};

} // namespace baander::client
