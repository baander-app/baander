#pragma once

#include <concepts>
#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** The text with every byte sequence that is not UTF-8 replaced by U+FFFD. */
std::string validUtf8(std::string_view text);

/** Characters, as the server counts them, and not bytes of UTF-8. */
std::size_t characterCount(std::string_view text);

/** The code points of the text, with U+FFFD for what is not UTF-8. */
std::u32string codePointsOf(std::string_view text);

/** Without ASCII white space at either end. */
std::string_view trimmed(std::string_view text);
/** ASCII letters only; other bytes stay as they are. */
std::string lowered(std::string_view text);
std::string uppered(std::string_view text);
bool equalsIgnoringCase(std::string_view left, std::string_view right);
/** Whether it is a capital or a small letter of the Latin, Greek or Cyrillic script. Other scripts have no such letters, or few use them. */
bool isCapital(char32_t letter);
bool isSmall(char32_t letter);
/** Whether it is a digit or another sign for a number, such as `½`. */
bool isNumeral(char32_t sign);
/** The word with a capital letter. */
std::string capitalized(std::string_view word);
/** The first character of a name as a capital, with the marks over it. It stands in for a picture that is not there. */
std::string initialOf(std::string_view name);
/**
 * The letter from A to Z under which an alphabetical list has a name, and `#` for a name that begins with none of them.
 * A letter counts without its marks and Æ as A, as in the collation of the server's lists.
 */
std::string indexLetterOf(std::string_view name);
/** At most this many bytes from the start, without a part of a character at the end. It points into the text. */
std::string_view beginning(std::string_view text, std::size_t bytes);

/** The number of a text that has digits only; nothing also when it does not fit. */
std::optional<std::int64_t> wholeNumber(std::string_view text);

std::vector<std::string_view> split(std::string_view text, char separator);
/** The parts point into the text. */
template <std::same_as<std::string> Text>
std::vector<std::string_view> split(Text &&text, char separator) = delete;
std::string join(const std::vector<std::string> &parts, std::string_view separator);
/** The same without the parts that are empty. */
std::string joinPresent(const std::vector<std::string> &parts, std::string_view separator);

} // namespace baander::client
