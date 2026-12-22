#include "playback/music_preferences.h"

#include <QJsonArray>
#include <QJsonValue>

#include <algorithm>
#include <cmath>

namespace baander::playback {

namespace {

QList<EqualizerBand> flatBands()
{
    QList<EqualizerBand> bands;
    for (int i = 0; i < 10; ++i) bands.append(EqualizerBand{});
    return bands;
}

bool boolValue(const QJsonValue &value, bool fallback)
{
    return value.isBool() ? value.toBool() : fallback;
}

double numberValue(const QJsonValue &value, double fallback)
{
    if (!value.isDouble()) return fallback;
    const double number = value.toDouble();
    return std::isfinite(number) ? number : fallback;
}

QString choiceValue(const QJsonValue &value, const QStringList &choices, const QString &fallback)
{
    if (!value.isString()) return fallback;
    const QString text = value.toString();
    return choices.contains(text) ? text : fallback;
}

} // namespace

MusicAudioPreferences MusicAudioPreferences::defaults()
{
    MusicAudioPreferences preferences;
    preferences.bands = flatBands();
    return preferences;
}

MusicAudioPreferences MusicAudioPreferences::fromPayload(const QJsonObject &payload)
{
    MusicAudioPreferences preferences = defaults();
    const bool versioned = payload.contains(QStringLiteral("schemaVersion"));
    preferences.eqEnabled = boolValue(payload.value(QStringLiteral("enabled")), preferences.eqEnabled);
    preferences.eqMode = versioned
        ? choiceValue(payload.value(QStringLiteral("eqMode")),
                      {QStringLiteral("graphic"), QStringLiteral("parametric")}, preferences.eqMode)
        : QStringLiteral("graphic");
    preferences.preampDb = versioned ? numberValue(payload.value(QStringLiteral("preampDb")), 0.0) : 0.0;
    preferences.preset = payload.value(QStringLiteral("preset")).toString(preferences.preset);

    if (versioned) {
        const QJsonArray filters = payload.value(QStringLiteral("filters")).toArray();
        QList<EqualizerFilter> parsed;
        for (const QJsonValue &entry : filters) {
            if (!entry.isObject() || parsed.size() >= 15) continue;
            const QJsonObject object = entry.toObject();
            EqualizerFilter filter;
            filter.enabled = boolValue(object.value(QStringLiteral("enabled")), true);
            filter.type = choiceValue(object.value(QStringLiteral("type")),
                                      {QStringLiteral("peaking"), QStringLiteral("lowshelf"),
                                       QStringLiteral("highshelf")},
                                      QStringLiteral("peaking"));
            filter.frequency = numberValue(object.value(QStringLiteral("frequency")), 1000.0);
            filter.gain = numberValue(object.value(QStringLiteral("gain")), 0.0);
            filter.q = numberValue(object.value(QStringLiteral("q")), 0.7);
            parsed.append(filter);
        }
        preferences.filters = parsed;
    }

    const QJsonArray bands = payload.value(QStringLiteral("bands")).toArray();
    QList<EqualizerBand> parsedBands;
    for (const QJsonValue &entry : bands) {
        if (parsedBands.size() >= 10) break;
        EqualizerBand band;
        if (entry.isObject()) {
            const QJsonObject object = entry.toObject();
            band.gain = numberValue(object.value(QStringLiteral("gain")), 0.0);
            band.q = numberValue(object.value(QStringLiteral("q")), 0.7);
        } else if (entry.isDouble()) {
            band.gain = numberValue(entry, 0.0);
        }
        parsedBands.append(band);
    }
    if (parsedBands.size() == 10) {
        preferences.bands = parsedBands;
    }

    preferences.compressionEnabled = boolValue(payload.value(QStringLiteral("compressionEnabled")),
                                               preferences.compressionEnabled);
    preferences.compressorThreshold = numberValue(payload.value(QStringLiteral("compressorThreshold")),
                                                  preferences.compressorThreshold);
    preferences.compressorRatio = numberValue(payload.value(QStringLiteral("compressorRatio")),
                                              preferences.compressorRatio);
    preferences.compressorKnee = numberValue(payload.value(QStringLiteral("compressorKnee")),
                                             preferences.compressorKnee);
    preferences.compressorAttack = numberValue(payload.value(QStringLiteral("compressorAttack")),
                                               preferences.compressorAttack);
    preferences.compressorRelease = numberValue(payload.value(QStringLiteral("compressorRelease")),
                                                preferences.compressorRelease);
    preferences.masterGain = numberValue(payload.value(QStringLiteral("masterGain")), preferences.masterGain);
    preferences.normalizationEnabled = boolValue(payload.value(QStringLiteral("normalizationEnabled")),
                                                 preferences.normalizationEnabled);
    preferences.targetLufs = numberValue(payload.value(QStringLiteral("targetLufs")), preferences.targetLufs);
    preferences.stereoEnabled = boolValue(payload.value(QStringLiteral("stereoEnabled")),
                                          preferences.stereoEnabled);
    preferences.stereoWidth = numberValue(payload.value(QStringLiteral("stereoWidth")), preferences.stereoWidth);
    preferences.stereoMode = choiceValue(payload.value(QStringLiteral("stereoMode")),
                                         {QStringLiteral("normal"), QStringLiteral("mid"), QStringLiteral("side")},
                                         preferences.stereoMode);
    preferences.crossfeedEnabled = boolValue(payload.value(QStringLiteral("crossfeedEnabled")),
                                             preferences.crossfeedEnabled);
    preferences.crossfeedPreset = choiceValue(payload.value(QStringLiteral("crossfeedPreset")),
                                              {QStringLiteral("light"), QStringLiteral("normal"), QStringLiteral("heavy")},
                                              preferences.crossfeedPreset);
    preferences.loudnessContourEnabled = boolValue(payload.value(QStringLiteral("loudnessContourEnabled")),
                                                   preferences.loudnessContourEnabled);
    const QJsonArray chain = payload.value(QStringLiteral("chainOrder")).toArray();
    const QStringList order = MusicAudioPreferences::defaultChainOrder();
    if (chain.size() == order.size()) {
        QStringList parsed;
        bool valid = true;
        for (const QJsonValue &entry : chain) {
            if (!entry.isString()) {
                valid = false;
                break;
            }
            const QString module = entry.toString();
            if (!order.contains(module) || parsed.contains(module)) {
                valid = false;
                break;
            }
            parsed.append(module);
        }
        if (valid) preferences.chainOrder = parsed;
    }
    return preferences;
}

QJsonObject MusicAudioPreferences::toPayload() const
{
    QJsonArray filterArray;
    for (const EqualizerFilter &filter : filters) {
        filterArray.append(QJsonObject{
            {QStringLiteral("enabled"), filter.enabled},
            {QStringLiteral("type"), filter.type},
            {QStringLiteral("frequency"), filter.frequency},
            {QStringLiteral("gain"), filter.gain},
            {QStringLiteral("q"), filter.q},
        });
    }
    QJsonArray bandArray;
    for (const EqualizerBand &band : bands) {
        bandArray.append(QJsonObject{
            {QStringLiteral("gain"), band.gain},
            {QStringLiteral("q"), band.q},
        });
    }
    QJsonArray chainOrderArray;
    for (const QString &module : chainOrder) chainOrderArray.append(module);
    return QJsonObject{
        {QStringLiteral("schemaVersion"), 1},
        {QStringLiteral("eqMode"), eqMode},
        {QStringLiteral("preampDb"), preampDb},
        {QStringLiteral("filters"), filterArray},
        {QStringLiteral("enabled"), eqEnabled},
        {QStringLiteral("bands"), bandArray},
        {QStringLiteral("preset"), preset},
        {QStringLiteral("compressionEnabled"), compressionEnabled},
        {QStringLiteral("compressorThreshold"), compressorThreshold},
        {QStringLiteral("compressorRatio"), compressorRatio},
        {QStringLiteral("compressorKnee"), compressorKnee},
        {QStringLiteral("compressorAttack"), compressorAttack},
        {QStringLiteral("compressorRelease"), compressorRelease},
        {QStringLiteral("masterGain"), masterGain},
        {QStringLiteral("normalizationEnabled"), normalizationEnabled},
        {QStringLiteral("targetLufs"), targetLufs},
        {QStringLiteral("stereoEnabled"), stereoEnabled},
        {QStringLiteral("stereoWidth"), stereoWidth},
        {QStringLiteral("stereoMode"), stereoMode},
        {QStringLiteral("crossfeedEnabled"), crossfeedEnabled},
        {QStringLiteral("crossfeedPreset"), crossfeedPreset},
        {QStringLiteral("loudnessContourEnabled"), loudnessContourEnabled},
        {QStringLiteral("chainOrder"), chainOrderArray},
    };
}

QStringList MusicAudioPreferences::unavailableSettings() const
{
    // Every processing stage has a lavfi implementation in MusicEngine.
    return {};
}

PlayerPreferences PlayerPreferences::defaults()
{
    return PlayerPreferences{};
}

PlayerPreferences PlayerPreferences::fromPayload(const QJsonObject &payload)
{
    PlayerPreferences preferences = defaults();
    preferences.crossfadeEnabled = boolValue(payload.value(QStringLiteral("crossfadeEnabled")),
                                             preferences.crossfadeEnabled);
    preferences.crossfadeDuration = std::clamp(numberValue(payload.value(QStringLiteral("crossfadeDuration")),
                                                           preferences.crossfadeDuration), 0.0, 12.0);
    preferences.volume = std::clamp(numberValue(payload.value(QStringLiteral("volume")), preferences.volume),
                                    0.0, 1.0);
    preferences.muted = boolValue(payload.value(QStringLiteral("muted")), preferences.muted);
    preferences.replayGainEnabled = boolValue(payload.value(QStringLiteral("replayGainEnabled")),
                                               preferences.replayGainEnabled);
    preferences.repeat = choiceValue(payload.value(QStringLiteral("repeat")),
                                     {QStringLiteral("off"), QStringLiteral("all"), QStringLiteral("one")},
                                     preferences.repeat);
    preferences.shuffle = boolValue(payload.value(QStringLiteral("shuffle")), preferences.shuffle);
    return preferences;
}

QJsonObject PlayerPreferences::toPayload() const
{
    return {
        {QStringLiteral("shuffle"), shuffle},
        {QStringLiteral("repeat"), repeat},
        {QStringLiteral("volume"), volume},
        {QStringLiteral("muted"), muted},
        {QStringLiteral("crossfadeEnabled"), crossfadeEnabled},
        {QStringLiteral("crossfadeDuration"), crossfadeDuration},
    };
}

} // namespace baander::playback
