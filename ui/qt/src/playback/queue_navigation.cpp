#include "playback/queue_navigation.h"

#include <QRandomGenerator>
#include <QVariantMap>

#include <algorithm>
#include <numeric>

namespace baander::playback {

QString repeatModeName(RepeatMode mode)
{
    switch (mode) {
    case RepeatMode::Off: return QStringLiteral("off");
    case RepeatMode::All: return QStringLiteral("all");
    case RepeatMode::One: return QStringLiteral("one");
    }
    return QStringLiteral("off");
}

RepeatMode repeatModeFromName(const QString &name)
{
    if (name == QStringLiteral("all")) return RepeatMode::All;
    if (name == QStringLiteral("one")) return RepeatMode::One;
    return RepeatMode::Off;
}

bool isAvailable(const QVariant &track)
{
    return track.toMap().value(QStringLiteral("available"), true).toBool();
}

QList<int> shuffledOrder(qsizetype length, int first, QRandomGenerator &random)
{
    QList<int> order(length);
    std::iota(order.begin(), order.end(), 0);
    auto rest = order.begin();
    if (first >= 0 && first < length) {
        std::rotate(order.begin(), order.begin() + first, order.begin() + first + 1);
        ++rest;
    }
    std::shuffle(rest, order.end(), random);
    return order;
}

int nextIndex(const QVariantList &queue, int current, RepeatMode repeat, const QList<int> &order)
{
    QList<int> candidates = order;
    if (candidates.isEmpty()) {
        candidates.resize(queue.size());
        std::iota(candidates.begin(), candidates.end(), 0);
    }
    const auto following = candidates.begin() + (candidates.indexOf(current) + 1);
    if (repeat == RepeatMode::All) std::rotate(candidates.begin(), following, candidates.end());
    else candidates.erase(candidates.begin(), following);
    const auto next = std::ranges::find_if(candidates, [&queue](int index) {
        return index >= 0 && index < queue.size() && isAvailable(queue.at(index));
    });
    return next == candidates.end() ? -1 : *next;
}

int previousIndex(const QVariantList &queue, int current)
{
    const int length = static_cast<int>(queue.size());
    for (int offset = 1; offset <= length; ++offset) {
        const int index = (std::max(current, 0) - offset + length) % length;
        if (isAvailable(queue.at(index))) return index;
    }
    return -1;
}

} // namespace baander::playback
