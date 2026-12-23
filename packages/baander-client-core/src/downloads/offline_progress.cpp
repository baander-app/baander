#include "baander/client/downloads/offline_progress.h"

#include <algorithm>
#include <cmath>

namespace baander::client {

std::optional<WallTime> observedAt(const ProgressReport &report)
{
    const std::string kind = report.body["titleKind"].string();
    const std::string action = report.body["action"].string();
    const double position = report.body["positionSeconds"].number(-1);
    const bool valid = isServerId(report.videoId) && (kind == "movie" || kind == "episode" || kind == "extra")
        && isServerId(report.body["titleId"].string()) && (action == "pause" || action == "end") && std::isfinite(position) && position >= 0;
    return valid ? parseIsoTime(report.body["reportedAt"].string()) : std::nullopt;
}

bool OfflineProgress::add(const DownloadAccount &account, const ProgressReport &report)
{
    const auto time = observedAt(report);
    if (!time) return false;
    const auto earlier = find(account, report.videoId);
    return (earlier && observedAt(*earlier) > time) || manifest_.putProgress(account, report);
}

std::vector<ProgressReport> OfflineProgress::pending(const DownloadAccount &account) const
{
    std::vector<ProgressReport> reports = manifest_.progress(account);
    std::ranges::stable_sort(reports, {}, observedAt);
    return reports;
}

void OfflineProgress::settle(const DownloadAccount &account, const ProgressReport &answered)
{
    if (find(account, answered.videoId) == answered) manifest_.removeProgress(account, answered.videoId);
}

std::optional<ProgressReport> OfflineProgress::find(const DownloadAccount &account, std::string_view videoId) const
{
    const std::vector<ProgressReport> reports = manifest_.progress(account);
    const auto found = std::ranges::find(reports, videoId, &ProgressReport::videoId);
    return found == reports.end() ? std::nullopt : std::optional(*found);
}

} // namespace baander::client
