#pragma once

#include "baander/client/base/json.h"

#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/**
 * How the member's device writes a date. The app takes it from the system, because the core knows the
 * names of the months in English only. The patterns are those of Unicode's locale data with the letters
 * `d`, `M`, `L` and `y`, and quoted text: `MMMM` is one of `months`, `LLLL` one of `monthsAlone`.
 */
struct DateWords
{
    DateWords();

    std::string day = "d MMMM y";
    std::string month = "LLLL y";
    /** January first, in the form that a date with a day has. */
    std::vector<std::string> months;
    /** The form of a month without a day, which is another one in some languages. */
    std::vector<std::string> monthsAlone;
    /** The form for a date with a day where there is little room, such as "Dec". */
    std::vector<std::string> shortMonths;
};

/**
 * What is missing in the object, or is no list of twelve names, stays English. A device that names the `months` only has no
 * short ones, so that no date mixes two languages.
 */
DateWords dateWordsOf(const Json &given);

/** The day `2026-12-17` in these words, such as "17 December 2026", or an empty text for anything else. */
std::string dayText(std::string_view day, const DateWords &words);
/** The same with the short form of the month, such as "17 Dec 2026". */
std::string shortDayText(std::string_view day, const DateWords &words);
/** The day without its year, such as "17 December", for one of the present year. */
std::string dayOfYearText(std::string_view day, const DateWords &words);

/** A comic is told apart from the others of its title by its number, and any other issue by its date. */
enum class IssueKind { Magazine, Comic };

/** `magazine` or `comic` */
const char *nameOf(IssueKind kind);
/** Any other name is that of a magazine. */
IssueKind issueKindOf(std::string_view name);

/** What is known of an issue. The date is `2026-12-17`, or `2027-01` when only the month is known. */
struct IssueDesignation
{
    std::string date;
    std::optional<std::int64_t> week;
    std::optional<std::int64_t> number;
    /** Of the week, the number or the date. */
    std::optional<std::int64_t> year;
    /** That of the story. */
    std::string name;
};

IssueDesignation readDesignation(const Json &json);

struct IssueLabel
{
    /**
     * The most precise of the day, the week, the month and the number, or the title when none is known. Of a comic the
     * number, the story, the date or the title, whichever is known first.
     */
    std::string name;
    /** What else is known, such as the number of an issue that is named by its date, or the story of a comic. */
    std::string caption;

    friend bool operator==(const IssueLabel &, const IssueLabel &) = default;
};

IssueLabel issueLabel(std::string_view title, IssueKind kind, const IssueDesignation &designation, const DateWords &words);
/** The title and the issue in one line, for a window's title, a file name or a screen reader. */
std::string issueFullName(std::string_view title, const IssueLabel &label);
/** The name that a saved file gets, with the ending `type`. It has no sign that a file system refuses, and no more than file systems take. */
std::string issueFileName(std::string_view fullName, std::string_view type);

} // namespace baander::client
