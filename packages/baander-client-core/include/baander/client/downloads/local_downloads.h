#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/time.h"
#include "baander/client/downloads/manifest.h"

#include <cstdint>
#include <expected>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** A download on this device. It has no transfer address, which nobody but the transfer may see. */
struct DownloadRow
{
    std::string downloadId;
    std::string videoId;
    DownloadTitle title;
    DownloadOrder order{};
    std::string folder;
    std::string fileName;
    std::string path;
    bool original = false;
    /** `transferring`, `paused`, `ready`, `failed`, or `missing` when a finished file is no longer in its folder */
    std::string status;
    /** `user`, `low_space` or `interrupted` */
    std::string pauseReason;
    /** One of the codes in `transfer_failure`. While it is `transferring`, what it waits to get over. */
    std::string failure;
    std::int64_t sizeBytes = 0;
    /** 0 for a file that is missing. */
    std::int64_t receivedBytes = 0;
    /** Where the person stopped watching it, 0 at its beginning and after its end. */
    double positionSeconds = 0;
    WallTime createdAt{};
    WallTime updatedAt{};

    friend bool operator==(const DownloadRow &, const DownloadRow &) = default;
};

/**
 * The downloads that this device keeps of the account that is shown, as the requests to the server and the
 * lists for a screen need them. AccountDownloads has the files.
 */
class LocalDownloads
{
public:
    virtual ~LocalDownloads() = default;

    /** Whether the shown account is the signed-in one, so that its server can be asked about it. */
    virtual bool online() const = 0;
    /** The oldest first. One that transfers and has every byte is being verified. */
    virtual const std::vector<DownloadRow> &rows() const = 0;
    const DownloadRow *find(std::string_view downloadId) const;

    /** Where new downloads go. */
    virtual std::string folder() const = 0;
    virtual std::int64_t storedBytes() const = 0;
    /** Free bytes in the folder, nothing when unknown. */
    virtual std::optional<std::int64_t> freeBytes() const = 0;

    /**
     * Keeps the title of a download that the signed-in member has just asked for, as the screen named it. A
     * download that was asked for elsewhere has the title of the server's row.
     */
    virtual void rememberTitle(std::string_view downloadId, DownloadTitle title) = 0;
    virtual std::optional<DownloadTitle> titleOf(std::string_view downloadId) const = 0;

    /**
     * The downloads that the person deleted while the server may have kept them, which are not fetched by
     * themselves. Where nothing keeps them they are fetched again.
     */
    virtual DownloadIds deleted() const { return {}; }
    virtual void setDeleted(DownloadIds /*downloadIds*/) {}

    /**
     * Fetches the file of a download in the form of an item of `GET /api/downloads`, whose state is
     * `ready` or `fetched`. For an entry that exists it goes on with the address in it, as after a new
     * sign-in. Without a title it takes the remembered one, and what that lacks from the item.
     */
    virtual std::expected<void, Failure> start(const Json &download, std::optional<DownloadTitle> title = {}) = 0;
    /** Goes on by the address the entry has. */
    virtual std::expected<void, Failure> resume(std::string_view downloadId) = 0;
    /**
     * Deletes the file and the entry on this device. The server's copy is another matter. An unfinished one
     * whose file has to be checked first stays in rows() until that is done.
     */
    virtual std::expected<void, Failure> remove(std::string_view downloadId) = 0;

    /** Another account is shown, or online() has changed. */
    Signal<> accountChanged;
    /** Bytes that arrive change a row without this signal. */
    Signal<> rowsChanged;
    Signal<const std::string &, std::int64_t, std::int64_t> progressed;
    Signal<> folderChanged;
    Signal<> storageChanged;
    /** The server knows that the file is here, so its own row changed. */
    Signal<const std::string &> confirmed;
};

} // namespace baander::client
