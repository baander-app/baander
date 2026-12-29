#include "baander/client/library/issue_label.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

IssueLabel label(const char *designation, const DateWords &words = {})
{
    return issueLabel("Harbour Weekly", readDesignation(json(designation)), words);
}

/** German names in German patterns, as an app reads them from its system. */
DateWords german()
{
    return dateWordsOf(json(R"({
        "day": "d. MMMM y", "month": "LLLL y",
        "months": ["Januar", "Februar", "März", "April", "Mai", "Juni", "Juli", "August", "September", "Oktober", "November", "Dezember"]
    })"));
}

} // namespace

TEST_CASE("an issue is named by the most precise of what is known")
{
    CHECK(label(R"({"date": "2026-12-17", "week": 51, "number": 51, "year": 2026})") == IssueLabel{"17 December 2026", "No. 51"});
    CHECK(label(R"({"date": "2026-12-17", "week": 51, "number": null, "year": 2026})") == IssueLabel{"17 December 2026", "Week 51"});
    CHECK(label(R"({"date": "2026-12", "week": 52, "number": 4, "year": 2026})") == IssueLabel{"Week 52, 2026", "No. 4"});
    CHECK(label(R"({"date": "2027-01", "week": null, "number": 3, "year": 2027})") == IssueLabel{"January 2027", "No. 3"});
    CHECK(label(R"({"date": null, "week": null, "number": 1281, "year": null})") == IssueLabel{"No. 1281", ""});
    CHECK(label(R"({"date": null, "week": null, "number": 4, "year": 2026})") == IssueLabel{"No. 4, 2026", ""});
    CHECK(label(R"({"date": null, "week": null, "number": null, "year": 2026})") == IssueLabel{"Harbour Weekly", ""});
}

TEST_CASE("a date is written as the device writes it")
{
    CHECK(label(R"({"date": "2026-03-05"})", german()).name == "5. März 2026");
    CHECK(label(R"({"date": "2027-03"})", german()).name == "March 2027");

    DateWords words = german();
    words.monthsAlone = words.months;
    CHECK(label(R"({"date": "2027-03"})", words).name == "März 2027");

    words.day = "y'年'M'月'd'日'";
    words.month = "y'年'M'月'";
    CHECK(label(R"({"date": "2026-12-07"})", words).name == "2026年12月7日");
    CHECK(label(R"({"date": "2026-12"})", words).name == "2026年12月");

    words.day = "d 'de' MMMM 'd''Any' yy, dd.MM.yyyy";
    CHECK(label(R"({"date": "2026-04-07"})", words).name == "7 de April d'Any 26, 07.04.2026");
}

TEST_CASE("the words for dates stay English where the app gives none")
{
    CHECK(label(R"({"date": "2026-12-17"})", dateWordsOf({})).name == "17 December 2026");
    CHECK(label(R"({"date": "2026-12-17"})", dateWordsOf(json(R"({"months": ["Januar"]})"))).name == "17 December 2026");
}

TEST_CASE("the full name has the title and the issue")
{
    CHECK(issueFullName("Harbour Weekly", {"17 December 2026", "No. 51"}) == "Harbour Weekly, 17 December 2026");
    CHECK(issueFullName("Garden Almanac", {"Garden Almanac", ""}) == "Garden Almanac");
}
