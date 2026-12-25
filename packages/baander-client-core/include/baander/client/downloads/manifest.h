#pragma once

#include "baander/client/base/loop.h"
#include "baander/client/downloads/paths.h"
#include "baander/client/media/viewing_progress.h"
#include "baander/client/platform/files.h"
#include "baander/client/platform/log.h"
#include "baander/client/platform/storage.h"

#include <cstdint>
#include <expected>
#include <map>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

enum class DownloadStatus { Transferring, Paused, Ready, Failed };
enum class DownloadPause { None, User, LowSpace, Interrupted };

/** `transferring`, `paused`, `ready` or `failed` */
std::string_view nameOf(DownloadStatus status);
/** `user`, `low_space`, `interrupted`, or empty for None */
std::string_view nameOf(DownloadPause pause);

using DownloadIds = std::set<std::string, std::less<>>;

struct DownloadTitle
{
    /** `movie`, `episode` or `extra` with the title's public id; both empty when the title is unknown. */
    std::string kind;
    std::string id;
    std::string name;

    friend bool operator==(const DownloadTitle &, const DownloadTitle &) = default;
};

/** What was asked for, which the server's list stops telling once the server has let go of its copy. */
struct DownloadOrder
{
    /** In the words of selectionText(); empty when unknown. */
    std::string choice;
    /** The mean quality score of its estimate. */
    std::optional<double> meanScore;
    std::optional<WallTime> requestedAt;

    friend bool operator==(const DownloadOrder &, const DownloadOrder &) = default;
};

struct DownloadEntry
{
    std::string downloadId;
    std::string videoId;
    DownloadTitle title;
    DownloadOrder order{};
    std::string folder;
    std::string fileName;
    /** A transfer capability: whoever holds it can fetch the file, so it is never logged or shown. */
    std::string url;
    bool original = false;
    /** The SHA-256 the file must have, in lower-case hex. */
    std::string sha256;
    DownloadStatus status = DownloadStatus::Transferring;
    DownloadPause pause = DownloadPause::None;
    /** One of the codes in `transfer_failure`: why a transfer failed, or what a running one waits to get over. */
    std::string failure;
    /** The size of the whole file, 0 while unknown. */
    std::int64_t sizeBytes = 0;
    std::int64_t receivedBytes = 0;
    std::string etag;
    /** The file is verified and the server has not yet answered that it was told. */
    bool confirmationPending = false;
    /** Where the person stopped watching the file, 0 at its beginning and after its end. */
    double positionSeconds = 0;
    WallTime createdAt{};
    WallTime updatedAt{};

    std::string path() const { return pathIn(folder, fileName); }
    std::string partPath() const { return path() + ".part"; }

    friend bool operator==(const DownloadEntry &, const DownloadEntry &) = default;
};

/**
 * The downloads and the undelivered progress of every account on this device, as the private entry
 * `downloads.json`: it holds transfer capabilities. When a part of it is damaged, the whole is kept as
 * `downloads.json.damaged-<time>` and what could be read goes on. An entry that cannot be read at all
 * is reported, and nothing is written over it.
 *
 * A download stored as transferring belongs to a process that ended, so it is loaded as interrupted
 * with the size of its partial file.
 */
class DownloadManifest
{
public:
    DownloadManifest(Loop &loop, Storage &storage, const Files &files, Log &log, std::string defaultFolder);

    /** Where new downloads are stored. An entry keeps the folder it started in. */
    const std::string &folder() const { return folder_.empty() ? defaultFolder_ : folder_; }
    std::expected<void, std::string> setFolder(std::string folder);

    /** The oldest first. */
    std::vector<DownloadEntry> entries(const DownloadAccount &account) const;
    std::optional<DownloadEntry> entry(const DownloadAccount &account, std::string_view downloadId) const;
    std::expected<void, std::string> put(const DownloadAccount &account, const DownloadEntry &entry);
    /** Replaces an entry in memory only, for progress that the size of the partial file records. */
    void update(const DownloadAccount &account, const DownloadEntry &entry);
    /** The server knows that the file is here. An entry that is for another file by now stays unconfirmed. */
    void confirm(const DownloadAccount &account, std::string_view downloadId, std::string_view sha256);
    void putPosition(const DownloadAccount &account, std::string_view downloadId, double seconds);
    void remove(const DownloadAccount &account, std::string_view downloadId);

    /** The title a download was asked for, as the screen named it. */
    std::optional<DownloadTitle> title(const DownloadAccount &account, std::string_view downloadId) const;
    void putTitle(const DownloadAccount &account, std::string_view downloadId, DownloadTitle title);

    /** Those that the person deleted while the server may have kept them. */
    DownloadIds deleted(const DownloadAccount &account) const;
    void setDeleted(const DownloadAccount &account, DownloadIds downloadIds);

    std::vector<ProgressReport> progress(const DownloadAccount &account) const;
    /** Replaces the report about the same video. */
    std::expected<void, std::string> putProgress(const DownloadAccount &account, const ProgressReport &report);
    void removeProgress(const DownloadAccount &account, std::string_view videoId);

    /** Those with downloads or undelivered progress. */
    std::vector<DownloadAccount> accounts() const;
    /** The paths of all accounts' entries, which can be in one folder. */
    UsedPaths usedPaths() const;

private:
    struct AccountState
    {
        DownloadAccount account;
        std::vector<DownloadEntry> entries;
        std::vector<ProgressReport> progress;
        std::map<std::string, DownloadTitle, std::less<>> titles;
        DownloadIds deleted;
    };

    const AccountState *find(const DownloadAccount &account) const;
    AccountState &state(const DownloadAccount &account);
    void load();
    /** Whether everything in it could be read. */
    bool read(const Json &stored);
    std::optional<DownloadEntry> readEntry(const Json &stored) const;
    std::expected<void, std::string> save();
    /** For a change that holds until the app quits even when it cannot be stored. */
    void saveOrWarn();

    Loop &loop_;
    Storage &storage_;
    const Files &files_;
    Log &log_;
    std::string defaultFolder_;
    std::string folder_;
    std::vector<AccountState> accounts_;
    /** Why the stored entry must stay as it is. */
    std::optional<std::string> unreadable_;
};

} // namespace baander::client
