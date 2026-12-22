#pragma once

#include "playback/loudness_measure.h"
#include "playback/music_preferences.h"

#include <QList>
#include <QString>
#include <QStringList>

#include <optional>

namespace baander::playback {

/** Normalized biquad coefficients (a0 = 1) in the web player's RBJ formulation. */
struct BiquadCoefficients
{
    double b0 = 1;
    double b1 = 0;
    double b2 = 0;
    double a1 = 0;
    double a2 = 0;
};

struct FilterGraph
{
    QString lavfi;
    QString mpvAudioFilter;
    /** The filters of `lavfi` in order, each `name=key:value…` as it appears there. */
    QStringList stages;
    double preampMasterDb = 0;
    double normalizationGainDb = 0;
    double loudnessGainDb = 0;
    double totalGainDb = 0;
    bool hasEqualizer = false;
    bool hasLimiter = false;
    bool hasCompressor = false;
    bool hasStereo = false;
    bool hasCrossfeed = false;
    bool hasLoudnessContour = false;
    bool hasMasterGain = false;
    QList<BiquadCoefficients> biquads;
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

/**
 * Builds the lavfi chain for the member's equalizer and loudness normalisation. Graphic
 * bands and parametric filters use the same RBJ coefficients as the web player
 * (`filter-response.ts`), evaluated at the source sample rate; gain changes stay on the
 * identity volume filter and normalisation ends in `alimiter`.
 */
class EqualizerChain
{
public:
    static constexpr double kLimiterLimit = 0.891251; // -1 dBFS, below 0 dBFS.

    static QList<double> bandFrequencies();
    static QList<EqualizerFilter> activeFilters(const MusicAudioPreferences &preferences);
    static BiquadCoefficients biquad(const EqualizerFilter &filter, double sampleRate);
    static double biquadResponseDb(const BiquadCoefficients &coefficients, double frequency,
                                   double sampleRate);
    static double responseDb(const QList<EqualizerFilter> &filters, double frequency,
                             double sampleRate, double preampDb = 0);

    /** Target minus measured loudness, clamped to the web player's [-20, +6.0206] dB range. */
    static double normalizationGainDb(const MusicAudioPreferences &preferences,
                                      const std::optional<LoudnessMeasurement> &measurement);

    static FilterGraph build(const MusicAudioPreferences &preferences,
                             const std::optional<LoudnessMeasurement> &measurement,
                             double sampleRate, double playbackVolumePercent = 100.0);

    /**
     * The options that turn a running graph from one chain of stages into another. Rebuilding the
     * graph drops the filters' state, which clicks; without a value a rebuild is needed.
     */
    static std::optional<QList<FilterCommand>> commandsBetween(const QStringList &from, const QStringList &to);

    static QString mpvAudioFilter(const QString &lavfiGraph);
    static QString formatNumber(double value);
};

} // namespace baander::playback
