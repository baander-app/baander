#include "playback/equalizer_chain.h"
#include "playback/music_preferences.h"

#include <QJsonArray>
#include <QJsonObject>
#include <QRegularExpression>
#include <QStringList>
#include <QTest>

#include <algorithm>
#include <cmath>
#include <limits>

using namespace Qt::StringLiterals;
using namespace baander::playback;

namespace {

struct WebFilter
{
    enum class Type { Peaking, LowShelf, HighShelf };
    Type type = Type::Peaking;
    double frequency = 1000;
    double gain = 0;
    double q = 0.7;
};

struct WebCoefficients
{
    double ff[3] = {1, 0, 0};
    double fb[3] = {1, 0, 0};
};

WebCoefficients webCoefficients(const WebFilter &filter, double sampleRate)
{
    const double frequency = std::min(filter.frequency, sampleRate / 2.0 * 0.999);
    const double omega = 2.0 * M_PI * frequency / sampleRate;
    const double cosine = std::cos(omega);
    const double a = std::pow(10.0, filter.gain / 40.0);
    const double alpha = std::sin(omega) / (2.0 * filter.q);
    const double beta = 2.0 * std::sqrt(a) * alpha;
    WebCoefficients coefficients;
    if (filter.type == WebFilter::Type::Peaking) {
        coefficients.ff[0] = 1 + alpha * a;
        coefficients.ff[1] = -2 * cosine;
        coefficients.ff[2] = 1 - alpha * a;
        coefficients.fb[0] = 1 + alpha / a;
        coefficients.fb[1] = -2 * cosine;
        coefficients.fb[2] = 1 - alpha / a;
    } else if (filter.type == WebFilter::Type::LowShelf) {
        coefficients.ff[0] = a * (a + 1 - (a - 1) * cosine + beta);
        coefficients.ff[1] = 2 * a * (a - 1 - (a + 1) * cosine);
        coefficients.ff[2] = a * (a + 1 - (a - 1) * cosine - beta);
        coefficients.fb[0] = a + 1 + (a - 1) * cosine + beta;
        coefficients.fb[1] = -2 * (a - 1 + (a + 1) * cosine);
        coefficients.fb[2] = a + 1 + (a - 1) * cosine - beta;
    } else {
        coefficients.ff[0] = a * (a + 1 + (a - 1) * cosine + beta);
        coefficients.ff[1] = -2 * a * (a - 1 + (a + 1) * cosine);
        coefficients.ff[2] = a * (a + 1 + (a - 1) * cosine - beta);
        coefficients.fb[0] = a + 1 - (a - 1) * cosine + beta;
        coefficients.fb[1] = 2 * (a - 1 - (a + 1) * cosine);
        coefficients.fb[2] = a + 1 - (a - 1) * cosine - beta;
    }
    return coefficients;
}

double webResponseDb(const QList<WebFilter> &filters, double frequency, double sampleRate, double preampDb = 0)
{
    const double omega = 2.0 * M_PI * frequency / sampleRate;
    double gain = preampDb;
    for (const WebFilter &filter : filters) {
        const WebCoefficients coefficients = webCoefficients(filter, sampleRate);
        const auto power = [omega](const double *values) {
            double real = 0;
            double imaginary = 0;
            for (int i = 0; i < 3; ++i) {
                real += values[i] * std::cos(omega * i);
                imaginary -= values[i] * std::sin(omega * i);
            }
            return real * real + imaginary * imaginary;
        };
        gain += 10.0 * std::log10(power(coefficients.ff) / power(coefficients.fb));
    }
    return gain;
}

struct ParsedBiquad
{
    double b0 = 1;
    double b1 = 0;
    double b2 = 0;
    double a1 = 0;
    double a2 = 0;
};

QList<ParsedBiquad> parseLavfiBiquads(const QString &lavfi)
{
    QList<ParsedBiquad> result;
    const QStringList filters = lavfi.split(QLatin1Char(','));
    for (const QString &filter : filters) {
        if (!filter.startsWith(u"biquad="_s)) continue;
        const QStringList options = filter.mid(u"biquad="_s.size()).split(QLatin1Char(':'));
        ParsedBiquad biquad;
        for (const QString &option : options) {
            const qsizetype equals = option.indexOf(QLatin1Char('='));
            if (equals <= 0) continue;
            const QString key = option.left(equals);
            bool ok = false;
            const double value = option.mid(equals + 1).toDouble(&ok);
            if (!ok) continue;
            if (key == u"b0"_s) biquad.b0 = value;
            else if (key == u"b1"_s) biquad.b1 = value;
            else if (key == u"b2"_s) biquad.b2 = value;
            else if (key == u"a0"_s && std::abs(value - 1.0) > 1e-9) return {};
            else if (key == u"a1"_s) biquad.a1 = value;
            else if (key == u"a2"_s) biquad.a2 = value;
        }
        result.append(biquad);
    }
    return result;
}

double parsedResponseDb(const QList<ParsedBiquad> &biquads, double frequency, double sampleRate)
{
    double gain = 0;
    const double omega = 2.0 * M_PI * frequency / sampleRate;
    for (const ParsedBiquad &biquad : biquads) {
        const double cosine = std::cos(omega);
        const double sine = std::sin(omega);
        const double cosine2 = std::cos(2 * omega);
        const double sine2 = std::sin(2 * omega);
        const double numeratorReal = biquad.b0 + biquad.b1 * cosine + biquad.b2 * cosine2;
        const double numeratorImag = -(biquad.b1 * sine + biquad.b2 * sine2);
        const double denominatorReal = 1 + biquad.a1 * cosine + biquad.a2 * cosine2;
        const double denominatorImag = -(biquad.a1 * sine + biquad.a2 * sine2);
        gain += 10.0 * std::log10((numeratorReal * numeratorReal + numeratorImag * numeratorImag)
                                  / (denominatorReal * denominatorReal + denominatorImag * denominatorImag));
    }
    return gain;
}

MusicAudioPreferences rockPreferences()
{
    MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
    preferences.eqEnabled = true;
    preferences.eqMode = u"graphic"_s;
    const QList<double> gains = {4, 3, 1, -1, -2, 0, 1, 3, 4, 4};
    for (int i = 0; i < 10; ++i) preferences.bands[i].gain = gains.at(i);
    return preferences;
}

} // namespace

class EqualizerChainTest : public QObject
{
    Q_OBJECT

private slots:
    void graphicPresetMatchesWebBiquadResponseWithinPointOneDb()
    {
        const MusicAudioPreferences preferences = rockPreferences();
        const FilterGraph graph = EqualizerChain::build(preferences, std::nullopt, 48000);
        QVERIFY(graph.hasEqualizer);
        QVERIFY(!graph.hasLimiter);
        QVERIFY(graph.lavfi.contains(u"biquad="_s));
        const QList<ParsedBiquad> parsed = parseLavfiBiquads(graph.lavfi);
        QCOMPARE(parsed.size(), 10);

        const QList<double> frequencies = EqualizerChain::bandFrequencies();
        const QList<double> preset = {4, 3, 1, -1, -2, 0, 1, 3, 4, 4};
        QList<WebFilter> webFilters;
        for (int i = 0; i < frequencies.size(); ++i) {
            WebFilter filter;
            filter.type = i == 0 ? WebFilter::Type::LowShelf
                                 : (i == 9 ? WebFilter::Type::HighShelf : WebFilter::Type::Peaking);
            filter.frequency = frequencies.at(i);
            filter.gain = preset.at(i);
            filter.q = 0.7;
            webFilters.append(filter);
        }

        for (const double frequency : {20.0, 31.5, 63.0, 100.0, 125.0, 250.0, 500.0, 1000.0,
                                       2000.0, 4000.0, 8000.0, 12000.0, 16000.0, 19000.0}) {
            const double expected = webResponseDb(webFilters, frequency, 48000, 0);
            const double actual = parsedResponseDb(parsed, frequency, 48000);
            QVERIFY2(std::abs(actual - expected) <= 0.1,
                     qPrintable(u"%1 Hz: lavfi %2 dB, web %3 dB"_s.arg(frequency).arg(actual).arg(expected)));
            const double direct = EqualizerChain::responseDb(EqualizerChain::activeFilters(preferences),
                                                              frequency, 48000);
            QVERIFY2(std::abs(direct - expected) <= 0.1,
                     qPrintable(u"%1 Hz: evaluator %2 dB, web %3 dB"_s.arg(frequency).arg(direct).arg(expected)));
        }
    }

    void parametricFiltersMatchWebBiquadsWithinPointOneDb()
    {
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = true;
        preferences.eqMode = u"parametric"_s;
        preferences.preampDb = -3;
        preferences.filters = {
            EqualizerFilter{true, u"lowshelf"_s, 1234, 6, 0.3},
            EqualizerFilter{true, u"peaking"_s, 1234, 6, 1.4},
            EqualizerFilter{false, u"peaking"_s, 500, 12, 1.0},
            EqualizerFilter{true, u"highshelf"_s, 6700, -4, 0.8},
        };
        const FilterGraph graph = EqualizerChain::build(preferences, std::nullopt, 44100);
        QList<WebFilter> webFilters;
        for (const EqualizerFilter &filter : preferences.filters) {
            if (!filter.enabled) continue;
            WebFilter web;
            web.type = filter.type == u"lowshelf"_s ? WebFilter::Type::LowShelf
                : (filter.type == u"highshelf"_s ? WebFilter::Type::HighShelf : WebFilter::Type::Peaking);
            web.frequency = filter.frequency;
            web.gain = filter.gain;
            web.q = filter.q;
            webFilters.append(web);
        }
        QCOMPARE(parseLavfiBiquads(graph.lavfi).size(), 3);
        for (const double frequency : {20.0, 100.0, 600.0, 1234.0, 3000.0, 10000.0, 18000.0}) {
            const double expected = webResponseDb(webFilters, frequency, 44100, -3);
            const double actual = EqualizerChain::responseDb(EqualizerChain::activeFilters(preferences),
                                                              frequency, 44100, preferences.preampDb);
            QVERIFY2(std::abs(actual - expected) <= 0.1,
                     qPrintable(u"%1 Hz: %2 vs %3"_s.arg(frequency).arg(actual).arg(expected)));
        }
    }

    void normalizationGainIsTargetMinusMeasuredAndLimitedBelowFullScale()
    {
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = false;
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;

        LoudnessMeasurement measurement;
        measurement.valid = true;
        measurement.integratedLufs = -8.0;
        measurement.samplePeakDbfs = -1.0;
        measurement.truePeakDbtp = -0.8;
        measurement.sampleRate = 48000;
        measurement.channels = 2;
        QCOMPARE(EqualizerChain::normalizationGainDb(preferences, measurement), -6.0);

        const FilterGraph graph = EqualizerChain::build(preferences, measurement, 48000);
        QCOMPARE(graph.normalizationGainDb, -6.0);
        QCOMPARE(graph.totalGainDb, -6.0);
        QVERIFY(graph.lavfi.contains(u"volume="_s));
        QVERIFY(graph.lavfi.contains(u"alimiter="_s));
        QVERIFY(graph.lavfi.contains(u"limit=0.891251"_s));
        QVERIFY(graph.hasLimiter);
        QVERIFY(EqualizerChain::kLimiterLimit < 1.0);

        // Unmeasured tracks stay at 0 dB; silence and measurement failures do too.
        QCOMPARE(EqualizerChain::normalizationGainDb(preferences, std::nullopt), 0.0);
        LoudnessMeasurement unmeasured;
        unmeasured.valid = false;
        unmeasured.integratedLufs = -8;
        QCOMPARE(EqualizerChain::normalizationGainDb(preferences, unmeasured), 0.0);
        LoudnessMeasurement silence = measurement;
        silence.integratedLufs = -150;
        QCOMPARE(EqualizerChain::normalizationGainDb(preferences, silence), 0.0);
    }

    void parsesPreferencesAndChainOrder()
    {
        const QJsonObject payload{
            {u"schemaVersion"_s, 1},
            {u"eqMode"_s, u"parametric"_s},
            {u"preampDb"_s, -2.5},
            {u"filters"_s, QJsonArray{QJsonObject{
                {u"enabled"_s, true}, {u"type"_s, u"lowshelf"_s},
                {u"frequency"_s, 73}, {u"gain"_s, 3}, {u"q"_s, 0.7}}}},
            {u"enabled"_s, true},
            {u"bands"_s, QJsonArray{QJsonObject{{u"gain"_s, 1}, {u"q"_s, 0.7}}}},
            {u"preset"_s, u"FLAT"_s},
            {u"compressionEnabled"_s, true},
            {u"compressorThreshold"_s, -24},
            {u"compressorRatio"_s, 3},
            {u"compressorKnee"_s, 30},
            {u"compressorAttack"_s, 3},
            {u"compressorRelease"_s, 250},
            {u"masterGain"_s, 1.5},
            {u"normalizationEnabled"_s, true},
            {u"targetLufs"_s, -16},
            {u"stereoEnabled"_s, true},
            {u"stereoWidth"_s, 1.2},
            {u"stereoMode"_s, u"normal"_s},
            {u"crossfeedEnabled"_s, false},
            {u"crossfeedPreset"_s, u"light"_s},
            {u"loudnessContourEnabled"_s, false},
            {u"chainOrder"_s, QJsonArray{u"masterGain"_s, u"eq"_s, u"compressor"_s,
                                          u"stereo"_s, u"crossfeed"_s, u"loudness"_s}},
        };
        const MusicAudioPreferences preferences = MusicAudioPreferences::fromPayload(payload);
        QCOMPARE(preferences.eqMode, u"parametric"_s);
        QCOMPARE(preferences.preampDb, -2.5);
        QCOMPARE(preferences.filters.size(), 1);
        QCOMPARE(preferences.filters.first().type, u"lowshelf"_s);
        QCOMPARE(preferences.masterGain, 1.5);
        QCOMPARE(preferences.targetLufs, -16.0);
        QCOMPARE(preferences.bands.size(), 10);
        QVERIFY(preferences.compressionEnabled);
        QVERIFY(preferences.stereoEnabled);
        QVERIFY(preferences.crossfeedPreset == u"light"_s);
        QCOMPARE(preferences.chainOrder,
                 QStringList({u"masterGain"_s, u"eq"_s, u"compressor"_s,
                              u"stereo"_s, u"crossfeed"_s, u"loudness"_s}));
        QVERIFY(preferences.unavailableSettings().isEmpty());
        const QJsonArray serializedChain = preferences.toPayload().value(u"chainOrder"_s).toArray();
        QCOMPARE(serializedChain.size(), 6);
        QCOMPARE(serializedChain.at(0).toString(), u"masterGain"_s);
        QCOMPARE(serializedChain.at(5).toString(), u"loudness"_s);

        QJsonObject invalid = payload;
        invalid.insert(u"chainOrder"_s, QJsonArray{u"eq"_s, u"eq"_s, u"stereo"_s,
                                                   u"crossfeed"_s, u"loudness"_s, u"masterGain"_s});
        QCOMPARE(MusicAudioPreferences::fromPayload(invalid).chainOrder,
                 MusicAudioPreferences::defaultChainOrder());

        const PlayerPreferences player = PlayerPreferences::fromPayload(QJsonObject{
            {u"crossfadeEnabled"_s, true},
            {u"crossfadeDuration"_s, 5},
            {u"volume"_s, 0.75},
            {u"muted"_s, false},
        });
        QVERIFY(player.crossfadeEnabled);
        QCOMPARE(player.crossfadeDuration, 5.0);
    }

    void customProcessingStagesFollowChainOrder()
    {
        MusicAudioPreferences preferences = MusicAudioPreferences::defaults();
        preferences.eqEnabled = true;
        preferences.preampDb = 2.0;
        preferences.compressionEnabled = true;
        preferences.compressorThreshold = -24;
        preferences.compressorRatio = 3;
        preferences.compressorKnee = 30;
        preferences.compressorAttack = 3;
        preferences.compressorRelease = 250;
        preferences.stereoEnabled = true;
        preferences.stereoWidth = 0.5;
        preferences.stereoMode = u"normal"_s;
        preferences.crossfeedEnabled = true;
        preferences.crossfeedPreset = u"heavy"_s;
        preferences.loudnessContourEnabled = true;
        preferences.masterGain = 3.0;
        preferences.normalizationEnabled = true;
        preferences.targetLufs = -14;
        preferences.chainOrder = {u"stereo"_s, u"masterGain"_s, u"eq"_s, u"crossfeed"_s,
                                  u"compressor"_s, u"loudness"_s};

        LoudnessMeasurement measurement;
        measurement.valid = true;
        measurement.integratedLufs = -8.0;
        measurement.sampleRate = 48000;
        measurement.channels = 2;
        const FilterGraph graph = EqualizerChain::build(preferences, measurement, 48000, 20.0);
        QVERIFY(graph.hasEqualizer);
        QVERIFY(graph.hasCompressor);
        QVERIFY(graph.hasStereo);
        QVERIFY(graph.hasCrossfeed);
        QVERIFY(graph.hasLoudnessContour);
        QVERIFY(graph.hasMasterGain);
        QVERIFY(graph.hasLimiter);
        QCOMPARE(graph.stages.join(QLatin1Char(',')), graph.lavfi);
        const QStringList &parts = graph.stages;
        const auto indexOf = [&parts](const QString &prefix) {
            for (qsizetype i = 0; i < parts.size(); ++i) {
                if (parts.at(i).startsWith(prefix)) return i;
            }
            return qsizetype(-1);
        };
        const qsizetype preamp = indexOf(u"volume="_s);
        const qsizetype stereo = indexOf(u"aformat=channel_layouts=stereo"_s);
        const qsizetype stereoMatrix = indexOf(u"pan=stereo|c0=0.75*c0+0.25*c1|c1=0.75*c1+0.25*c0"_s);
        const qsizetype master = indexOf(u"volume=volume=1.41253754462"_s);
        const qsizetype eq = indexOf(u"biquad="_s);
        const qsizetype crossfeed = indexOf(u"pan=stereo|c0=1*c0+0.7*c1|c1=1*c1+0.7*c0"_s);
        const qsizetype compressor = indexOf(u"acompressor=threshold="_s);
        const qsizetype loudness = indexOf(u"volume=volume=1.3"_s);
        const qsizetype normalization = indexOf(u"volume=volume=0.501187233627"_s);
        const qsizetype limiter = indexOf(u"alimiter=limit="_s);
        QVERIFY(preamp >= 0);
        QVERIFY(stereo > preamp);
        QVERIFY(stereoMatrix > stereo);
        QVERIFY(master > stereoMatrix);
        QVERIFY(eq > master);
        QVERIFY(crossfeed > eq);
        QVERIFY(compressor > crossfeed);
        QVERIFY(loudness > compressor);
        QVERIFY(normalization > loudness);
        QVERIFY(limiter > normalization);
        QCOMPARE(parts.count(u"aformat=channel_layouts=stereo"_s), 1);
        QVERIFY(parts.at(compressor).contains(u"ratio=3"_s));
        QVERIFY(parts.at(compressor).contains(u"attack=3"_s));
        QVERIFY(parts.at(compressor).contains(u"release=250"_s));
        QVERIFY(std::abs(graph.loudnessGainDb - 20.0 * std::log10(1.3)) < 1e-9);
        QVERIFY(std::abs(graph.totalGainDb - (2.0 + 3.0 - 6.0 + graph.loudnessGainDb)) < 1e-6);
    }

    void settingsOfTheSameStagesBecomeCommands()
    {
        MusicAudioPreferences preferences = rockPreferences();
        preferences.compressionEnabled = true;
        const QStringList before = EqualizerChain::build(preferences, std::nullopt, 48000).stages;
        QCOMPARE(EqualizerChain::commandsBetween(before, before), QList<FilterCommand>());

        preferences.preampDb = -6;
        preferences.compressorRatio = 8;
        const auto commands = EqualizerChain::commandsBetween(before, EqualizerChain::build(preferences, std::nullopt, 48000).stages);
        // The preamp is stage 0, the ten bands follow, and the compressor is stage 11.
        const QList<FilterCommand> expected{{u"volume"_s, u"0.501187233627"_s, u"Parsed_volume_0"_s},
                                            {u"ratio"_s, u"8"_s, u"Parsed_acompressor_11"_s}};
        QCOMPARE(commands, expected);

        // Another order, a stage more and a channel matrix need a new graph.
        const auto needsRebuild = [&before](const MusicAudioPreferences &changed) {
            return !EqualizerChain::commandsBetween(before, EqualizerChain::build(changed, std::nullopt, 48000).stages);
        };
        MusicAudioPreferences reordered = preferences;
        reordered.chainOrder.move(1, 0);
        QVERIFY(needsRebuild(reordered));
        MusicAudioPreferences louder = preferences;
        louder.masterGain = 3;
        QVERIFY(needsRebuild(louder));
        MusicAudioPreferences wide = preferences;
        wide.stereoEnabled = true;
        const QStringList narrow = EqualizerChain::build(wide, std::nullopt, 48000).stages;
        wide.stereoWidth = 2;
        QVERIFY(!EqualizerChain::commandsBetween(narrow, EqualizerChain::build(wide, std::nullopt, 48000).stages));
    }

    void mpvFilterStringCarriesLabelAndGraph()
    {
        MusicAudioPreferences preferences = rockPreferences();
        const FilterGraph graph = EqualizerChain::build(preferences, std::nullopt, 48000);
        QCOMPARE(graph.mpvAudioFilter, u"@baander:lavfi=[%1]"_s.arg(graph.lavfi));
        QVERIFY(graph.lavfi.startsWith(u"volume="_s));
    }
};

QTEST_GUILESS_MAIN(EqualizerChainTest)
#include "tst_equalizer_chain.moc"
