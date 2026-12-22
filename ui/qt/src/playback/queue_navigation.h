#pragma once

#include "baander/client/media/queue_navigation.h"

#include <QList>
#include <QString>
#include <QVariantList>

namespace baander::playback {

using client::RepeatMode;

RepeatMode repeatModeFromName(const QString &name);
bool isAvailable(const QVariant &track);

/** The client core's rules for a queue of `PlaybackQueue`. */
QList<int> shuffledOrder(qsizetype length, int first);
int nextIndex(const QVariantList &queue, int current, RepeatMode repeat, const QList<int> &order);
int previousIndex(const QVariantList &queue, int current);

} // namespace baander::playback
