#include "playback/music_preferences.h"

#include "core/bridge/convert.h"

#include <QJsonArray>
#include <QJsonValue>

namespace baander::playback {

MusicAudioPreferences MusicAudioPreferences::defaults()
{
    return fromPayload({});
}

MusicAudioPreferences MusicAudioPreferences::fromPayload(const QJsonObject &payload)
{
    // The core's payload has every field, each within its range.
    const QJsonObject complete = core::objectToQt(client::AudioPreferences::fromPayload(core::jsonToCore(payload)).toPayload());
    MusicAudioPreferences preferences;
    for (const QJsonValue &value : complete.value(QStringLiteral("filters")).toArray()) {
        const QJsonObject filter = value.toObject();
        preferences.filters.append({.enabled = filter.value(QStringLiteral("enabled")).toBool(),
                                    .type = filter.value(QStringLiteral("type")).toString(),
                                    .frequency = filter.value(QStringLiteral("frequency")).toDouble(),
                                    .gain = filter.value(QStringLiteral("gain")).toDouble(),
                                    .q = filter.value(QStringLiteral("q")).toDouble()});
    }
    for (const QJsonValue &value : complete.value(QStringLiteral("bands")).toArray()) {
        const QJsonObject band = value.toObject();
        preferences.bands.append({.gain = band.value(QStringLiteral("gain")).toDouble(), .q = band.value(QStringLiteral("q")).toDouble()});
    }
    preferences.eqEnabled = complete.value(QStringLiteral("enabled")).toBool();
    preferences.eqMode = complete.value(QStringLiteral("eqMode")).toString();
    preferences.preampDb = complete.value(QStringLiteral("preampDb")).toDouble();
    preferences.preset = complete.value(QStringLiteral("preset")).toString();
    preferences.visualizerMode = complete.value(QStringLiteral("visualizerMode")).toString();
    preferences.compressionEnabled = complete.value(QStringLiteral("compressionEnabled")).toBool();
    preferences.compressorThreshold = complete.value(QStringLiteral("compressorThreshold")).toDouble();
    preferences.compressorRatio = complete.value(QStringLiteral("compressorRatio")).toDouble();
    preferences.compressorKnee = complete.value(QStringLiteral("compressorKnee")).toDouble();
    preferences.compressorAttack = complete.value(QStringLiteral("compressorAttack")).toDouble();
    preferences.compressorRelease = complete.value(QStringLiteral("compressorRelease")).toDouble();
    preferences.masterGain = complete.value(QStringLiteral("masterGain")).toDouble();
    preferences.normalizationEnabled = complete.value(QStringLiteral("normalizationEnabled")).toBool();
    preferences.targetLufs = complete.value(QStringLiteral("targetLufs")).toDouble();
    preferences.stereoEnabled = complete.value(QStringLiteral("stereoEnabled")).toBool();
    preferences.stereoWidth = complete.value(QStringLiteral("stereoWidth")).toDouble();
    preferences.stereoMode = complete.value(QStringLiteral("stereoMode")).toString();
    preferences.crossfeedEnabled = complete.value(QStringLiteral("crossfeedEnabled")).toBool();
    preferences.crossfeedPreset = complete.value(QStringLiteral("crossfeedPreset")).toString();
    preferences.loudnessContourEnabled = complete.value(QStringLiteral("loudnessContourEnabled")).toBool();
    preferences.chainOrder = complete.value(QStringLiteral("chainOrder")).toVariant().toStringList();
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
        {QStringLiteral("visualizerMode"), visualizerMode},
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

client::AudioPreferences MusicAudioPreferences::toCore() const
{
    return client::AudioPreferences::fromPayload(core::jsonToCore(toPayload()));
}

QStringList MusicAudioPreferences::unavailableSettings() const
{
    // Every processing stage has a lavfi implementation in MusicEngine.
    return {};
}

PlayerPreferences PlayerPreferences::defaults()
{
    return {};
}

PlayerPreferences PlayerPreferences::fromPayload(const QJsonObject &payload)
{
    const auto preferences = client::PlayerPreferences::fromPayload(core::jsonToCore(payload));
    return {.crossfadeEnabled = preferences.crossfadeEnabled,
            .crossfadeDuration = preferences.crossfadeDuration,
            .volume = preferences.volume,
            .muted = preferences.muted,
            .replayGainEnabled = preferences.replayGainEnabled,
            .repeat = core::toQt(client::repeatModeName(preferences.repeat)),
            .shuffle = preferences.shuffle};
}

QJsonObject PlayerPreferences::toPayload() const
{
    return core::objectToQt(client::PlayerPreferences{.crossfadeEnabled = crossfadeEnabled,
                                                      .crossfadeDuration = crossfadeDuration,
                                                      .volume = volume,
                                                      .muted = muted,
                                                      .replayGainEnabled = replayGainEnabled,
                                                      .repeat = client::repeatModeFromName(core::toCore(repeat)),
                                                      .shuffle = shuffle}
                                .toPayload());
}

} // namespace baander::playback
