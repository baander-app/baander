#include "baander/client/media/compressor_curve.h"

#include <algorithm>
#include <cmath>

namespace baander::client {

namespace {

double factorOf(double decibels)
{
    return std::pow(10.0, decibels / 20.0);
}

double decibelsOf(double factor)
{
    return 20.0 * std::log10(factor);
}

} // namespace

CompressorCurve::CompressorCurve(const Compressor &compressor)
    : slope_(1.0 / std::max(compressor.ratio, 1.0))
    , threshold_(factorOf(compressor.threshold))
    , kneeEnd_(factorOf(compressor.threshold + std::max(compressor.knee, 0.0)))
    , outputAtKneeEnd_(threshold_)
{
    if (kneeEnd_ <= threshold_ || slope_ >= 1) {
        kneeEnd_ = threshold_;
        return;
    }
    // The sharpness with which the knee ends in the slope of the ratio. The slope falls while the sharpness grows.
    double least = 0.1;
    double most = 10'000;
    for (int step = 0; step < 40; ++step) {
        sharpness_ = std::sqrt(least * most);
        const double beyond = kneeEnd_ * 1.0001;
        const double slope = std::log(bent(beyond) / bent(kneeEnd_)) / std::log(beyond / kneeEnd_);
        (slope < slope_ ? most : least) = sharpness_;
    }
    outputAtKneeEnd_ = bent(kneeEnd_);
}

double CompressorCurve::bent(double level) const
{
    return threshold_ - std::expm1(-sharpness_ * (level - threshold_)) / sharpness_;
}

double CompressorCurve::factor(double level) const
{
    if (level <= threshold_) return 1;
    if (level < kneeEnd_) return bent(level) / level;
    return outputAtKneeEnd_ / kneeEnd_ * std::pow(level / kneeEnd_, slope_ - 1.0);
}

double CompressorCurve::reductionDb(double levelDb) const
{
    return -decibelsOf(factor(factorOf(levelDb)));
}

double CompressorCurve::makeUpDb() const
{
    return 0.6 * reductionDb(0);
}

} // namespace baander::client
