#include "playback/equalizer_chain.h"

#include <QStringList>

#include <algorithm>
#include <cmath>
#include <limits>

namespace baander::playback {

namespace {

constexpr double kPi = 3.14159265358979323846;
constexpr double kMaxNormalizationBoostDb = 6.020599913279624; // 20 * log10(2)

QString filterTypeName(int index)
{
    if (index == 0) return QStringLiteral("lowshelf");
    if (index == 9) return QStringLiteral("highshelf");
    return QStringLiteral("peaking");
}

QString signedTerm(double value, const QString &channel)
{
    if (value < 0) return QStringLiteral("-%1*%2").arg(EqualizerChain::formatNumber(-value), channel);
    return QStringLiteral("+%1*%2").arg(EqualizerChain::formatNumber(value), channel);
}

QString stereoMatrix(double direct, double cross)
{
    return QStringLiteral("pan=stereo|c0=") + EqualizerChain::formatNumber(direct)
        + QStringLiteral("*c0") + signedTerm(cross, QStringLiteral("c1"))
        + QStringLiteral("|c1=") + EqualizerChain::formatNumber(direct)
        + QStringLiteral("*c1") + signedTerm(cross, QStringLiteral("c0"));
}

double crossfeedAmount(const QString &preset)
{
    if (preset == QStringLiteral("light")) return 0.2;
    if (preset == QStringLiteral("heavy")) return 0.7;
    return 0.4;
}

QStringList validChainOrder(const QStringList &requested)
{
    const QStringList defaults = MusicAudioPreferences::defaultChainOrder();
    if (requested.size() != defaults.size()) return defaults;
    QStringList result;
    for (const QString &module : requested) {
        if (!defaults.contains(module) || result.contains(module)) return defaults;
        result.append(module);
    }
    return result;
}

} // namespace

QList<double> EqualizerChain::bandFrequencies()
{
    return {31.5, 63.0, 125.0, 250.0, 500.0, 1000.0, 2000.0, 4000.0, 8000.0, 16000.0};
}

QList<EqualizerFilter> EqualizerChain::activeFilters(const MusicAudioPreferences &preferences)
{
    if (!preferences.eqEnabled) return {};
    if (preferences.eqMode == QStringLiteral("parametric")) {
        QList<EqualizerFilter> enabled;
        for (const EqualizerFilter &filter : preferences.filters) {
            if (filter.enabled) enabled.append(filter);
        }
        return enabled;
    }
    const QList<double> frequencies = bandFrequencies();
    QList<EqualizerFilter> filters;
    for (int i = 0; i < frequencies.size(); ++i) {
        EqualizerFilter filter;
        filter.enabled = true;
        filter.type = filterTypeName(i);
        filter.frequency = frequencies.at(i);
        filter.gain = i < preferences.bands.size() ? preferences.bands.at(i).gain : 0.0;
        filter.q = i < preferences.bands.size() ? preferences.bands.at(i).q : 0.7;
        filters.append(filter);
    }
    return filters;
}

BiquadCoefficients EqualizerChain::biquad(const EqualizerFilter &filter, double sampleRate)
{
    if (!std::isfinite(sampleRate) || sampleRate <= 0) sampleRate = 48000.0;
    const double frequency = std::min(filter.frequency, sampleRate / 2.0 * 0.999);
    const double omega = 2.0 * kPi * frequency / sampleRate;
    const double cosine = std::cos(omega);
    const double a = std::pow(10.0, filter.gain / 40.0);
    const double alpha = std::sin(omega) / (2.0 * std::max(filter.q, 1e-6));
    const double beta = 2.0 * std::sqrt(a) * alpha;

    double ff0 = 0;
    double ff1 = 0;
    double ff2 = 0;
    double fb0 = 1;
    double fb1 = 0;
    double fb2 = 0;
    if (filter.type == QStringLiteral("lowshelf")) {
        ff0 = a * (a + 1.0 - (a - 1.0) * cosine + beta);
        ff1 = 2.0 * a * (a - 1.0 - (a + 1.0) * cosine);
        ff2 = a * (a + 1.0 - (a - 1.0) * cosine - beta);
        fb0 = a + 1.0 + (a - 1.0) * cosine + beta;
        fb1 = -2.0 * (a - 1.0 + (a + 1.0) * cosine);
        fb2 = a + 1.0 + (a - 1.0) * cosine - beta;
    } else if (filter.type == QStringLiteral("highshelf")) {
        ff0 = a * (a + 1.0 + (a - 1.0) * cosine + beta);
        ff1 = -2.0 * a * (a - 1.0 + (a + 1.0) * cosine);
        ff2 = a * (a + 1.0 + (a - 1.0) * cosine - beta);
        fb0 = a + 1.0 - (a - 1.0) * cosine + beta;
        fb1 = 2.0 * (a - 1.0 - (a + 1.0) * cosine);
        fb2 = a + 1.0 - (a - 1.0) * cosine - beta;
    } else {
        ff0 = 1.0 + alpha * a;
        ff1 = -2.0 * cosine;
        ff2 = 1.0 - alpha * a;
        fb0 = 1.0 + alpha / a;
        fb1 = -2.0 * cosine;
        fb2 = 1.0 - alpha / a;
    }

    BiquadCoefficients coefficients;
    coefficients.b0 = ff0 / fb0;
    coefficients.b1 = ff1 / fb0;
    coefficients.b2 = ff2 / fb0;
    coefficients.a1 = fb1 / fb0;
    coefficients.a2 = fb2 / fb0;
    return coefficients;
}

double EqualizerChain::biquadResponseDb(const BiquadCoefficients &coefficients, double frequency,
                                        double sampleRate)
{
    if (!std::isfinite(sampleRate) || sampleRate <= 0) sampleRate = 48000.0;
    const double omega = 2.0 * kPi * frequency / sampleRate;
    const double cosine = std::cos(omega);
    const double sine = std::sin(omega);
    const double cosine2 = std::cos(2.0 * omega);
    const double sine2 = std::sin(2.0 * omega);
    const double numeratorReal = coefficients.b0 + coefficients.b1 * cosine + coefficients.b2 * cosine2;
    const double numeratorImag = -(coefficients.b1 * sine + coefficients.b2 * sine2);
    const double denominatorReal = 1.0 + coefficients.a1 * cosine + coefficients.a2 * cosine2;
    const double denominatorImag = -(coefficients.a1 * sine + coefficients.a2 * sine2);
    const double numeratorPower = numeratorReal * numeratorReal + numeratorImag * numeratorImag;
    const double denominatorPower = denominatorReal * denominatorReal + denominatorImag * denominatorImag;
    if (numeratorPower <= 0 || denominatorPower <= 0) return -std::numeric_limits<double>::infinity();
    return 10.0 * std::log10(numeratorPower / denominatorPower);
}

double EqualizerChain::responseDb(const QList<EqualizerFilter> &filters, double frequency,
                                  double sampleRate, double preampDb)
{
    double gain = preampDb;
    for (const EqualizerFilter &filter : filters) {
        if (!filter.enabled) continue;
        gain += biquadResponseDb(biquad(filter, sampleRate), frequency, sampleRate);
    }
    return gain;
}

double EqualizerChain::normalizationGainDb(const MusicAudioPreferences &preferences,
                                           const std::optional<LoudnessMeasurement> &measurement)
{
    if (!preferences.normalizationEnabled || !measurement || !measurement->valid) return 0.0;
    const double lufs = measurement->integratedLufs;
    if (!std::isfinite(lufs) || lufs <= -60.0) return 0.0;
    const double gain = preferences.targetLufs - lufs;
    return std::clamp(gain, -20.0, kMaxNormalizationBoostDb);
}

QString EqualizerChain::formatNumber(double value)
{
    if (!std::isfinite(value)) return QStringLiteral("0");
    if (value == 0) return QStringLiteral("0");
    return QString::number(value, 'g', 12);
}

std::optional<QList<FilterCommand>> EqualizerChain::commandsBetween(const QStringList &from, const QStringList &to)
{
    static const QStringList adjustable{QStringLiteral("volume"), QStringLiteral("biquad"),
                                        QStringLiteral("acompressor")};
    if (from.size() != to.size()) return std::nullopt;
    QList<FilterCommand> commands;
    for (qsizetype index = 0; index < to.size(); ++index) {
        if (from.at(index) == to.at(index)) continue;
        const QString name = to.at(index).section(QLatin1Char('='), 0, 0);
        if (name != from.at(index).section(QLatin1Char('='), 0, 0) || !adjustable.contains(name)) return std::nullopt;
        const QStringList before = from.at(index).section(QLatin1Char('='), 1).split(QLatin1Char(':'));
        const QStringList after = to.at(index).section(QLatin1Char('='), 1).split(QLatin1Char(':'));
        for (qsizetype option = 0; option < after.size(); ++option) {
            if (before.value(option) == after.at(option)) continue;
            commands.append({.key = after.at(option).section(QLatin1Char('='), 0, 0),
                             .value = after.at(option).section(QLatin1Char('='), 1),
                             .target = QStringLiteral("Parsed_%1_%2").arg(name).arg(index)});
        }
    }
    return commands;
}

QString EqualizerChain::mpvAudioFilter(const QString &lavfiGraph)
{
    if (lavfiGraph.isEmpty()) return {};
    return QStringLiteral("@baander:lavfi=[%1]").arg(lavfiGraph);
}

FilterGraph EqualizerChain::build(const MusicAudioPreferences &preferences,
                                  const std::optional<LoudnessMeasurement> &measurement,
                                  double sampleRate, double playbackVolumePercent)
{
    FilterGraph graph;
    if (!std::isfinite(sampleRate) || sampleRate <= 0) sampleRate = 48000.0;
    graph.normalizationGainDb = normalizationGainDb(preferences, measurement);
    graph.preampMasterDb = (preferences.eqEnabled ? preferences.preampDb : 0.0) + preferences.masterGain;
    double loudnessLinear = 1.0;
    if (preferences.loudnessContourEnabled) {
        const double volume = std::clamp(playbackVolumePercent, 0.0, 100.0);
        const double boost = std::max(0.0, (50.0 - volume) / 100.0);
        loudnessLinear = 1.0 + boost;
    }
    graph.loudnessGainDb = 20.0 * std::log10(loudnessLinear);
    graph.totalGainDb = graph.preampMasterDb + graph.normalizationGainDb + graph.loudnessGainDb;

    const QList<EqualizerFilter> filters = activeFilters(preferences);
    graph.hasEqualizer = preferences.eqEnabled;
    graph.hasLimiter = preferences.normalizationEnabled;

    QStringList parts;
    const auto appendVolume = [&parts](double linear) {
        parts.append(QStringLiteral("volume=volume=%1").arg(formatNumber(linear)));
    };
    // The preamp precedes the reorderable stages in the web processor.
    if (preferences.eqEnabled) appendVolume(std::pow(10.0, preferences.preampDb / 20.0));

    bool stereoLayout = false;
    for (const QString &module : validChainOrder(preferences.chainOrder)) {
        if (module == QStringLiteral("eq")) {
            if (!preferences.eqEnabled) continue;
            for (const EqualizerFilter &filter : filters) {
                const BiquadCoefficients coefficients = biquad(filter, sampleRate);
                graph.biquads.append(coefficients);
                parts.append(QStringLiteral("biquad=a0=1:b0=%1:b1=%2:b2=%3:a1=%4:a2=%5:precision=f64")
                                 .arg(formatNumber(coefficients.b0), formatNumber(coefficients.b1),
                                      formatNumber(coefficients.b2), formatNumber(coefficients.a1),
                                      formatNumber(coefficients.a2)));
            }
        } else if (module == QStringLiteral("compressor")) {
            if (!preferences.compressionEnabled) continue;
            graph.hasCompressor = true;
            const double threshold = std::clamp(std::pow(10.0, std::clamp(preferences.compressorThreshold, -50.0, 0.0) / 20.0),
                                                0.000976563, 1.0);
            const double ratio = std::clamp(preferences.compressorRatio, 1.0, 20.0);
            // libavfilter's acompressor knee option spans 1..8; web values above that clamp to the softest knee.
            const double knee = std::clamp(preferences.compressorKnee, 1.0, 8.0);
            const double attack = std::clamp(preferences.compressorAttack, 0.01, 2000.0);
            const double release = std::clamp(preferences.compressorRelease, 0.01, 9000.0);
            parts.append(QStringLiteral("acompressor=threshold=%1:ratio=%2:knee=%3:attack=%4:release=%5:detection=rms:link=average")
                             .arg(formatNumber(threshold), formatNumber(ratio), formatNumber(knee),
                                  formatNumber(attack), formatNumber(release)));
        } else if (module == QStringLiteral("stereo")) {
            if (!preferences.stereoEnabled) continue;
            graph.hasStereo = true;
            double mid = 1.0;
            double side = std::clamp(preferences.stereoWidth, 0.0, 2.0);
            if (preferences.stereoMode == QStringLiteral("mid")) {
                mid = 1.0;
                side = 0.0;
            } else if (preferences.stereoMode == QStringLiteral("side")) {
                mid = 0.0;
                side = 1.0;
            }
            if (!stereoLayout) {
                parts.append(QStringLiteral("aformat=channel_layouts=stereo"));
                stereoLayout = true;
            }
            parts.append(stereoMatrix((mid + side) / 2.0, (mid - side) / 2.0));
        } else if (module == QStringLiteral("crossfeed")) {
            if (!preferences.crossfeedEnabled) continue;
            graph.hasCrossfeed = true;
            if (!stereoLayout) {
                parts.append(QStringLiteral("aformat=channel_layouts=stereo"));
                stereoLayout = true;
            }
            parts.append(stereoMatrix(1.0, crossfeedAmount(preferences.crossfeedPreset)));
        } else if (module == QStringLiteral("loudness")) {
            if (!preferences.loudnessContourEnabled) continue;
            graph.hasLoudnessContour = true;
            appendVolume(loudnessLinear);
        } else if (module == QStringLiteral("masterGain")) {
            if (std::abs(preferences.masterGain) <= 1e-9) continue;
            graph.hasMasterGain = true;
            appendVolume(std::pow(10.0, preferences.masterGain / 20.0));
        }
    }

    if (preferences.normalizationEnabled) {
        appendVolume(std::pow(10.0, graph.normalizationGainDb / 20.0));
        parts.append(QStringLiteral("alimiter=limit=%1:level=0:asc=0").arg(formatNumber(kLimiterLimit)));
    }
    if (parts.isEmpty()) appendVolume(1.0);

    graph.lavfi = parts.join(QLatin1Char(','));
    graph.mpvAudioFilter = mpvAudioFilter(graph.lavfi);
    graph.stages = parts;
    return graph;
}

} // namespace baander::playback
