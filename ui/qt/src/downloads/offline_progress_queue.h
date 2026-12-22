#pragma once

#include "downloads/download_manifest.h"

namespace baander::downloads {

/**
 * The latest offline position per video for each account, kept in the manifest until the server
 * answers it. One report per video is enough because a newer position supersedes an older one.
 */
class OfflineProgressQueue
{
public:
    explicit OfflineProgressQueue(DownloadManifest &manifest);

    /**
     * Stores the report unless a newer observation of the same video is already queued. False when
     * the report is malformed or could not be stored.
     */
    bool enqueue(const Account &account, const ProgressReport &report);

    /** The account's reports, oldest observation first. */
    QList<ProgressReport> pending(const Account &account) const;

    /** Drops an answered report; one observed since then replaced it and stays. */
    void settle(const Account &account, const ProgressReport &answered);

private:
    std::optional<ProgressReport> queued(const Account &account, const QString &videoPublicId) const;

    DownloadManifest &manifest_;
};

} // namespace baander::downloads
