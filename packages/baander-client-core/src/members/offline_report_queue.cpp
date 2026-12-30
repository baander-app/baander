#include "baander/client/members/offline_report_queue.h"

#include "baander/client/media/viewing_progress.h"

#include <algorithm>
#include <cstddef>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

Json toJson(const QueuedReport &report)
{
    Json stored = Json::object({{"path", report.path}, {"body", report.body}});
    if (report.method != QueuedReport().method) stored.set("method", report.method);
    return stored;
}

} // namespace

void OfflineReportQueue::keep(const Json &stored, std::function<void(const Json &reports)> save)
{
    for (const Json &report : stored.items()) {
        if (std::string path = report["path"].string(); !path.empty()) reports_.push_back({.path = std::move(path), .body = report["body"], .method = report["method"].string(QueuedReport().method)});
    }
    save_ = std::move(save);
}

void OfflineReportQueue::changed()
{
    if (!save_) return;
    Json all = Json::array();
    for (const QueuedReport &report : reports_) all.append(toJson(report));
    save_(all);
}

void OfflineReportQueue::add(QueuedReport report)
{
    if (closed_) return;
    if (report.method == "PUT") {
        const auto waiting = std::next(reports_.begin(), sending_ ? 1 : 0);
        reports_.erase(std::remove_if(waiting, reports_.end(), [&report](const QueuedReport &earlier) {
            return earlier.method == report.method && earlier.path == report.path;
        }), reports_.end());
    }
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
    api_.send(jsonRequest(report.method, report.path, report.body), sent_.callback([this](const ApiAnswer &answer) {
        sending_ = false;
        if (!settlesReport(answer)) return;
        reports_.pop_front();
        changed();
        flush();
        if (reports_.empty()) settled();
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
    if (ready_()) {
        const std::size_t waiting = reports_.size() - (sending_ ? 1 : 0);
        for (auto report = std::prev(reports_.end(), static_cast<std::ptrdiff_t>(std::min(waiting, kLast))); report != reports_.end(); ++report) {
            api_.send(jsonRequest(report->method, report->path, report->body), [](const ApiAnswer &) {});
        }
    }
    leaveSending();
    closed_ = true;
    reports_.clear();
}

} // namespace baander::client
