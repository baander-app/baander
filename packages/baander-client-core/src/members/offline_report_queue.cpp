#include "baander/client/members/offline_report_queue.h"

#include "baander/client/media/viewing_progress.h"

#include <utility>

namespace baander::client {

void OfflineReportQueue::keep(const Json &stored, std::function<void(const Json &reports)> save)
{
    for (const Json &report : stored.items()) {
        if (std::string path = report["path"].string(); !path.empty()) reports_.push_back({.path = std::move(path), .body = report["body"]});
    }
    save_ = std::move(save);
}

void OfflineReportQueue::changed()
{
    if (!save_) return;
    Json all = Json::array();
    for (const QueuedReport &report : reports_) all.append(Json::object({{"path", report.path}, {"body", report.body}}));
    save_(all);
}

void OfflineReportQueue::add(QueuedReport report)
{
    if (closed_) return;
    if (reports_.size() >= kMost && !sending_) reports_.pop_front();
    reports_.push_back(std::move(report));
    changed();
    flush();
}

void OfflineReportQueue::flush()
{
    if (sending_ || reports_.empty() || !ready_()) return;
    sending_ = true;
    const QueuedReport &report = reports_.front();
    api_.send(jsonRequest("POST", report.path, report.body), sent_.callback([this](const ApiAnswer &answer) {
        sending_ = false;
        if (!settlesReport(answer)) return;
        reports_.pop_front();
        changed();
        flush();
    }));
}

void OfflineReportQueue::networkChanged()
{
    leaveSending();
    flush();
}

void OfflineReportQueue::leaveSending()
{
    sent_.restart();
    sending_ = false;
}

void OfflineReportQueue::discard()
{
    leaveSending();
    closed_ = true;
    reports_.clear();
}

} // namespace baander::client
