#include "core/offline_report_queue.h"

#include "core/api_client.h"

namespace baander::core {

OfflineReportQueue::OfflineReportQueue(QObject *parent)
    : QObject(parent)
{
}

void OfflineReportQueue::enqueue(const QString &path, const QJsonObject &body)
{
    reports_.append(QueuedReport{path, body});
    if (ready_ && ready_()) flush();
}

void OfflineReportQueue::clear()
{
    reports_.clear();
    flushing_ = false;
}

void OfflineReportQueue::setReadyPredicate(std::function<bool()> ready)
{
    ready_ = std::move(ready);
}

void OfflineReportQueue::setApiClient(ApiClient *api)
{
    api_ = api;
}

void OfflineReportQueue::flush()
{
    if (flushing_ || api_ == nullptr || reports_.isEmpty()) return;
    if (ready_ && !ready_()) return;
    flushing_ = true;
    sendNext();
}

void OfflineReportQueue::sendNext()
{
    if (reports_.isEmpty()) {
        flushing_ = false;
        emit drained();
        return;
    }
    if (!api_ || (ready_ && !ready_())) {
        flushing_ = false;
        return;
    }
    const QueuedReport report = reports_.first();
    api_->postJson(report.path, report.body, [this, report](const ApiResponse &response) {
        // A server answer settles the report whether the server accepted or refused it; only a
        // dropped or unavailable transport keeps it queued for the next connection.
        const bool answered = response.status >= 200 && response.status < 500;
        if (!answered) {
            flushing_ = false;
            emit reportFailed(report.path, response.error.isEmpty()
                                                ? QStringLiteral("Report delivery failed (%1).").arg(response.status)
                                                : response.error);
            return;
        }
        if (!reports_.isEmpty()) reports_.removeFirst();
        emit reportDelivered(report.path, report.body);
        sendNext();
    });
}

} // namespace baander::core
