#include "baander/client/media/lyrics.h"

#include "baander/client/base/json.h"
#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <cstdint>
#include <optional>

namespace baander::client {

namespace {

/** How much earlier than its time a line is shown when the file has no offset, in seconds. */
constexpr double kDefaultLead = 0.15;

/** Unicode's white space beside ASCII, in UTF-8. */
constexpr std::array<std::string_view, 19> kWideSpaces{
    "\u0085", "\u00A0", "\u1680", "\u2000", "\u2001", "\u2002", "\u2003", "\u2004", "\u2005", "\u2006",
    "\u2007", "\u2008", "\u2009", "\u200A", "\u2028", "\u2029", "\u202F", "\u205F", "\u3000"};

/** Lyrics from East Asia often end a line with an ideographic space. */
std::string_view withoutSpace(std::string_view text)
{
    while (true) {
        text = trimmed(text);
        const auto leading = std::ranges::find_if(kWideSpaces, [text](std::string_view space) { return text.starts_with(space); });
        const auto trailing = std::ranges::find_if(kWideSpaces, [text](std::string_view space) { return text.ends_with(space); });
        if (leading != kWideSpaces.end()) text.remove_prefix(leading->size());
        else if (trailing != kWideSpaces.end()) text.remove_suffix(trailing->size());
        else return text;
    }
}

/** The digits at the start of the text, which loses them and the space around them. */
std::string takeDigits(std::string_view &text)
{
    text = trimmed(text);
    const std::size_t end = std::min(text.find_first_not_of("0123456789"), text.size());
    std::string digits(text.substr(0, end));
    text = trimmed(text.substr(end));
    return digits;
}

bool takeOne(std::string_view &text, std::string_view characters)
{
    if (text.empty() || !characters.contains(text.front())) return false;
    text.remove_prefix(1);
    return true;
}

/** A decimal number, also with the plus sign and the leading zeros that JSON does not have. */
std::optional<double> decimal(std::string_view text)
{
    const bool negative = text.starts_with('-');
    if (negative || text.starts_with('+')) text.remove_prefix(1);
    while (text.size() > 1 && text[0] == '0' && text[1] >= '0' && text[1] <= '9') text.remove_prefix(1);
    const std::optional<Json> number = text.starts_with('-') ? std::nullopt : Json::parse(text);
    if (!number || !number->isNumber()) return std::nullopt;
    return negative ? -number->number() : number->number();
}

/** `mm:ss`, with a fraction after a point or a second colon. */
std::optional<double> timeOf(std::string_view tag)
{
    const std::string minutes = takeDigits(tag);
    if (minutes.empty() || !takeOne(tag, ":")) return std::nullopt;
    std::string seconds = takeDigits(tag);
    if (seconds.empty()) return std::nullopt;
    if (takeOne(tag, ".:")) {
        const std::string fraction = takeDigits(tag);
        if (fraction.empty()) return std::nullopt;
        seconds += '.' + fraction;
    }
    if (!tag.empty()) return std::nullopt;
    // Neither is a number when it has more digits than one can hold.
    const auto wholeMinutes = decimal(minutes);
    const auto rest = decimal(seconds);
    if (!wholeMinutes || !rest) return std::nullopt;
    return *wholeMinutes * 60 + *rest;
}

/** `mm:ss`, with more digits for the minutes of a time that has them. */
std::string clockText(double seconds)
{
    const auto padded = [](double number) {
        const std::string text = std::to_string(static_cast<std::int64_t>(std::clamp(number, 0.0, 1e15)));
        return text.size() < 2 ? '0' + text : text;
    };
    const double minutes = std::floor(seconds / 60);
    return padded(minutes) + ':' + padded(seconds - minutes * 60);
}

} // namespace

std::vector<std::string_view> textLines(std::string_view text)
{
    std::vector<std::string_view> lines;
    while (true) {
        const std::size_t end = text.find_first_of("\r\n");
        lines.push_back(text.substr(0, end));
        if (end == std::string_view::npos) return lines;
        text.remove_prefix(end + (text.substr(end).starts_with("\r\n") ? 2 : 1));
    }
}

std::vector<LyricLine> parseLrc(std::string_view text)
{
    std::vector<LyricLine> lines;
    // A positive offset in the file shows the lines sooner.
    double lead = kDefaultLead;
    for (std::string_view rest : textLines(text)) {
        rest = withoutSpace(rest);
        std::vector<double> times;
        while (rest.starts_with('[')) {
            const std::size_t end = rest.find(']');
            if (end == std::string_view::npos) break;
            const std::string_view tag = withoutSpace(rest.substr(1, end - 1));
            const std::size_t colon = tag.find(':');
            if (const auto time = timeOf(tag)) times.push_back(*time);
            // What follows a time is the line's text, also when it is in brackets, such as [Chorus].
            else if (!times.empty() || colon == std::string_view::npos) break;
            else if (equalsIgnoringCase(trimmed(tag.substr(0, colon)), "offset")) {
                if (const auto milliseconds = decimal(withoutSpace(tag.substr(colon + 1)))) lead = *milliseconds / 1000;
            }
            rest = withoutSpace(rest.substr(end + 1));
        }
        for (const double time : times) lines.push_back({.timestamp = time, .text = std::string(withoutSpace(rest)), .timeText = clockText(time)});
    }
    for (LyricLine &line : lines) line.timestamp = std::max(0.0, line.timestamp - lead);
    std::ranges::stable_sort(lines, {}, &LyricLine::timestamp);
    return lines;
}

int lyricLineAt(const std::vector<LyricLine> &lines, double seconds)
{
    // A position that is no number is before every line.
    const auto after = std::ranges::partition_point(lines, [seconds](const LyricLine &line) { return line.timestamp <= seconds; });
    return static_cast<int>(after - lines.begin()) - 1;
}

} // namespace baander::client
