#pragma once

#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

struct LyricLine
{
    /** Seconds from the start of the song. */
    double timestamp = 0;
    std::string text{};
    /** The time as the text has it, without an offset: `mm:ss`. */
    std::string timeText{};

    friend bool operator==(const LyricLine &, const LyricLine &) = default;
};

/**
 * The timed lines of an LRC text in the order they are sung; a line with several times comes once for
 * each. An `[offset:]` tag has every line come that many milliseconds sooner, or later when it is
 * negative. Without one the lines come 150 ms early, as in the web player.
 */
std::vector<LyricLine> parseLrc(std::string_view text);

/** The index of the last line at or before a position in seconds; -1 before the first one. */
int lyricLineAt(const std::vector<LyricLine> &lines, double seconds);

/** A text at its line ends: CR LF, LF or CR. */
std::vector<std::string_view> textLines(std::string_view text);

} // namespace baander::client
