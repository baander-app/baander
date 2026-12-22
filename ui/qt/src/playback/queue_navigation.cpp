#include "playback/queue_navigation.h"

#include "core/bridge/convert.h"
#include "core/bridge/qt_loop_host.h"

#include <QVariantMap>

namespace baander::playback {

namespace {

client::AvailableAt availableIn(const QVariantList &queue)
{
    return [&queue](int index) { return isAvailable(queue.at(index)); };
}

} // namespace

RepeatMode repeatModeFromName(const QString &name)
{
    return client::repeatModeFromName(core::toCore(name));
}

bool isAvailable(const QVariant &track)
{
    // The one field the core reads, instead of the whole track.
    const QString field = QStringLiteral("available");
    return client::isAvailable(core::jsonToCore(QJsonObject{{field, QJsonValue::fromVariant(track.toMap().value(field))}}));
}

QList<int> shuffledOrder(qsizetype length, int first)
{
    const std::vector<int> order = client::shuffledOrder(static_cast<int>(length), first, core::appLoop());
    return {order.begin(), order.end()};
}

int nextIndex(const QVariantList &queue, int current, RepeatMode repeat, const QList<int> &order)
{
    return client::nextIndex(static_cast<int>(queue.size()), current, repeat, {order.begin(), order.end()}, availableIn(queue));
}

int previousIndex(const QVariantList &queue, int current)
{
    return client::previousIndex(static_cast<int>(queue.size()), current, availableIn(queue));
}

} // namespace baander::playback
