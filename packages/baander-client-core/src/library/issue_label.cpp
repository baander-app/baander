#include "baander/client/library/issue_label.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <cstddef>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kMonths = 12;
/** Without its ending. File systems take 255 bytes. */
constexpr std::size_t kLongestFileName = 200;

std::vector<std::string> englishMonths()
{
    return {"January", "February", "March", "April", "May", "June", "July", "August", "September", "October", "November", "December"};
}

std::vector<std::string> shortEnglishMonths()
{
    return {"Jan", "Feb", "Mar", "Apr", "May", "Jun", "Jul", "Aug", "Sep", "Oct", "Nov", "Dec"};
}

struct KnownDate
{
    std::int64_t year = 0;
    std::size_t month = 1;
    std::optional<std::int64_t> day;
};

std::optional<KnownDate> readDate(std::string_view text)
{
    const auto parts = split(text, '-');
    if (parts.size() != 2 && parts.size() != 3) return std::nullopt;
    const auto year = wholeNumber(parts[0]);
    const auto month = wholeNumber(parts[1]);
    const auto day = parts.size() == 3 ? wholeNumber(parts[2]) : std::nullopt;
    if (!year || !month || *month < 1 || *month > static_cast<std::int64_t>(kMonths)) return std::nullopt;
    if (parts.size() == 3 && !day) return std::nullopt;
    return KnownDate{.year = *year, .month = static_cast<std::size_t>(*month), .day = day};
}

std::string padded(std::int64_t number, std::size_t digits)
{
    const std::string text = std::to_string(number);
    return text.size() >= digits ? text : std::string(digits - text.size(), '0') + text;
}

std::string monthText(std::size_t month, std::size_t letters, const std::vector<std::string> &names)
{
    return letters > 2 ? names[month - 1] : padded(static_cast<std::int64_t>(month), letters);
}

std::string fieldText(char letter, std::size_t letters, const KnownDate &date, const DateWords &words)
{
    switch (letter) {
    case 'd': return padded(date.day.value_or(1), letters);
    case 'M': return monthText(date.month, letters, words.months);
    case 'L': return monthText(date.month, letters, words.monthsAlone);
    case 'y': return letters == 2 ? padded(date.year % 100, 2) : padded(date.year, letters);
    default: return {};
    }
}

/** Reads what stands between the quote at `place` and the next single one, and moves behind that. Two quotes are one. */
std::string quoted(std::string_view pattern, std::size_t &place)
{
    if (pattern.substr(place).starts_with("''")) {
        place += 2;
        return "'";
    }
    std::string text;
    for (++place; place < pattern.size(); ++place) {
        if (pattern[place] == '\'' && !pattern.substr(place).starts_with("''")) break;
        text += pattern[place];
        if (pattern[place] == '\'') ++place;
    }
    ++place;
    return text;
}

bool isField(char letter)
{
    return (letter >= 'a' && letter <= 'z') || (letter >= 'A' && letter <= 'Z');
}

std::size_t endOfField(std::string_view pattern, std::size_t place)
{
    return std::min(pattern.find_first_not_of(pattern[place], place), pattern.size());
}

struct PatternField
{
    char letter = 0;
    std::size_t begin = 0;
    std::size_t end = 0;
};

std::vector<PatternField> fieldsOf(std::string_view pattern)
{
    std::vector<PatternField> fields;
    for (std::size_t place = 0; place < pattern.size();) {
        if (pattern[place] == '\'') {
            quoted(pattern, place);
        } else if (isField(pattern[place])) {
            fields.push_back({.letter = pattern[place], .begin = place, .end = endOfField(pattern, place)});
            place = fields.back().end;
        } else {
            ++place;
        }
    }
    return fields;
}

/** Drops the year with what parts it from the field beside it: `d MMMM y` leaves `d MMMM`, and `MMMM d, y` leaves `MMMM d`. */
std::string withoutYear(std::string_view pattern)
{
    const std::vector<PatternField> fields = fieldsOf(pattern);
    const auto year = std::ranges::find(fields, 'y', &PatternField::letter);
    if (year == fields.end() || fields.size() == 1) return std::string(pattern);
    const auto next = std::next(year);
    if (year == fields.begin()) return std::string(pattern.substr(next->begin));
    const std::size_t rest = next == fields.end() ? pattern.size() : year->end;
    return std::string(pattern.substr(0, std::prev(year)->end)) + std::string(pattern.substr(rest));
}

std::string written(std::string_view pattern, const KnownDate &date, const DateWords &words)
{
    std::string text;
    for (std::size_t place = 0; place < pattern.size();) {
        const char letter = pattern[place];
        if (letter == '\'') {
            text += quoted(pattern, place);
        } else if (isField(letter)) {
            const std::size_t end = endOfField(pattern, place);
            text += fieldText(letter, end - place, date, words);
            place = end;
        } else {
            text += letter;
            ++place;
        }
    }
    return text;
}

/** The month of the date, with its day where that is known. */
std::string dateText(const KnownDate &date, const DateWords &words)
{
    return written(date.day ? words.day : words.month, date, words);
}

IssueLabel comicLabel(std::string_view title, const std::string &number, const IssueDesignation &designation, const DateWords &words)
{
    if (!number.empty()) return {.name = number, .caption = designation.name};
    if (!designation.name.empty()) return {.name = designation.name, .caption = {}};
    const auto date = readDate(designation.date);
    return {.name = date ? dateText(*date, words) : std::string(title), .caption = {}};
}

} // namespace

DateWords::DateWords() : months(englishMonths()), monthsAlone(englishMonths()), shortMonths(shortEnglishMonths()) {}

DateWords dateWordsOf(const Json &given)
{
    DateWords words;
    words.day = given["day"].string(words.day);
    words.month = given["month"].string(words.month);
    if (auto months = textsOf(given["months"]); months.size() == kMonths) {
        words.months = std::move(months);
        words.shortMonths = words.months;
    }
    if (auto months = textsOf(given["shortMonths"]); months.size() == kMonths) words.shortMonths = std::move(months);
    if (auto months = textsOf(given["monthsAlone"]); months.size() == kMonths) words.monthsAlone = std::move(months);
    return words;
}

std::string dayText(std::string_view day, const DateWords &words)
{
    const auto date = readDate(day);
    return date && date->day ? written(words.day, *date, words) : std::string();
}

std::string shortDayText(std::string_view day, const DateWords &words)
{
    DateWords shorter = words;
    shorter.months = words.shortMonths;
    return dayText(day, shorter);
}

std::string dayOfYearText(std::string_view day, const DateWords &words)
{
    DateWords shorter = words;
    shorter.day = withoutYear(words.day);
    return dayText(day, shorter);
}

const char *nameOf(IssueKind kind)
{
    return kind == IssueKind::Comic ? "comic" : "magazine";
}

IssueKind issueKindOf(std::string_view name)
{
    return name == nameOf(IssueKind::Comic) ? IssueKind::Comic : IssueKind::Magazine;
}

IssueDesignation readDesignation(const Json &json)
{
    return {
        .date = json["date"].string(),
        .week = json["week"].maybeInteger(),
        .number = json["number"].maybeInteger(),
        .year = json["year"].maybeInteger(),
        .name = json["name"].string(),
    };
}

IssueLabel issueLabel(std::string_view title, IssueKind kind, const IssueDesignation &designation, const DateWords &words)
{
    const auto part = [](const char *word, const std::optional<std::int64_t> &value) {
        return value ? word + std::to_string(*value) : std::string();
    };
    const auto ofYear = [&year = designation.year](const std::string &text) {
        return year ? text + ", " + std::to_string(*year) : text;
    };
    const std::string week = part("Week ", designation.week);
    const std::string number = part("No. ", designation.number);
    if (kind == IssueKind::Comic) return comicLabel(title, number.empty() ? number : ofYear(number), designation, words);
    const auto date = readDate(designation.date);
    if (date && date->day) return {.name = dateText(*date, words), .caption = number.empty() ? week : number};
    if (!week.empty()) return {.name = ofYear(week), .caption = number};
    if (date) return {.name = dateText(*date, words), .caption = number};
    if (!number.empty()) return {.name = ofYear(number), .caption = {}};
    return {.name = std::string(title), .caption = {}};
}

std::string issueFullName(std::string_view title, const IssueLabel &label)
{
    return label.name == title ? label.name : std::string(title) + ", " + label.name;
}

std::string issueFileName(std::string_view fullName, std::string_view type)
{
    std::string name(fullName);
    // A slash would lead into another folder, and the other signs are refused by some systems.
    constexpr std::string_view kRefused = R"(\/:*?"<>|)";
    std::ranges::replace_if(name, [kRefused](char sign) { return kRefused.contains(sign) || (sign >= 0 && sign < ' '); }, '-');
    return std::string(trimmed(beginning(name, kLongestFileName))) + '.' + std::string(type);
}

} // namespace baander::client
