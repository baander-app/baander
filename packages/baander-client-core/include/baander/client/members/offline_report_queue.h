#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"

#include <deque>
#include <functional>
#include <string>

namespace baander::client {

struct QueuedReport
{
    std::string path;
    Json body;

    friend bool operator==(const QueuedReport &, const QueuedReport &) = default;
};

/**
 * Reports of one member that wait while the live connection is down. Their bodies stay as they are, with
 * the times the player observed, and they go out one after another in their order.
 *
 * Every answer of the server settles a report, a refusal too. Without an answer, or after a fault of the
 * server, it stays at the head until the next flush().
 */
class OfflineReportQueue
{
public:
    /** The API client has to outlive the queue. `ready` says whether reports may be sent now. */
    OfflineReportQueue(ApiClient &api, std::function<bool()> ready) : api_(api), ready_(std::move(ready)) {}

    void add(QueuedReport report);
    void flush();
    const std::deque<QueuedReport> &reports() const { return reports_; }

private:
    ApiClient &api_;
    std::function<bool()> ready_;
    std::deque<QueuedReport> reports_;
    bool sending_ = false;
    Scope sent_;
};

} // namespace baander::client
