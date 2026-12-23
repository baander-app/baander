#pragma once

#include "baander/client/media/music_preferences.h"

#include <QJsonObject>
#include <QList>
#include <QString>
#include <QStringList>

namespace baander::playback {

struct EqualizerBand
{
    double gain = 0;
    double q = 0.7;

    bool operator==(const EqualizerBand &other) const = default;
};

struct EqualizerFilter
{
    bool enabled = true;
    QString type = QStringLiteral("peaking");
    double frequency = 1000;
    double gain = 0;
    double q = 0.7;

    bool operator==(const EqualizerFilter &other) const = default;
};

/** The client core's AudioPreferences in Qt's types, with the names the server uses. */
struct MusicAudioPreferences
{
    static QStringList defaultChainOrder()
    {
        return {QStringLiteral("eq"), QStringLiteral("compressor"), QStringLiteral("stereo"),
                QStringLiteral("crossfeed"), QStringLiteral("loudness"), QStringLiteral("masterGain")};
    }

    bool eqEnabled = true;
    QString eqMode = QStringLiteral("graphic");
    double preampDb = 0;
    QList<EqualizerBand> bands;
    QList<EqualizerFilter> filters;
    bool compressionEnabled = false;
    double compressorThreshold = -24;
    double compressorRatio = 3;
    double compressorKnee = 30;
    double compressorAttack = 3;
    double compressorRelease = 250;
    double masterGain = 0;
    bool normalizationEnabled = false;
    double targetLufs = -14;
    bool stereoEnabled = false;
    double stereoWidth = 1;
    QString stereoMode = QStringLiteral("normal");
    bool crossfeedEnabled = false;
    QString crossfeedPreset = QStringLiteral("normal");
    bool loudnessContourEnabled = false;
    QStringList chainOrder = defaultChainOrder();
    QString preset = QStringLiteral("FLAT");
    QString visualizerMode = QStringLiteral("spectrum");

    static MusicAudioPreferences defaults();
    static MusicAudioPreferences fromPayload(const QJsonObject &payload);
    QJsonObject toPayload() const;
    client::AudioPreferences toCore() const;

    bool operator==(const MusicAudioPreferences &other) const = default;
};

/** The client core's PlayerPreferences in Qt's types. */
struct PlayerPreferences
{
    bool crossfadeEnabled = false;
    double crossfadeDuration = 5.0;
    double volume = 1.0;
    bool muted = false;
    bool replayGainEnabled = false;
    QString repeat = QStringLiteral("off");
    bool shuffle = false;

    static PlayerPreferences defaults();
    static PlayerPreferences fromPayload(const QJsonObject &payload);
    static PlayerPreferences fromCore(const client::PlayerPreferences &preferences);
    client::PlayerPreferences toCore() const;
    /** The fields this client changes; the server's payload has more. */
    QJsonObject toPayload() const;

    bool operator==(const PlayerPreferences &other) const = default;
};

} // namespace baander::playback
