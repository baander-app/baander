#ifndef BAANDER_DISC_MENU_PROTOCOL_H
#define BAANDER_DISC_MENU_PROTOCOL_H

#include "protocol.h"

#include <algorithm>
#include <cstddef>
#include <cstdint>
#include <cstdio>
#include <initializer_list>
#include <optional>
#include <set>
#include <string>
#include <string_view>
#include <vector>

namespace baander::disc {

constexpr std::int64_t TicksPerSecond = 90000;

/* One command line of protocol 1. Position fields are set for "menu KIND TITLE
 * SECONDS"; title is also set for "ended TITLE". */
struct Command {
    enum class Kind { Invalid, Stop, Key, Pointer, Activate, Menu, Ended };
    Kind kind = Kind::Invalid;
    std::string word;
    int x = 0, y = 0;
    int title = 0;
    std::optional<std::int64_t> ticks;
};

namespace detail {

inline std::vector<std::string_view> words(std::string_view line)
{
    std::vector<std::string_view> out;
    std::size_t start = 0;
    while (start <= line.size()) {
        const std::size_t space = line.find(' ', start);
        const std::size_t end = space == std::string_view::npos ? line.size() : space;
        out.push_back(line.substr(start, end - start));
        if (space == std::string_view::npos) break;
        start = space + 1;
    }
    return out;
}

inline bool digits(std::string_view text, std::size_t most)
{
    if (text.empty() || text.size() > most) return false;
    for (char c : text) {
        if (c < '0' || c > '9') return false;
    }
    return true;
}

inline std::int64_t number(std::string_view text)
{
    std::int64_t value = 0;
    for (char c : text) value = value * 10 + (c - '0');
    return value;
}

inline bool oneOf(std::string_view word, std::initializer_list<std::string_view> choices)
{
    for (auto choice : choices) {
        if (word == choice) return true;
    }
    return false;
}

/* A title number of 1 to 99 without a leading zero. */
inline std::optional<int> titleNumber(std::string_view text)
{
    if (!digits(text, 2) || text[0] == '0') return std::nullopt;
    return static_cast<int>(number(text));
}

/* Decimal seconds with at most six integer and nine fractional digits, rounded to
 * the nearest 90 kHz tick in integer arithmetic. */
inline std::optional<std::int64_t> secondsTicks(std::string_view text)
{
    const std::size_t point = text.find('.');
    const std::string_view whole = text.substr(0, point);
    if (!digits(whole, 6)) return std::nullopt;
    std::int64_t ticks = number(whole) * TicksPerSecond;
    if (point == std::string_view::npos) return ticks;
    const std::string_view fraction = text.substr(point + 1);
    if (!digits(fraction, 9)) return std::nullopt;
    std::int64_t scale = 1;
    for (std::size_t i = 0; i < fraction.size(); ++i) scale *= 10;
    return ticks + (number(fraction) * TicksPerSecond + scale / 2) / scale;
}

} // namespace detail

inline Command parseCommand(std::string_view line)
{
    using detail::digits;
    using detail::number;
    using detail::oneOf;
    const auto words = detail::words(line);
    Command command;
    if (words.size() == 1 && words[0] == "stop") {
        command.kind = Command::Kind::Stop;
    } else if (words.size() == 2 && words[0] == "key" && oneOf(words[1], {"up", "down", "left", "right", "enter"})) {
        command.kind = Command::Kind::Key;
        command.word = words[1];
    } else if (words.size() == 3 && (words[0] == "pointer" || words[0] == "activate") && digits(words[1], 4)
               && digits(words[2], 4)) {
        command.kind = words[0] == "pointer" ? Command::Kind::Pointer : Command::Kind::Activate;
        command.x = static_cast<int>(number(words[1]));
        command.y = static_cast<int>(number(words[2]));
    } else if ((words.size() == 2 || words.size() == 4) && words[0] == "menu"
               && oneOf(words[1], {"root", "title", "chapter", "audio", "subtitle"})) {
        command.word = words[1];
        if (words.size() == 4) {
            const auto title = detail::titleNumber(words[2]);
            const auto ticks = detail::secondsTicks(words[3]);
            if (!title || !ticks) return {};
            command.title = *title;
            command.ticks = ticks;
        }
        command.kind = Command::Kind::Menu;
    } else if (words.size() == 2 && words[0] == "ended") {
        const auto title = detail::titleNumber(words[1]);
        if (!title) return {};
        command.kind = Command::Kind::Ended;
        command.title = *title;
    }
    return command;
}

/* "ended" applies only to the title the runtime reported last while that title
 * still plays; any other number is answered with "ignored". */
inline bool endsReportedTitle(const Command &command, std::optional<int> playingTitle)
{
    return command.kind == Command::Kind::Ended && playingTitle && *playingTitle == command.title;
}

/* A still event carries the authored still time in seconds. Cell and program
 * chain still times add up; from 255 seconds the still lasts until input. */
inline std::optional<int> stillSeconds(int length)
{
    if (length >= 0xff) return std::nullopt;
    return length > 0 ? length : 0;
}

/* DVD cell times are hh:mm:ss:ff counts with 30 frames per second for NTSC, and
 * libdvdnav adds them up as frames of 1/30 second. An NTSC frame lasts 1001/30000
 * second of presentation time, so an NTSC navigation time is 1.001 times shorter
 * than the presentation time the protocol reports and accepts. PAL frames last
 * 1/25 second in both. */
inline std::int64_t presentationTicks(std::int64_t navigationTicks, bool ntsc)
{
    return ntsc ? (navigationTicks * 1001 + 500) / 1000 : navigationTicks;
}

inline std::int64_t navigationTicks(std::int64_t presentationTicks, bool ntsc)
{
    return ntsc ? (presentationTicks * 1000 + 500) / 1001 : presentationTicks;
}

/* How an entered cell joins the presentation being captured. */
enum class CellJoin {
    /* The cell continues the presentation. */
    Append,
    /* The presentation plays once and the cell starts the next one. */
    Close,
    /* The cell repeats a captured one: the cells before it play once and the
     * rest loop. */
    Loop,
    /* The cell returns to the presentation that last waited, with nothing
     * captured since: navigation waits again without emitting it twice. */
    Settle,
    /* The cell returns to the presentation that last waited after other cells
     * played: those play once, and the returning presentation is captured anew so
     * that it follows them. */
    Replay,
};

struct CellJoinResult {
    CellJoin join;
    /* For Loop, the index of the repeated cell among the captured ones. */
    std::size_t repeat = 0;
};

template <typename Key, typename SameChain>
CellJoinResult joinCell(const std::set<Key> &settled, const std::vector<Key> &captured, const Key &key,
                        SameChain sameChain)
{
    if (settled.count(key)) return {captured.empty() ? CellJoin::Settle : CellJoin::Replay};
    const auto repeated = std::find(captured.begin(), captured.end(), key);
    if (repeated != captured.end()) {
        return {CellJoin::Loop, static_cast<std::size_t>(repeated - captured.begin())};
    }
    if (!captured.empty() && !sameChain(captured.back(), key)) return {CellJoin::Close};
    return {CellJoin::Append};
}

/* How a cell entered while a loop's buttons are sought ends or continues the search. */
enum class ButtonSearch {
    /* Another cell of the loop, which may have the buttons. */
    Continue,
    /* A whole round found no buttons. */
    RoundEnded,
    /* The navigation left the loop. */
    LoopLeft,
};

template <typename Key>
ButtonSearch searchButtons(const std::set<Key> &loop, const Key &start, const Key &key)
{
    if (key == start) return ButtonSearch::RoundEnded;
    return loop.count(key) ? ButtonSearch::Continue : ButtonSearch::LoopLeft;
}

struct PresentationFields {
    int sequence = 0;
    std::string mode;
    bool titleDomain = false;
    std::uint32_t width = 0, height = 0;
    bool wide = false;
    std::vector<int> cells;
    std::optional<int> stillSeconds;
};

inline std::string presentationMessage(const PresentationFields &fields)
{
    std::string cells = "[";
    for (int cell : fields.cells) cells += (cells.size() > 1 ? "," : "") + std::to_string(cell);
    cells += ']';
    return "{\"type\":\"presentation\",\"sequence\":" + std::to_string(fields.sequence) + ",\"mode\":"
        + jsonString(fields.mode) + ",\"domain\":" + jsonString(fields.titleDomain ? "title" : "menu")
        + ",\"width\":" + std::to_string(fields.width) + ",\"height\":" + std::to_string(fields.height)
        + ",\"aspect\":" + jsonString(fields.wide ? "16:9" : "4:3") + ",\"cells\":" + cells
        + ",\"stillSeconds\":" + (fields.stillSeconds ? std::to_string(*fields.stillSeconds) : "null") + "}";
}

} // namespace baander::disc

#endif
