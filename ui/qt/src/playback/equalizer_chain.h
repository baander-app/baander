#pragma once

#include "baander/client/media/sound_stage.h"

#include <QList>
#include <QString>
#include <QStringList>

#include <optional>
#include <vector>

namespace baander::playback {

struct FilterGraph
{
    QString lavfi;
    QString mpvAudioFilter;
    /** The filters of `lavfi` in order, each `name=key:value…` as it appears there. */
    QStringList stages;
};

/** One runtime option of a running lavfi filter, for mpv's `af-command`. */
struct FilterCommand
{
    QString key;
    QString value;
    /** The filter's instance name in the graph. */
    QString target;

    bool operator==(const FilterCommand &other) const = default;
};

/** Writes the client core's sound stages as filters of libavfilter, which mpv runs. */
class EqualizerChain
{
public:
    static FilterGraph build(const std::vector<client::SoundStage> &stages);
    /** The graph of filters that are written already, as commands may have changed them since. */
    static FilterGraph graphOf(QStringList filters);

    /**
     * The options that turn a running graph from one chain of stages into another. Rebuilding the
     * graph drops the filters' state, which clicks; without a value a rebuild is needed.
     */
    static std::optional<QList<FilterCommand>> commandsBetween(const QStringList &from, const QStringList &to);
};

} // namespace baander::playback
