#pragma once

#include "baander/client/downloads/manifest.h"

#include <optional>
#include <string_view>
#include <vector>

namespace baander::client {

/** The time a report's position was observed at. Nothing when the report is not one the server takes. */
std::optional<WallTime> observedAt(const ProgressReport &report);

/**
 * The newest place each account was at in a video it watched offline, kept in the manifest until the
 * server has answered it. One report for a video is enough, because a newer place replaces an older one.
 */
class OfflineProgress
{
public:
    explicit OfflineProgress(DownloadManifest &manifest) : manifest_(manifest) {}

    /** Keeps the report unless there is a newer one. False when it is no valid report or cannot be stored. */
    bool add(const DownloadAccount &account, const ProgressReport &report);
    /** The oldest observation first. */
    std::vector<ProgressReport> pending(const DownloadAccount &account) const;
    /** Drops an answered report. One that has replaced it since stays. */
    void settle(const DownloadAccount &account, const ProgressReport &answered);

private:
    std::optional<ProgressReport> find(const DownloadAccount &account, std::string_view videoId) const;

    DownloadManifest &manifest_;
};

} // namespace baander::client
