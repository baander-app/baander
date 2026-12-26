#include "baander/client/media/display_mode.h"

#include <doctest/doctest.h>

#include <limits>

using namespace baander::client;

namespace {

constexpr double kFilm = 24000.0 / 1001.0;

const DisplayMode kPresent{.id = "present", .width = 3840, .height = 2160, .refreshRate = 60, .isCurrent = true};

DisplayMode uhd(std::string id, double rate)
{
    return {.id = std::move(id), .width = 3840, .height = 2160, .refreshRate = rate};
}

DisplayMode hd(std::string id, double rate)
{
    return {.id = std::move(id), .width = 1920, .height = 1080, .refreshRate = rate};
}

std::string modeFor(const std::vector<DisplayMode> &modes, double frameRate, double tolerance = kRefreshRateTolerance)
{
    const DisplayMode *mode = displayModeFor(modes, frameRate, tolerance);
    return mode == nullptr ? "none" : mode->id;
}

} // namespace

TEST_CASE("a video plays at its frame rate or a multiple of it")
{
    CHECK(modeFor({kPresent, uhd("23", 23.976), uhd("24", 24), uhd("119", 119.88)}, kFilm) == "23");
    CHECK(modeFor({kPresent, uhd("23", 23.976), uhd("24", 24)}, 24) == "24");
    CHECK(modeFor({kPresent, uhd("119", 119.88)}, kFilm) == "119");
    CHECK(modeFor({kPresent, uhd("240", 24 * 10)}, 24) == "none");
    CHECK(modeFor({kPresent, uhd("23", 23.976)}, 30) == "present");
}

TEST_CASE("the resolution never changes")
{
    CHECK(modeFor({kPresent, hd("hd", 23.976), uhd("uhd", 23.98)}, 23.976) == "uhd");
    CHECK(modeFor({kPresent, hd("hd", 23.976)}, kFilm) == "none");
    CHECK(modeFor({hd("b", 23.976), uhd("a", 23.976)}, 23.976) == "none");
}

TEST_CASE("the present mode stays when it shows every frame equally long")
{
    const DisplayMode fast{.id = "fast", .width = 3840, .height = 2160, .refreshRate = 240, .isCurrent = true};
    CHECK(modeFor({uhd("24", 24), fast, uhd("120", 120)}, 24) == "fast");
    CHECK(modeFor({fast, uhd("120", 119.88)}, kFilm) == "120");
    CHECK(modeFor({fast}, 25) == "none");
}

TEST_CASE("the closest rate wins, and the smallest multiple a tie")
{
    CHECK(modeFor({kPresent, uhd("near", 23.98), uhd("exact", 119.88)}, 23.976) == "exact");
    CHECK(modeFor({kPresent, uhd("near", 23.98), uhd("fifth", 119.88), uhd("same", 23.976)}, 23.976) == "same");
    CHECK(modeFor({kPresent, uhd("b", 24), uhd("a", 24)}, 24) == "a");
}

TEST_CASE("a rate may be off by five hundredths of a percent")
{
    const std::vector<DisplayMode> modes{kPresent, uhd("24", 24)};
    CHECK(modeFor(modes, kFilm) == "none");
    CHECK(modeFor(modes, 23.989) == "24");
    CHECK(modeFor(modes, 23.987) == "none");
    CHECK(modeFor(modes, kFilm, 0.01) == "24");
}

TEST_CASE("a rate that is none finds no mode")
{
    for (const double rate : {0.0, -24.0, std::numeric_limits<double>::quiet_NaN(), std::numeric_limits<double>::infinity()}) {
        CHECK(modeFor({kPresent}, rate) == "none");
        CHECK(modeFor({uhd("broken", rate)}, 24) == "none");
    }
    CHECK(modeFor({}, 24) == "none");
}
