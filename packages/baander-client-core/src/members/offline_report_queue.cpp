#include "baander/client/members/offline_report_queue.h"

#include <utility>

namespace baander::client {

void OfflineReportQueue::add(QueuedReport report)
{
    reports_.push_back(std::move(report));
    flush();
}

void OfflineReportQueue::flush()
{
    if (sending_ || reports_.empty() || !ready_()) return;
    sending_ = true;
    const QueuedReport &report = reports_.front();
    api_.send(jsonRequest("POST", report.path, report.body), sent_.callback([this](const ApiAnswer &answer) {
        sending_ = false;
        if (answer.status < 200 || answer.status >= 500) return;
        reports_.pop_front();
        flush();
    }));
}

} // namespace baander::client
