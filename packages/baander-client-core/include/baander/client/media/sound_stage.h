#pragma once

#include <variant>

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

/**
 * Measures the RMS level of the average of the channels; decibels and milliseconds. CompressorCurve is what it does to
 * a level.
 */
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

/** One step of the processing between a decoder and the output. */
using SoundStage = std::variant<Gain, Biquad, Compressor, ChannelMatrix, Limiter>;

} // namespace baander::client
