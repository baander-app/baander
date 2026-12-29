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
};

/** What is missing in the object, or is no list of twelve names, stays English. */
DateWords dateWordsOf(const Json &given);

/** What is known of an issue. The date is `2026-12-17`, or `2027-01` when only the month is known. */
struct IssueDesignation
{
    std::string date;
    std::optional<std::int64_t> week;
    std::optional<std::int64_t> number;
    /** Of the week, the number or the date. */
    std::optional<std::int64_t> year;
};

IssueDesignation readDesignation(const Json &json);

struct IssueLabel
{
    /** The most precise of the day, the week, the month and the number, or the title when none is known. */
    std::string name;
    /** What else is known, such as the number of an issue that is named by its date. */
    std::string caption;

    friend bool operator==(const IssueLabel &, const IssueLabel &) = default;
};

IssueLabel issueLabel(std::string_view title, const IssueDesignation &designation, const DateWords &words);
/** The title and the issue in one line, for a window's title, a file name or a screen reader. */
std::string issueFullName(std::string_view title, const IssueLabel &label);

} // namespace baander::client
