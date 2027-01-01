#include "baander/client/library/issue_label.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <string>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

IssueLabel label(const char *designation, const DateWords &words = {})
{
    return issueLabel("Harbour Weekly", IssueKind::Magazine, readDesignation(json(designation)), words);
}

IssueLabel comic(const char *designation, const DateWords &words = {})
{
    return issueLabel("Sample Tales", IssueKind::Comic, readDesignation(json(designation)), words);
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

TEST_CASE("a comic is named by its number, with the story beside it")
{
    CHECK(comic(R"({"date": "2019-03-06", "week": 10, "number": 12, "year": 2019, "name": "The Lighthouse"})") == IssueLabel{"No. 12, 2019", "The Lighthouse"});
    CHECK(comic(R"({"number": 12, "year": null, "name": null})") == IssueLabel{"No. 12", ""});
    CHECK(comic(R"({"number": 0, "year": 2019, "name": ""})") == IssueLabel{"No. 0, 2019", ""});
}

TEST_CASE("a comic without a number is named by its story, then by its date, then by its title")
{
    CHECK(comic(R"({"date": "2019-03-06", "year": 2019, "name": "12.5 The Lighthouse"})") == IssueLabel{"12.5 The Lighthouse", ""});
    CHECK(comic(R"({"date": "2019-03-06", "week": 10, "year": 2019})") == IssueLabel{"6 March 2019", ""});
    CHECK(comic(R"({"date": "2019-03", "year": 2019})", german()) == IssueLabel{"March 2019", ""});
    CHECK(comic(R"({"year": 2019})") == IssueLabel{"Sample Tales", ""});
}

TEST_CASE("the kind of an issue has a name, and an unknown one is that of a magazine")
{
    CHECK(issueKindOf("comic") == IssueKind::Comic);
    CHECK(issueKindOf("magazine") == IssueKind::Magazine);
    CHECK(issueKindOf("") == IssueKind::Magazine);
    CHECK(issueKindOf(nameOf(IssueKind::Comic)) == IssueKind::Comic);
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
    CHECK(issueFullName("Sample Tales", {"No. 12, 2019", "The Lighthouse"}) == "Sample Tales, No. 12, 2019");
}

TEST_CASE("the name of a file has no sign that a file system refuses, and an end")
{
    CHECK(issueFileName("Harbour Weekly, 17 December 2026", "pdf") == "Harbour Weekly, 17 December 2026.pdf");
    CHECK(issueFileName("Sample Tales, Who? \\ \"Me/You\": a*b <c|d>\n", "cbz") == "Sample Tales, Who- - -Me-You-- a-b -c-d--.cbz");
    CHECK(issueFileName("Sample Tales, " + std::string(300, 'a'), "cbr").size() == 204);
    // Two bytes for each character, none of which is cut in two.
    const std::string danish = issueFileName('a' + [] { std::string text; for (int i = 0; i < 150; ++i) text += "ø"; return text; }(), "cb7");
    CHECK(danish.size() == 203);
    CHECK(danish.ends_with("ø.cb7"));
}

TEST_CASE("a day of the present year goes without the year in any pattern")
{
    const auto written = [](const char *pattern) {
        DateWords words;
        words.day = pattern;
        return dayOfYearText("2026-12-24", words);
    };
    CHECK(written("d MMMM y") == "24 December");
    CHECK(written("d. MMMM y") == "24. December");
    CHECK(written("MMMM d, y") == "December 24");
    CHECK(written("d 'de' MMMM 'de' y") == "24 de December");
    CHECK(written("d MMMM y 'г'.") == "24 December");
    CHECK(written("y. MMMM d.") == "December 24.");
    CHECK(written("y年M月d日") == "12月24日");
    CHECK(written("d y MMMM") == "24 December");
    CHECK(written("y") == "2026");
    CHECK(dayOfYearText("no day", {}) == "");
}
