#pragma once

#include <QList>
#include <QString>
#include <QVariantList>

class QRandomGenerator;

namespace baander::playback {

enum class RepeatMode { Off, All, One };

QString repeatModeName(RepeatMode mode);
/** `off`, `all` or `one`; anything else is Off. */
RepeatMode repeatModeFromName(const QString &name);

/** False only for a track marked unavailable; a track without the field is taken as available. */
bool isAvailable(const QVariant &track);

/** A random order of the queue's indices, with `first` at the front when it is one of them. */
QList<int> shuffledOrder(qsizetype length, int first, QRandomGenerator &random);

/**
 * The available track that follows `current` in queue order, or in `order` when that is not empty.
 * -1 when the queue ends there. Repeat all continues at the start and ends with `current` itself.
 */
int nextIndex(const QVariantList &queue, int current, RepeatMode repeat, const QList<int> &order);
/** The available track before `current` in queue order, continuing at the end; -1 without one. */
int previousIndex(const QVariantList &queue, int current);

} // namespace baander::playback
