#pragma once

#include "core/api_client.h"
#include "core/watch_together.h"

#include "baander/client/members/watch_together_reporter.h"

#include <QJsonObject>
#include <QString>
#include <QStringList>

#include <functional>

namespace baander::core {

/** The client core's WatchTogetherReporter, which sends through the members' queues or their clients. */
class WatchTogetherReporter
{
public:
    using ApiResolver = std::function<ApiClient *(const QString &memberId)>;
    using Queue = std::function<void(const QString &memberId, const QString &path, const QJsonObject &body)>;

    explicit WatchTogetherReporter(WatchTogether *group);

    client::WatchTogetherReporter &coreReporter() { return reporter_; }

    void setApiResolver(ApiResolver resolver) { apiResolver_ = std::move(resolver); }
    /** Takes the place of the members' clients. */
    void setQueue(Queue queue) { queue_ = std::move(queue); }
    void setExcludedMemberIds(const QStringList &memberIds);
    void clearExcludedMemberIds() { reporter_.setExcluded({}); }

private:
    void send(const QString &memberId, const QString &path, const QJsonObject &body);

    ApiResolver apiResolver_;
    Queue queue_;
    client::WatchTogetherReporter reporter_;
};

} // namespace baander::core
