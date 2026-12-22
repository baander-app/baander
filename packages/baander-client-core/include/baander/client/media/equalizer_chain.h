#pragma once

#include "baander/client/media/loudness.h"
#include "baander/client/media/music_preferences.h"

#include <optional>
#include <variant>
#include <vector>

namespace baander::client {

/** Multiplies every sample. */
struct Gain
{
    double factor = 1;

    friend bool operator==(const Gain &, const Gain &) = default;
};

/** A second-order filter with a0 = 1, in the formulas of the Audio EQ Cookbook (RBJ). */
struct Biquad
{
    double b0 = 1;
    double b1 = 0;
    double b2 = 0;
    double a1 = 0;
    double a2 = 0;

    friend bool operator==(const Biquad &, const Biquad &) = default;
};

/** Measures the RMS level of the average of the channels; decibels and milliseconds. */
struct Compressor
{
    double threshold = 0;
    double ratio = 1;
    double knee = 0;
    double attack = 0;
    double release = 0;

    friend bool operator==(const Compressor &, const Compressor &) = default;
};

/** Makes each stereo channel from `direct` times itself and `cross` times the other one. */
struct ChannelMatrix
{
    double direct = 1;
    double cross = 0;

    friend bool operator==(const ChannelMatrix &, const ChannelMatrix &) = default;
};

/** Holds every sample at or below the limit, full scale being 1. */
struct Limiter
{
    double limit = 1;

    friend bool operator==(const Limiter &, const Limiter &) = default;
};

using SoundStage = std::variant<Gain, Biquad, Compressor, ChannelMatrix, Limiter>;

/** The coefficients at a sample rate; 48 kHz for a rate that is no positive number. */
Biquad biquad(const EqualizerFilter &filter, double sampleRate);

/** What the preamp and the equalizer do to a frequency, in decibels; 0 while the equalizer is off. */
double equalizerResponseDb(const AudioPreferences &preferences, double frequency, double sampleRate);

/** The gain that brings a track to the target loudness, from -20 to +6.02 dB; 0 for a track without a loudness and for silence. */
double normalizationGainDb(const AudioPreferences &preferences, const std::optional<Loudness> &loudness);

/**
 * The processing of a track in the member's order: preamp, the reorderable steps, and the loudness
 * normalisation with its limiter. A step that is off has no stage. The volume in percent decides the
 * boost of the loudness contour. With every step off one neutral gain is left.
 */
std::vector<SoundStage> soundStages(const AudioPreferences &preferences, const std::optional<Loudness> &loudness,
                                    double sampleRate, double volumePercent);

} // namespace baander::client
