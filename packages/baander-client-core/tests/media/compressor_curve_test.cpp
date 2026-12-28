#include "baander/client/media/compressor_curve.h"

#include <doctest/doctest.h>

#include <array>
#include <cmath>
#include <vector>

using namespace baander::client;

TEST_CASE("the compressor and its make-up gain do what a browser does with the same settings")
{
    // The gain that Chromium 156 gave a tone of 1 kHz at these peaks in an OfflineAudioContext, from -60 to 0 dBFS. Its
    // detector follows a tone to within some tenths of a decibel.
    constexpr std::array levels{-60, -36, -30, -24, -18, -12, -6, 0};
    struct Measured
    {
        Compressor compressor;
        std::array<double, 8> gains;
    };
    const std::vector<Measured> measurements{
        {{.threshold = -24, .ratio = 3, .knee = 30}, {1.99, 1.99, 1.99, 1.99, 1.87, 1.44, 0.52, -1.27}},
        {{.threshold = -24, .ratio = 3, .knee = 0}, {9.60, 9.60, 9.60, 9.60, 5.68, 1.76, -2.20, -6.18}},
        {{.threshold = -24, .ratio = 3, .knee = 12}, {7.20, 7.20, 7.20, 7.20, 6.23, 3.27, -0.65, -4.60}},
        {{.threshold = -40, .ratio = 8, .knee = 6}, {19.81, 18.20, 13.19, 8.00, 2.78, -2.44, -7.68, -12.92}},
        {{.threshold = -10, .ratio = 4, .knee = 40}, {0.12, 0.12, 0.12, 0.12, 0.12, 0.12, 0.09, -0.07}},
    };
    for (const auto &[compressor, gains] : measurements) {
        CAPTURE(compressor.threshold);
        CAPTURE(compressor.knee);
        const CompressorCurve curve(compressor);
        for (std::size_t index = 0; index < levels.size(); ++index) {
            CAPTURE(levels[index]);
            CHECK(std::abs(curve.makeUpDb() - curve.reductionDb(levels[index]) - gains[index]) < 0.3);
        }
    }
}

TEST_CASE("the knee begins at the threshold and ends in the slope of the ratio")
{
    const CompressorCurve curve({.threshold = -30, .ratio = 4, .knee = 20});
    CHECK(curve.factor(0) == 1);
    CHECK(curve.reductionDb(-30) == doctest::Approx(0));
    CHECK(curve.reductionDb(-29) > 0);
    // Above the knee, three of four decibels go.
    CHECK(curve.reductionDb(-2) - curve.reductionDb(-6) == doctest::Approx(3));
    CHECK(curve.reductionDb(-9.999) == doctest::Approx(curve.reductionDb(-10.001)).epsilon(0.001));
}

TEST_CASE("a ratio of one leaves every level alone")
{
    for (const double knee : {0.0, 30.0}) {
        const CompressorCurve curve({.threshold = -50, .ratio = 1, .knee = knee});
        CHECK(curve.factor(0.7) == 1);
        CHECK(curve.makeUpDb() == 0);
    }
}
