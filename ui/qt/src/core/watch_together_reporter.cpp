#include "core/watch_together_reporter.h"

#include "core/bridge/convert.h"

#include <utility>

namespace baander::core {

WatchTogetherReporter::WatchTogetherReporter(WatchTogether *group)
    : reporter_(group->coreGroup(), [this](const std::string &member, const std::string &path, const client::Json &body) {
        send(toQt(member), toQt(path), objectToQt(body));
    })
{
}

void WatchTogetherReporter::setExcludedMemberIds(const QStringList &memberIds)
{
    reporter_.setExcluded(listToCore(memberIds));
}

void WatchTogetherReporter::send(const QString &memberId, const QString &path, const QJsonObject &body)
{
    if (queue_) return queue_(memberId, path, body);
    if (ApiClient *api = apiResolver_ ? apiResolver_(memberId) : nullptr) api->postJson(path, body, [](const ApiResponse &) {});
}

} // namespace baander::core
