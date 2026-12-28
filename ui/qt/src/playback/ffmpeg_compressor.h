#pragma once

#include "baander/client/media/sound_stage.h"

namespace baander::playback {

/** The settings of libavfilter's `acompressor`, whose knee lies around the threshold and is at most 18 dB wide. */
struct FfmpegCompressor
{
    double thresholdDb = 0;
    double ratio = 1;
    double kneeDb = 0;

    /** How much quieter a steady level comes out, in decibels. */
    double reductionDb(double levelDb) const;

    /** The settings whose curve comes closest to the compressor's own from -60 dBFS to full scale. */
    static FfmpegCompressor closestTo(const client::Compressor &compressor);
};

} // namespace baander::playback
