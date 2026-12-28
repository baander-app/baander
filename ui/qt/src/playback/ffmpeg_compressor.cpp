#include "playback/ffmpeg_compressor.h"

#include "baander/client/media/compressor_curve.h"

#include <algorithm>
#include <array>
#include <limits>

namespace baander::playback {

namespace {

constexpr int kLevels = 61; // -60 to 0 dBFS
constexpr double kWidestKneeDb = 18;
constexpr double kHighestRatio = 20;

/** The reduction for each decibel that the slope above the knee takes away. */
double bend(double levelDb, double thresholdDb, double kneeDb)
{
    const double above = levelDb - thresholdDb + kneeDb / 2;
    if (above <= 0) return 0;
    return above < kneeDb ? above * above / (2 * kneeDb) : above - kneeDb / 2;
}

} // namespace

double FfmpegCompressor::reductionDb(double levelDb) const
{
    return (1 - 1 / ratio) * bend(levelDb, thresholdDb, kneeDb);
}

FfmpegCompressor FfmpegCompressor::closestTo(const client::Compressor &compressor)
{
    const client::CompressorCurve curve(compressor);
    std::array<double, kLevels> wanted;
    for (int level = 0; level < kLevels; ++level) wanted[static_cast<std::size_t>(level)] = curve.reductionDb(level - kLevels + 1);

    FfmpegCompressor closest;
    double least = std::numeric_limits<double>::max();
    for (double knee = 0; knee <= kWidestKneeDb; knee += 1) {
        for (double threshold = -60; threshold <= 0; threshold += 0.5) {
            // For a place and a width of the knee, the best slope follows from the least squares.
            std::array<double, kLevels> bends;
            double product = 0;
            double square = 0;
            for (std::size_t index = 0; index < wanted.size(); ++index) {
                bends[index] = bend(static_cast<double>(index) - kLevels + 1, threshold, knee);
                product += bends[index] * wanted[index];
                square += bends[index] * bends[index];
            }
            const double slope = square > 0 ? std::clamp(product / square, 0.0, 1 - 1 / kHighestRatio) : 0;
            double error = 0;
            for (std::size_t index = 0; index < wanted.size(); ++index) {
                const double difference = slope * bends[index] - wanted[index];
                error += difference * difference;
            }
            if (error < least) {
                least = error;
                closest = {.thresholdDb = threshold, .ratio = 1 / (1 - slope), .kneeDb = knee};
            }
        }
    }
    return closest;
}

} // namespace baander::playback
