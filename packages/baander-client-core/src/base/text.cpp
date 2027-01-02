#include "baander/client/base/text.h"

#include <algorithm>
#include <charconv>
#include <iterator>
#include <ranges>

namespace baander::client {

namespace {

constexpr std::string_view kReplacement = "\xEF\xBF\xBD";

constexpr char lower(char c)
{
    return c >= 'A' && c <= 'Z' ? static_cast<char>(c - 'A' + 'a') : c;
}

constexpr char upper(char c)
{
    return c >= 'a' && c <= 'z' ? static_cast<char>(c - 'a' + 'A') : c;
}

/** The length of the UTF-8 sequence at the start of the text, 0 when there is none (RFC 3629). */
std::size_t sequenceLength(std::string_view text)
{
    const auto byte = [text](std::size_t index) {
        return index < text.size() ? static_cast<std::uint8_t>(text[index]) : std::uint8_t{0};
    };
    const auto continues = [byte](std::size_t index) { return (byte(index) & 0xC0) == 0x80; };
    const std::uint8_t first = byte(0);
    if (first < 0x80) return 1;
    if (first >= 0xC2 && first <= 0xDF) return continues(1) ? 2 : 0;
    if (first >= 0xE0 && first <= 0xEF) {
        const std::uint8_t low = first == 0xE0 ? 0xA0 : 0x80;
        const std::uint8_t high = first == 0xED ? 0x9F : 0xBF; // no surrogates
        return byte(1) >= low && byte(1) <= high && continues(2) ? 3 : 0;
    }
    if (first >= 0xF0 && first <= 0xF4) {
        const std::uint8_t low = first == 0xF0 ? 0x90 : 0x80;
        const std::uint8_t high = first == 0xF4 ? 0x8F : 0xBF; // up to U+10FFFF
        return byte(1) >= low && byte(1) <= high && continues(2) && continues(3) ? 4 : 0;
    }
    return 0;
}

/** The code point of a UTF-8 sequence that `sequenceLength` has found. */
char32_t codePoint(std::string_view sequence)
{
    const auto first = static_cast<std::uint8_t>(sequence.front());
    char32_t code = sequence.size() == 1 ? first : first & (0x7FU >> sequence.size());
    for (const char c : sequence.substr(1)) code = code << 6 | (static_cast<std::uint8_t>(c) & 0x3FU);
    return code;
}

std::string encoded(char32_t code)
{
    const auto part = [code](int shift, std::uint32_t mark) { return static_cast<char>(mark | (code >> shift & 0x3FU)); };
    if (code < 0x80) return {static_cast<char>(code)};
    if (code < 0x800) return {static_cast<char>(0xC0U | code >> 6), part(0, 0x80)};
    if (code < 0x10000) return {static_cast<char>(0xE0U | code >> 12), part(6, 0x80), part(0, 0x80)};
    return {static_cast<char>(0xF0U | code >> 18), part(12, 0x80), part(6, 0x80), part(0, 0x80)};
}

/** The first character of the text, U+FFFD where that is not UTF-8. */
std::string_view firstCharacter(std::string_view text)
{
    if (text.empty()) return text;
    const std::size_t length = sequenceLength(text);
    return length > 0 ? text.substr(0, length) : kReplacement;
}

/** The capital of a Latin, Greek or Cyrillic letter, which are the scripts with small ones that names use. */
char32_t capitalOf(char32_t code)
{
    const auto within = [code](char32_t first, char32_t last) { return code >= first && code <= last; };
    const bool odd = code % 2 == 1;
    if (within(U'a', U'z') || (within(0xE0, 0xFE) && code != 0xF7)) return code - 0x20;
    if (code == 0xFF) return 0x178;
    if (code == 0x131) return U'I';
    if (within(0x139, 0x148) || within(0x179, 0x17E)) return odd ? code : code - 1;
    if (within(0x100, 0x137) || within(0x14A, 0x177) || within(0x218, 0x21B) || within(0x1E00, 0x1E95) || within(0x1EA0, 0x1EFF)) return odd ? code - 1 : code;
    if (code == 0x1A1 || code == 0x1B0) return code - 1;
    if ((within(0x3B1, 0x3C9) && code != 0x3C2) || within(0x430, 0x44F)) return code - 0x20;
    if (within(0x450, 0x45F)) return code - 0x50;
    return code;
}

/** The letters from U+00C0 to U+017F without their marks. */
constexpr std::string_view kLatinLetters =
    "AAAAAAACEEEEIIIIDNOOOOO#OUUUUY#S"
    "AAAAAAACEEEEIIIIDNOOOOO#OUUUUY#Y"
    "AAAAAACCCCCCCCDDDDEEEEEEEEEEGGGG"
    "GGGGHHHHIIIIIIIIIIIIJJKK#LLLLLLL"
    "LLLNNNNNN#NNOOOOOOOORRRRRRSSSSSS"
    "SSTTTTTTUUUUUUUUUUUUWWYYYZZZZZZS";
constexpr char32_t kFirstLatinLetter = 0xC0;

struct Letters
{
    char32_t first;
    char32_t last;
    char letter;
};
/** Those of Romanian and Vietnamese, which stand elsewhere. */
constexpr Letters kMoreLatinLetters[] = {
    {0x1A0, 0x1A1, 'O'}, {0x1AF, 0x1B0, 'U'}, {0x218, 0x219, 'S'}, {0x21A, 0x21B, 'T'}, {0x1E9E, 0x1E9E, 'S'}, {0x1EA0, 0x1EB7, 'A'},
    {0x1EB8, 0x1EC7, 'E'}, {0x1EC8, 0x1ECB, 'I'}, {0x1ECC, 0x1EE3, 'O'}, {0x1EE4, 0x1EF1, 'U'}, {0x1EF2, 0x1EF9, 'Y'},
};

} // namespace

std::string validUtf8(std::string_view text)
{
    std::string out;
    out.reserve(text.size());
    std::size_t valid = 0;
    while (valid < text.size()) {
        if (const std::size_t length = sequenceLength(text.substr(valid)); length > 0) {
            valid += length;
            continue;
        }
        out += text.substr(0, valid);
        out += kReplacement;
        text.remove_prefix(valid + 1);
        valid = 0;
    }
    out += text;
    return out;
}

std::size_t characterCount(std::string_view text)
{
    return static_cast<std::size_t>(std::ranges::count_if(text, [](char c) { return (static_cast<std::uint8_t>(c) & 0xC0) != 0x80; }));
}

std::u32string codePointsOf(std::string_view text)
{
    std::u32string codes;
    while (!text.empty()) {
        const std::string_view character = firstCharacter(text);
        codes += codePoint(character);
        text.remove_prefix(std::max<std::size_t>(1, sequenceLength(text)));
    }
    return codes;
}

std::string_view trimmed(std::string_view text)
{
    constexpr std::string_view kSpace = " \t\r\n\f\v";
    const std::size_t first = text.find_first_not_of(kSpace);
    if (first == std::string_view::npos) return {};
    return text.substr(first, text.find_last_not_of(kSpace) - first + 1);
}

std::string lowered(std::string_view text)
{
    return text | std::views::transform(lower) | std::ranges::to<std::string>();
}

std::string uppered(std::string_view text)
{
    return text | std::views::transform(upper) | std::ranges::to<std::string>();
}

bool equalsIgnoringCase(std::string_view left, std::string_view right)
{
    return std::ranges::equal(left, right, {}, lower, lower);
}

bool isCapital(char32_t letter)
{
    const bool isAccentedGreek = letter >= 0x386 && letter <= 0x38F && letter != 0x387;
    return isAccentedGreek || letter == 0x178 || letter == 0x1E9E
        || (capitalOf(letter) == letter && (capitalOf(letter + 0x20) == letter || capitalOf(letter + 1) == letter || capitalOf(letter + 0x50) == letter));
}

bool isSmall(char32_t letter)
{
    const bool isOtherGreek = (letter >= 0x3AC && letter <= 0x3CE) || letter == 0x390;
    return capitalOf(letter) != letter || letter == 0xDF || isOtherGreek;
}

bool isNumeral(char32_t sign)
{
    const auto within = [sign](char32_t first, char32_t last) { return sign >= first && sign <= last; };
    return within(U'0', U'9') || within(0xB2, 0xB3) || sign == 0xB9 || within(0xBC, 0xBE) || within(0x660, 0x669) || within(0x6F0, 0x6F9) || within(0x966, 0x96F)
        || within(0x2070, 0x2089) || within(0x2150, 0x2189) || within(0xFF10, 0xFF19);
}

std::string capitalized(std::string_view word)
{
    return uppered(word.substr(0, 1)) + std::string(word.substr(std::min<std::size_t>(1, word.size())));
}

std::string initialOf(std::string_view name)
{
    name = trimmed(name);
    const std::string_view first = firstCharacter(name);
    if (first.empty()) return {};
    std::string initial = encoded(capitalOf(codePoint(first)));
    // A letter and the mark over it may be two characters.
    for (std::string_view rest = name.substr(std::min(first.size(), name.size())); !rest.empty();) {
        const std::string_view next = firstCharacter(rest);
        if (const char32_t code = codePoint(next); code < 0x300 || code > 0x36F) break;
        initial += next;
        rest.remove_prefix(next.size());
    }
    return initial;
}

std::string indexLetterOf(std::string_view name)
{
    const std::string_view first = firstCharacter(trimmed(name));
    if (first.empty()) return "#";
    const char32_t code = codePoint(first);
    if (code < 0x80) return upper(first.front()) >= 'A' && upper(first.front()) <= 'Z' ? uppered(first) : "#";
    if (code >= kFirstLatinLetter && code < kFirstLatinLetter + kLatinLetters.size()) return {kLatinLetters[code - kFirstLatinLetter]};
    const auto found = std::ranges::find_if(kMoreLatinLetters, [code](const Letters &letters) { return code >= letters.first && code <= letters.last; });
    return found == std::ranges::end(kMoreLatinLetters) ? "#" : std::string(1, found->letter);
}

std::string_view beginning(std::string_view text, std::size_t bytes)
{
    while (bytes > 0 && bytes < text.size() && (static_cast<std::uint8_t>(text[bytes]) & 0xC0) == 0x80) --bytes;
    return text.substr(0, bytes);
}

std::optional<std::int64_t> wholeNumber(std::string_view text)
{
    std::int64_t number = 0;
    const auto [end, error] = std::from_chars(text.data(), text.data() + text.size(), number);
    const bool whole = !text.starts_with('-') && error == std::errc{} && end == text.data() + text.size();
    return whole ? std::optional(number) : std::nullopt;
}

std::vector<std::string_view> split(std::string_view text, char separator)
{
    std::vector<std::string_view> parts;
    for (;;) {
        const std::size_t end = text.find(separator);
        parts.push_back(text.substr(0, end));
        if (end == std::string_view::npos) return parts;
        text.remove_prefix(end + 1);
    }
}

std::string join(const std::vector<std::string> &parts, std::string_view separator)
{
    std::string out;
    for (const std::string &part : parts) {
        if (&part != &parts.front()) out += separator;
        out += part;
    }
    return out;
}

std::string joinPresent(const std::vector<std::string> &parts, std::string_view separator)
{
    std::vector<std::string> present;
    std::ranges::copy_if(parts, std::back_inserter(present), [](const std::string &part) { return !part.empty(); });
    return join(present, separator);
}

} // namespace baander::client
