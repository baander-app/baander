#include "downloads/offline_progress_queue.h"

#include <algorithm>
#include <cmath>

namespace baander::downloads {

namespace {

bool isValid(const ProgressReport &report)
{
    const bool knownKind = report.titleKind == u"movie" || report.titleKind == u"episode" || report.titleKind == u"extra";
    const bool knownAction = report.action == u"pause" || report.action == u"end";
    return isValidId(report.videoPublicId) && knownKind && isValidId(report.titleId) && knownAction
        && std::isfinite(report.positionSeconds) && report.positionSeconds >= 0 && report.reportedAt.isValid();
}

} // namespace

OfflineProgressQueue::OfflineProgressQueue(DownloadManifest &manifest)
    : manifest_(manifest)
{
}

bool OfflineProgressQueue::enqueue(const Account &account, const ProgressReport &report)
{
    if (!isValid(report)) return false;
    const auto existing = queued(account, report.videoPublicId);
    return (existing && existing->reportedAt > report.reportedAt) || manifest_.putProgress(account, report);
}

QList<ProgressReport> OfflineProgressQueue::pending(const Account &account) const
{
    QList<ProgressReport> reports = manifest_.progress(account);
    std::ranges::stable_sort(reports, {}, &ProgressReport::reportedAt);
    return reports;
}

void OfflineProgressQueue::settle(const Account &account, const ProgressReport &answered)
{
    const auto existing = queued(account, answered.videoPublicId);
    if (existing && existing->reportedAt == answered.reportedAt) manifest_.removeProgress(account, answered.videoPublicId);
}

std::optional<ProgressReport> OfflineProgressQueue::queued(const Account &account, const QString &videoPublicId) const
{
    const QList<ProgressReport> reports = manifest_.progress(account);
    const auto found = std::ranges::find(reports, videoPublicId, &ProgressReport::videoPublicId);
    return found == reports.end() ? std::nullopt : std::optional(*found);
}

} // namespace baander::downloads
