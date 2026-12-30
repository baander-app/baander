#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"

#include <cstddef>
#include <deque>
#include <functional>
#include <string>
#include <utility>

namespace baander::client {

struct QueuedReport
{
    std::string path;
    Json body;
    /** One with `PUT` states how things are, so that it takes the place of an earlier one that still waits. */
    std::string method = "POST";

    friend bool operator==(const QueuedReport &, const QueuedReport &) = default;
};

/**
 * Reports of one account that wait while they cannot be sent. Their bodies stay as they are, with the times
 * the player observed, and they go out one after another in their order.
 *
 * An answer that settlesReport() takes a report out of the queue. Until then it stays at the head, and the next
 * flush() sends it again.
 */
class OfflineReportQueue
{
public:
    /** As many wait at most, and the oldest go first. One that the server never takes cannot hold back the others for ever. */
    static constexpr std::size_t kMost = 500;
    /** As many go out with discard(). A longer line had no connection. */
    static constexpr std::size_t kLast = 10;

    /** The API client has to outlive the queue. `ready` says whether reports may be sent now. */
    OfflineReportQueue(ApiClient &api, std::function<bool()> ready) : api_(api), ready_(std::move(ready)) {}

    /**
     * Has the reports outlive the app: the queue begins with those in `stored` and gives `save` all that wait after
     * each change, before one is sent.
     */
    void keep(const Json &stored, std::function<void(const Json &reports)> save);

    void add(QueuedReport report);
    void flush();
    /** The device has another connection, over which the report whose answer is missing goes out again. */
    void networkChanged();
    /** Leaves the report on its way to the account's next queue, which sends it again. */
    void leaveSending();
    /**
     * Sends the last reports without waiting for an answer, forgets what waits and takes nothing more, because the
     * account leaves this device. Its owner removes what was kept.
     */
    void discard();
    const std::deque<QueuedReport> &reports() const { return reports_; }

    /** The server has the last report that waited, so what it says about the account is up to date. */
    Signal<> settled;

private:
    void changed();

    ApiClient &api_;
    std::function<bool()> ready_;
    std::function<void(const Json &)> save_;
    std::deque<QueuedReport> reports_;
    bool sending_ = false;
    bool closed_ = false;
    Scope sent_;
};

} // namespace baander::client
