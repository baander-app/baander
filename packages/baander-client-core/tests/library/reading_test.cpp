#include "baander/client/library/reading.h"

#include "support/print.h"

#include <doctest/doctest.h>

using namespace baander::client;

namespace {

Json json(const char *text) { return *Json::parse(text); }

Json issue(const char *reading, const char *state = "readable")
{
    Json row = json(R"({
        "publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly"},
        "designation": {"date": "2026-12-31", "week": null, "number": 53, "year": 2026}, "pageCount": 64
    })");
    row.set("reading", json(reading)).set("state", state);
    describeIssue(row, {});
    return row;
}

Json marks(const Json &row)
{
    Json labels = Json::array();
    for (const Json &mark : row["readMarks"].items()) labels.append(mark["label"]);
    return labels;
}

Json designation(const char *text) { return json(text); }

} // namespace

TEST_CASE("an issue says where its member stopped and what can be marked")
{
    const Json begun = issue(R"({"page": 12, "readAt": null})");
    CHECK(begun["name"] == Json("31 December 2026"));
    CHECK(begun["fullName"] == Json("Harbour Weekly, 31 December 2026"));
    CHECK(begun["progressText"] == Json("Page 12 of 64"));
    CHECK(begun["factsLine"] == Json("No. 53 · 64 pages · Page 12 of 64"));
    CHECK(begun["designationLine"] == Json("31 December 2026 · No. 53"));
    CHECK(begun["openText"] == Json("Continue"));
    CHECK(marks(begun) == Json::array({"Mark as read", "Mark as unread"}));

    const Json untouched = issue(R"({"page": null, "readAt": null})");
    CHECK(untouched["progressText"] == Json(""));
    CHECK(untouched["openText"] == Json("Open"));
    CHECK(marks(untouched) == Json::array({"Mark as read"}));

    const Json read = issue(R"({"page": null, "readAt": "2026-12-22T12:00:00Z"})");
    CHECK(read["isRead"] == Json(true));
    CHECK(marks(read) == Json::array({"Mark as unread"}));
}

TEST_CASE("each reason why an issue cannot be opened has its words")
{
    const auto problem = [](const char *state) { return issue(R"({"page": null, "readAt": null})", state)["problemText"].string(); };
    CHECK(problem("readable").empty());
    CHECK(problem("damaged") == "Damaged file");
    CHECK(problem("encrypted") == "Protected by a password");
    CHECK(problem("unsupported") == "Not readable on this server");
    CHECK(problem("unavailable") == "File not available");
    CHECK(mayComeBack("unavailable"));
    CHECK_FALSE(mayComeBack("damaged"));
}

TEST_CASE("an issue without anything in its name does not repeat its title")
{
    Json row = json(R"({"publication": {"title": "Garden Almanac"}, "designation": {}, "state": "readable", "pageCount": null, "reading": {"page": 3}})");
    describeIssue(row, {});
    CHECK(row["name"] == Json("Garden Almanac"));
    CHECK(row["issueLine"] == Json(""));
    CHECK(row["fullName"] == Json("Garden Almanac"));
    CHECK(row["factsLine"] == Json("Page 3"));
}

TEST_CASE("an administrator sees the copies of an issue, and separates one only from another")
{
    Json row = json(R"({"publication": {"title": "Orbit"}, "copies": [
        {"publicId": "a", "path": "orbit.pdf", "size": 48234496, "available": true},
        {"publicId": "b", "path": "orbit copy.pdf", "size": 91331000, "available": false}
    ]})");
    describeIssue(row, {});
    CHECK(row["copiesTitle"] == Json("Copies"));
    CHECK(row["copies"].at(0)["factsText"] == Json("46.0 MB"));
    CHECK(row["copies"].at(1)["factsText"] == Json("87.1 MB, not available"));
    CHECK(row["copies"].at(1)["separable"] == Json(true));

    row = json(R"({"copies": [{"publicId": "a", "size": 1, "available": true}]})");
    describeIssue(row, {});
    CHECK(row["copiesTitle"] == Json("File"));
    CHECK(row["copies"].at(0)["separable"] == Json(false));
}

TEST_CASE("a title says how many issues it has and how many are unread")
{
    Json title = json(R"({"title": "Harbour Weekly", "issueCount": 46, "unreadCount": 43, "latestIssue": {
        "publicId": "new", "publication": {"title": "Harbour Weekly"}, "designation": {"date": "2027-01-07"}}})");
    describePublication(title, {});
    CHECK(title["countsText"] == Json("46 issues, 43 unread"));
    CHECK(title["unreadText"] == Json("43 unread"));
    CHECK(title["newestLine"] == Json("7 January 2027"));
    CHECK(title["opensIssueId"] == Json(""));
    CHECK(title["isRead"] == Json(false));

    title = json(R"({"title": "Garden Almanac", "issueCount": 1, "unreadCount": 0, "latestIssue": {
        "publicId": "only", "publication": {"title": "Garden Almanac"}, "designation": {}}})");
    describePublication(title, {});
    CHECK(title["countsText"] == Json("1 issue"));
    CHECK(title["unreadText"] == Json(""));
    CHECK(title["newestLine"] == Json(""));
    CHECK(title["opensIssueId"] == Json("only"));
    CHECK(title["isRead"] == Json(true));
}

TEST_CASE("the question before all issues of a title are marked as read says what goes")
{
    const auto question = [](int unread, int started) {
        Json title = Json::object({{"title", "Harbour Weekly"}, {"issueCount", 60}, {"unreadCount", unread}, {"startedCount", started}});
        describePublication(title, {});
        const Json choice = title["readAll"];
        return choice.isNull() ? std::string("none") : choice["title"].string() + ' ' + choice["message"].string();
    };
    CHECK(question(48, 3) == "Mark 48 issues as read? You lose your place in 3 of them.");
    CHECK(question(48, 0) == "Mark 48 issues as read? ");
    CHECK(question(2, 2) == "Mark 2 issues as read? You lose your place in all of them.");
    CHECK(question(1, 1) == "Mark 1 issue as read? You lose your place in it.");
    CHECK(question(0, 0) == "none");
}

TEST_CASE("a title is loved as the server says, until a change that was made here")
{
    Json title = json(R"({"title": "Harbour Weekly", "loved": true})");
    describePublication(title, {});
    CHECK(title["favorite"] == Json(true));
    title.set("favorite", false);
    describePublication(title, {});
    CHECK(title["favorite"] == Json(false));
    CHECK(title["loved"] == Json(false));
}

TEST_CASE("the issues stand under their years, those without one at the end, or first where the oldest are")
{
    const auto of = [](const char *id, const Json &year) { return Json::object({{"publicId", id}, {"designation", Json::object({{"year", year}})}}); };
    const Json::Array years = issuesByYear({of("a", 2027), of("x", nullptr), of("b", 2026), of("c", 2026)});
    REQUIRE(years.size() == 3);
    CHECK(years[0]["label"] == Json("2027"));
    CHECK(years[1]["label"] == Json("2026"));
    CHECK(years[1]["issues"].size() == 2);
    CHECK(years[2]["label"] == Json("Without a year"));

    const Json::Array rising = issuesByYear({of("b", 2026), of("x", nullptr), of("a", 2027)}, true);
    REQUIRE(rising.size() == 3);
    CHECK(rising[0]["label"] == Json("Without a year"));
    CHECK(rising[1]["label"] == Json("2026"));
    CHECK(rising[2]["label"] == Json("2027"));

    const Json::Array undated = issuesByYear({of("x", nullptr)});
    REQUIRE(undated.size() == 1);
    CHECK(undated[0]["label"] == Json(""));
    CHECK(issuesByYear({}).empty());
}

TEST_CASE("the form of a designation sends what was changed, and null for what was emptied")
{
    const Json stored = designation(R"({"date": "2026-12-17", "week": null, "number": 51, "year": 2026})");
    Json form = designationForm(stored, Json());
    CHECK(form["fields"] == json(R"({"date": "2026-12-17", "week": "", "number": "51", "year": "2026"})"));
    CHECK(form["ready"] == Json(false));

    form = designationForm(stored, json(R"({"date": " 2026-12 ", "number": "", "week": "50"})"));
    CHECK(form["changes"] == json(R"({"date": "2026-12", "number": null, "week": 50})"));
    CHECK(form["ready"] == Json(true));
}

TEST_CASE("the form says what is wrong with each field")
{
    const auto problems = [](const char *entered) { return designationForm(Json(), json(entered))["problems"]; };
    CHECK(problems(R"({"date": "17.12.2026"})") == json(R"({"date": "Write the day as 2026-12-17, or the month as 2026-12."})"));
    CHECK(problems(R"({"date": "2026-13"})").size() == 1);
    CHECK(problems(R"({"date": "2026-12-32"})").size() == 1);
    CHECK(problems(R"({"week": "54"})") == json(R"({"week": "A week is a number from 1 to 53."})"));
    CHECK(problems(R"({"week": "0"})").size() == 1);
    CHECK(problems(R"({"number": "4a"})") == json(R"({"number": "Write the number in digits."})"));
    CHECK(problems(R"({"year": "26"})") == json(R"({"year": "Write the year in four digits."})"));
    CHECK(problems(R"({"date": "2026-12-31", "week": "53", "number": "0", "year": "2026"})").empty());

    const auto refused = designationChanges(Json(), json(R"({"year": "26"})"));
    REQUIRE_FALSE(refused);
    CHECK(refused.error().message == "Write the year in four digits.");
}

TEST_CASE("a file to review has its reason in words")
{
    Json review = json(R"({"issue": {"publication": {"title": "Orbit"}, "designation": {"date": "2027-01"}}, "copy": {"path": "orbit.pdf"}, "reason": "no_issue_in_name"})");
    describeReadingReview(review, {});
    CHECK(review["reasonText"] == Json("No issue in the file name"));
    CHECK(review["issue"]["issueLine"] == Json("January 2027"));
}
