#pragma once

#include "playback/loudness_measure.h"
#include "playback/music_preferences.h"

#include <QList>
#include <QString>
#include <QStringList>

#include <optional>

namespace baander::playback {

struct FilterGraph
{
    QString lavfi;
    QString mpvAudioFilter;
    /** The filters of `lavfi` in order, each `name=key:value…` as it appears there. */
    QStringList stages;
    double normalizationGainDb = 0;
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
    static FilterGraph build(const MusicAudioPreferences &preferences,
                             const std::optional<LoudnessMeasurement> &measurement,
                             double sampleRate, double playbackVolumePercent = 100.0);

    /**
     * The options that turn a running graph from one chain of stages into another. Rebuilding the
     * graph drops the filters' state, which clicks; without a value a rebuild is needed.
     */
    static std::optional<QList<FilterCommand>> commandsBetween(const QStringList &from, const QStringList &to);
};

} // namespace baander::playback
