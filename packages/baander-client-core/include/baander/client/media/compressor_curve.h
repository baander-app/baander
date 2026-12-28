#pragma once

#include "baander/client/media/sound_stage.h"

namespace baander::client {

/**
 * What a compressor does to a steady level. It is the curve of the browsers' DynamicsCompressorNode, because the
 * settings of the sound are shared with the web app: the knee begins at the threshold and is as wide as its decibels,
 * and in it the output bends towards the slope of the ratio exponentially.
 */
class CompressorCurve
{
public:
    explicit CompressorCurve(const Compressor &compressor);

    /** How much quieter a level comes out, in decibels. */
    double reductionDb(double levelDb) const;

    /** The factor of a sample while the level is this part of full scale. */
    double factor(double level) const;

    /**
     * The gain that a browser puts behind the compressor, in decibels: 0.6 of what the compressor takes from full
     * scale.
     */
    double makeUpDb() const;

private:
    double bent(double level) const;

    double slope_;
    double threshold_;
    double kneeEnd_;
    double outputAtKneeEnd_;
    /** How sharply the knee bends. */
    double sharpness_ = 0;
};

} // namespace baander::client
