#pragma once

#include "baander/client/base/json.h"
#include "baander/client/media/queue_navigation.h"

#include <array>
#include <cstddef>
#include <string>
#include <vector>

namespace baander::client {

enum class EqualizerMode { Graphic, Parametric };
enum class FilterShape { Peaking, LowShelf, HighShelf };
enum class StereoMode { Normal, Mid, Side };
enum class CrossfeedLevel { Light, Normal, Heavy };
/** The steps of the processing that a listener can put in another order. */
enum class SoundStep { Equalizer, Compressor, Stereo, Crossfeed, LoudnessContour, MasterGain };

/** One band of the graphic equalizer. */
struct EqualizerBand
{
    double gain = 0;
    double q = 0.7;

    friend bool operator==(const EqualizerBand &, const EqualizerBand &) = default;
};

/** One filter of the parametric equalizer. */
struct EqualizerFilter
{
    bool enabled = true;
    FilterShape shape = FilterShape::Peaking;
    double frequency = 1000;
    double gain = 0;
    double q = 0.7;

    friend bool operator==(const EqualizerFilter &, const EqualizerFilter &) = default;
};

/**
 * The member's audio settings, the payload of `/api/user/audio-preferences/`. Gains and levels are
 * in decibels, times in milliseconds.
 */
struct AudioPreferences
{
    /** Of the parametric equalizer. */
    static constexpr std::size_t kMostFilters = 15;

    bool equalizerEnabled = true;
    EqualizerMode equalizerMode = EqualizerMode::Graphic;
    double preampDb = 0;
    std::array<EqualizerBand, 10> bands;
    std::vector<EqualizerFilter> filters;
    std::string preset = "FLAT";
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
    StereoMode stereoMode = StereoMode::Normal;
    bool crossfeedEnabled = false;
    CrossfeedLevel crossfeedLevel = CrossfeedLevel::Normal;
    bool loudnessContourEnabled = false;
    std::array<SoundStep, 6> order{SoundStep::Equalizer, SoundStep::Compressor, SoundStep::Stereo,
                                   SoundStep::Crossfeed, SoundStep::LoudnessContour, SoundStep::MasterGain};
    /** What a screen draws to the sound. The server wants it in every save, so it is kept as it came. */
    std::string visualizerMode = "spectrum";

    /**
     * A number outside the range the server accepts is clamped to it, and a missing or unknown value
     * is the default. A payload without `schemaVersion` is from before the parametric equalizer.
     */
    static AudioPreferences fromPayload(const Json &payload);
    /** The same, with the base's value for a missing or unknown one. */
    static AudioPreferences fromPayload(const Json &payload, AudioPreferences base);
    /** Every field, as the server wants it. */
    Json toPayload() const;

    friend bool operator==(const AudioPreferences &, const AudioPreferences &) = default;
};

/** The settings of `/api/user/player-preferences/` that music uses. */
struct PlayerPreferences
{
    bool crossfadeEnabled = false;
    /** In seconds. */
    double crossfadeDuration = 5;
    double volume = 1;
    bool muted = false;
    bool replayGainEnabled = false;
    RepeatMode repeat = RepeatMode::Off;
    bool shuffle = false;

    static PlayerPreferences fromPayload(const Json &payload);
    /** The fields a player changes; the server's payload has more. */
    Json toPayload() const;

    friend bool operator==(const PlayerPreferences &, const PlayerPreferences &) = default;
};

} // namespace baander::client
