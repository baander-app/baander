#pragma once

#include "baander/client/base/json.h"

#include <cstdint>
#include <optional>
#include <span>
#include <string>
#include <string_view>

namespace baander::client {

/** With this many decimals and a point, in every locale. */
std::string fixedText(double value, int decimals);
/** With commas between the thousands: `1,234,567`. */
std::string groupedText(std::int64_t count);
/** `80.0%` */
std::string percentageText(double percentage);
/** `512 B`, `1.5 MB`, `120 GB` */
std::string bytesText(double bytes);
/** `45s`, `3m 5s`, `2h 10m`, `4d 2h 10m` */
std::string secondsText(double seconds);
/** Without seconds, as in `4d 2h 10m` or `0m`. */
std::string uptimeText(double seconds);
/** The two largest units down to minutes: `0s`, `5m`, `1h 30m`, `2d 3h`. */
std::string playingTimeText(double seconds);
/** `850ms`, `1.4s`, `2m 5s` */
std::string millisecondsText(double milliseconds);
/** `900 µs`, `1.4 ms` */
std::string microsecondsText(double microseconds);
/** A number or a text as the server gave it, and a dash for one it does not know. */
std::string figureText(const Json &value);

/** The number that a person has entered, with a point for decimals, such as `05`, `+5` or `.5`. */
std::optional<Json> enteredNumber(std::string_view text);
/** The text in a field of a form, without the white space around it. */
std::string enteredText(const Json &form, std::string_view field);

/** What a word of the server is called on a screen. */
struct Label
{
    std::string_view name;
    std::string_view label;
};
/** The fallback stands for a word that is not among the labels. */
std::string labelIn(std::span<const Label> labels, std::string_view name, std::string_view fallback);
/** The word itself stands for one that is not among the labels. */
std::string labelIn(std::span<const Label> labels, std::string_view name);

/** The text without the control characters and colour codes that a terminal would obey. */
std::string withoutTerminalCodes(std::string_view text);

} // namespace baander::client
