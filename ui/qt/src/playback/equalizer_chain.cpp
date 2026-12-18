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

QString EqualizerChain::mpvAudioFilter(const QString &lavfiGraph)
{
    if (lavfiGraph.isEmpty()) return {};
    return QStringLiteral("@baander:lavfi=[%1]").arg(lavfiGraph);
}

FilterGraph EqualizerChain::build(const MusicAudioPreferences &preferences,
                                  const std::optional<LoudnessMeasurement> &measurement,
                                  double sampleRate)
{
    FilterGraph graph;
    if (!std::isfinite(sampleRate) || sampleRate <= 0) sampleRate = 48000.0;
    graph.normalizationGainDb = normalizationGainDb(preferences, measurement);
    graph.preampMasterDb = (preferences.eqEnabled ? preferences.preampDb : 0.0) + preferences.masterGain;
    graph.totalGainDb = graph.preampMasterDb + graph.normalizationGainDb;
    graph.volumeLinear = std::pow(10.0, graph.totalGainDb / 20.0);

    const QList<EqualizerFilter> filters = activeFilters(preferences);
    graph.hasEqualizer = preferences.eqEnabled;
    graph.hasLimiter = preferences.normalizationEnabled;
    for (const EqualizerFilter &filter : filters) {
        graph.biquads.append(biquad(filter, sampleRate));
    }

    QStringList parts;
    parts.append(QStringLiteral("volume=%1").arg(formatNumber(graph.volumeLinear)));
    for (const BiquadCoefficients &coefficients : graph.biquads) {
        parts.append(QStringLiteral("biquad=a0=1:b0=%1:b1=%2:b2=%3:a1=%4:a2=%5:precision=f64")
                         .arg(formatNumber(coefficients.b0), formatNumber(coefficients.b1),
                              formatNumber(coefficients.b2), formatNumber(coefficients.a1),
                              formatNumber(coefficients.a2)));
    }
    if (graph.hasLimiter) {
        parts.append(QStringLiteral("alimiter=limit=%1:level=0:asc=0").arg(formatNumber(kLimiterLimit)));
    }
    graph.lavfi = parts.join(QLatin1Char(','));
    graph.mpvAudioFilter = mpvAudioFilter(graph.lavfi);
    return graph;
}

} // namespace baander::playback
