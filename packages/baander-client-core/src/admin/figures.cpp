#include "baander/client/admin/figures.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <cmath>

namespace baander::client {

namespace {

constexpr char kEscape = '\x1b';

/** Days, hours and minutes from the first that is not zero on, and always the minutes. */
std::string daysHoursMinutes(std::int64_t seconds)
{
    const std::int64_t days = seconds / 86400;
    const std::int64_t hours = seconds % 86400 / 3600;
    std::string text;
    if (days > 0) text += std::to_string(days) + "d ";
    if (days > 0 || hours > 0) text += std::to_string(hours) + "h ";
    return text + std::to_string(seconds % 3600 / 60) + "m";
}

std::int64_t whole(double value)
{
    return std::isfinite(value) && value > 0 ? static_cast<std::int64_t>(value) : 0;
}

bool isDigit(char c)
{
    return c >= '0' && c <= '9';
}

/** The length of the terminal sequence at the start of a text that begins with an escape; 0 when it is none. */
std::size_t sequenceLength(std::string_view text)
{
    if (text.size() < 2) return 0;
    if (text[1] == ']') {
        for (std::size_t at = 2; at < text.size(); ++at) {
            if (text[at] == '\a') return at + 1;
            if (text[at] == kEscape && at + 1 < text.size() && text[at + 1] == '\\') return at + 2;
        }
        return 0;
    }
    if (text[1] != '[') return 0;
    std::size_t at = 2;
    while (at < text.size() && text[at] >= '0' && text[at] <= '?') ++at;
    while (at < text.size() && text[at] >= ' ' && text[at] <= '/') ++at;
    return at < text.size() && text[at] >= '@' && text[at] <= '~' ? at + 1 : 0;
}

bool isControl(char c)
{
    return (static_cast<unsigned char>(c) < ' ' && c != '\t' && c != '\n' && c != '\r') || c == '\x7f';
}

} // namespace

std::string fixedText(double value, int decimals)
{
    std::int64_t scale = 1;
    for (int i = 0; i < decimals; ++i) scale *= 10;
    const std::int64_t scaled = std::llround(std::abs(value) * static_cast<double>(scale));
    std::string text = (value < 0 && scaled > 0 ? "-" : "") + std::to_string(scaled / scale);
    if (decimals == 0) return text;
    const std::string fraction = std::to_string(scaled % scale);
    return text + '.' + std::string(static_cast<std::size_t>(decimals) - fraction.size(), '0') + fraction;
}

std::string groupedText(std::int64_t count)
{
    std::string text = std::to_string(count);
    const std::size_t first = count < 0 ? 1 : 0;
    for (std::size_t place = text.size(); place > first + 3;) text.insert(place -= 3, 1, ',');
    return text;
}

std::string percentageText(double percentage)
{
    return fixedText(percentage, 1) + '%';
}

std::string bytesText(double bytes)
{
    constexpr std::array kUnits{" KB", " MB", " GB", " TB"};
    double size = std::isfinite(bytes) && bytes > 0 ? bytes : 0;
    if (size < 1024) return fixedText(size, 0) + " B";
    std::size_t unit = 0;
    for (size /= 1024; size >= 1024 && unit + 1 < kUnits.size(); ++unit) size /= 1024;
    return fixedText(size, size >= 100 ? 0 : 1) + kUnits[unit];
}

std::string secondsText(double seconds)
{
    const std::int64_t total = whole(seconds);
    if (total < 60) return std::to_string(total) + "s";
    if (total < 3600) return std::to_string(total / 60) + "m " + std::to_string(total % 60) + "s";
    return daysHoursMinutes(total);
}

std::string uptimeText(double seconds)
{
    return daysHoursMinutes(whole(seconds));
}

std::string playingTimeText(double seconds)
{
    const std::int64_t total = whole(seconds);
    if (total == 0) return "0s";
    if (total < 86400) return daysHoursMinutes(total);
    return std::to_string(total / 86400) + "d " + std::to_string(total % 86400 / 3600) + "h";
}

std::string millisecondsText(double milliseconds)
{
    if (milliseconds < 1000) return fixedText(milliseconds, 0) + "ms";
    const double seconds = milliseconds / 1000;
    if (seconds < 60) return fixedText(seconds, 1) + "s";
    return secondsText(std::round(seconds));
}

std::string microsecondsText(double microseconds)
{
    if (microseconds >= 1000) return fixedText(microseconds / 1000, 1) + " ms";
    return fixedText(microseconds, 0) + " \u00b5s";
}

std::string figureText(const Json &value)
{
    if (value.isString()) return value.string();
    return value.isNumber() ? value.dump() : "—";
}

std::optional<Json> enteredNumber(std::string_view text)
{
    text = trimmed(text);
    const bool negative = text.starts_with('-');
    if (negative || text.starts_with('+')) text.remove_prefix(1);
    // JSON has no number that begins with a needless zero or with its point, which a person may well enter.
    while (text.size() > 1 && text[0] == '0' && isDigit(text[1])) text.remove_prefix(1);
    const std::string digits = (text.starts_with('.') ? "0" : "") + std::string(text);
    if (digits.empty() || !isDigit(digits[0])) return std::nullopt;
    auto number = Json::parse((negative ? "-" : "") + digits);
    if (!number || !number->isNumber()) return std::nullopt;
    return number;
}

std::string labelIn(std::span<const Label> labels, std::string_view name, std::string_view fallback)
{
    const auto found = std::ranges::find(labels, name, &Label::name);
    return std::string(found == labels.end() ? fallback : found->label);
}

std::string labelIn(std::span<const Label> labels, std::string_view name)
{
    return labelIn(labels, name, name);
}

std::string capitalized(std::string_view word)
{
    return uppered(word.substr(0, 1)) + std::string(word.substr(std::min<std::size_t>(1, word.size())));
}

std::string withoutTerminalCodes(std::string_view text)
{
    std::string kept;
    kept.reserve(text.size());
    while (!text.empty()) {
        const std::size_t skipped = text.front() == kEscape ? sequenceLength(text) : 0;
        if (skipped == 0 && !isControl(text.front())) kept += text.front();
        text.remove_prefix(skipped > 0 ? skipped : 1);
    }
    return kept;
}

} // namespace baander::client
