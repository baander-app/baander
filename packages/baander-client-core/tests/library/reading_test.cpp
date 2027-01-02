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

TEST_CASE("an issue and a title have the language of the title, or an empty text")
{
    CHECK(issue(R"({"page": null, "readAt": null})")["language"] == Json(""));
    Json row = json(R"({"publicId": "winter", "publication": {"publicId": "harbour", "title": "Harbour Weekly", "language": "da"}})");
    describeIssue(row, {});
    CHECK(row["language"] == Json("da"));
    row.member("publication").set("language", nullptr);
    describeIssue(row, {});
    CHECK(row["language"] == Json(""));

    Json title = json(R"({"publicId": "harbour", "title": "Harbour Weekly", "issueCount": 1, "language": null, "latestIssue": {"publicId": "winter", "publication": {"language": "no"}}})");
    describePublication(title, {});
    CHECK(title["language"] == Json(""));
    CHECK(title["latestIssue"]["language"] == Json("no"));
}

TEST_CASE("an issue says where its member stopped and what can be marked")
{
    const Json begun = issue(R"({"page": 12, "readAt": null})");
    CHECK(begun["name"] == Json("31 December 2026"));
    CHECK(begun["fullName"] == Json("Harbour Weekly, 31 December 2026"));
    CHECK(begun["progressText"] == Json("Page 12 of 64"));
    CHECK(begun["factsLine"] == Json("No. 53 · 64 pages · Page 12 of 64"));
    CHECK(begun["designationLine"] == Json("31 December 2026 · No. 53"));
    CHECK(begun["storyLine"] == Json("31 December 2026"));
    CHECK(begun["openText"] == Json("Continue"));
    CHECK(marks(begun) == Json::array({"Mark as read", "Mark as unread"}));

    const Json untouched = issue(R"({"page": null, "readAt": null})");
    CHECK(untouched["progressText"] == Json(""));
    CHECK(untouched["openText"] == Json("Read"));
    CHECK(marks(untouched) == Json::array({"Mark as read"}));

    const Json read = issue(R"({"page": null, "readAt": "2026-12-22T12:00:00Z"})");
    CHECK(read["isRead"] == Json(true));
    CHECK(read["openText"] == Json("Read again"));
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
    Json form = designationForm(IssueKind::Magazine, stored, Json());
    CHECK(form["fields"] == json(R"({"date": "2026-12-17", "week": "", "number": "51", "year": "2026"})"));
    CHECK(form["ready"] == Json(false));

    form = designationForm(IssueKind::Magazine, stored, json(R"({"date": " 2026-12 ", "number": "", "week": "50"})"));
    CHECK(form["changes"] == json(R"({"date": "2026-12", "number": null, "week": 50})"));
    CHECK(form["ready"] == Json(true));
}

TEST_CASE("the form says what is wrong with each field")
{
    const auto problems = [](const char *entered) { return designationForm(IssueKind::Magazine, Json(), json(entered))["problems"]; };
    CHECK(problems(R"({"date": "17.12.2026"})") == json(R"({"date": "Write the day as 2026-12-17, or the month as 2026-12."})"));
    CHECK(problems(R"({"date": "2026-13"})").size() == 1);
    CHECK(problems(R"({"date": "2026-12-32"})").size() == 1);
    CHECK(problems(R"({"week": "54"})") == json(R"({"week": "A week is a number from 1 to 53."})"));
    CHECK(problems(R"({"week": "0"})").size() == 1);
    CHECK(problems(R"({"number": "4a"})") == json(R"({"number": "Write the number in digits."})"));
    CHECK(problems(R"({"year": "26"})") == json(R"({"year": "Write the year in four digits."})"));
    CHECK(problems(R"({"date": "2026-12-31", "week": "53", "number": "0", "year": "2026"})").empty());

    const auto refused = designationChanges(IssueKind::Magazine, Json(), json(R"({"year": "26"})"));
    REQUIRE_FALSE(refused);
    CHECK(refused.error().message == "Write the year in four digits.");
}

TEST_CASE("the form of a magazine asks for the date first, and the one of a comic for the story and for no week")
{
    const auto inputs = [](IssueKind kind) {
        std::string names;
        const Json form = designationForm(kind, Json(), Json());
        for (const Json &input : form["inputs"].items()) names += input["name"].string() + ' ';
        return names;
    };
    CHECK(inputs(IssueKind::Magazine) == "date week number year ");
    CHECK(inputs(IssueKind::Comic) == "name number year date ");
    CHECK(designationForm(IssueKind::Comic, Json(), Json())["inputs"].at(3) == json(R"({"name": "date", "label": "Date", "example": "2026-12-17"})"));
}

TEST_CASE("the story of a comic stays a text, without the white space around it")
{
    const Json stored = designation(R"({"date": null, "week": null, "number": 12, "year": 2019, "name": "The Lighthouse"})");
    CHECK(designationForm(IssueKind::Comic, stored, Json())["fields"] == json(R"({"name": "The Lighthouse", "number": "12", "year": "2019", "date": ""})"));
    CHECK(designationForm(IssueKind::Comic, stored, json(R"({"name": " The Lighthouse  "})"))["ready"] == Json(false));

    const auto changes = [&stored](const char *entered) { return *designationChanges(IssueKind::Comic, stored, json(entered)); };
    CHECK(changes(R"({"name": " The Lighthouse keeper "})") == json(R"({"name": "The Lighthouse keeper"})"));
    CHECK(changes(R"({"name": "1984"})") == json(R"({"name": "1984"})"));
    CHECK(changes(R"({"name": "  ", "number": "13"})") == json(R"({"name": null, "number": 13})"));

    const auto refused = designationChanges(IssueKind::Comic, stored, Json::object({{"name", std::string(501, 'a')}}));
    REQUIRE_FALSE(refused);
    CHECK(refused.error().message == "A name has at most 500 characters.");
    CHECK(designationChanges(IssueKind::Comic, stored, Json::object({{"name", std::string(500, 'a')}})));
}

TEST_CASE("the form of a title sends its name, its direction or both, whichever was changed")
{
    const Json stored = json(R"({"publicId": "tales", "title": "Sample Tales", "rightToLeft": true})");
    Json form = titleForm(stored, Json());
    CHECK(form["fields"] == json(R"({"title": "Sample Tales", "direction": "rightToLeft"})"));
    CHECK(form["directionChoices"].at(0) == json(R"({"value": "leftToRight", "label": "Left to right"})"));
    CHECK(form["ready"] == Json(false));

    const auto changes = [&stored](const char *entered) { return *titleChanges(stored, json(entered)); };
    CHECK(changes(R"({"title": " Tales "})") == json(R"({"title": "Tales"})"));
    CHECK(changes(R"({"title": "Sample Tales", "direction": "leftToRight"})") == json(R"({"rightToLeft": false})"));
    CHECK(changes(R"({"title": "Tales", "direction": "leftToRight"})") == json(R"({"title": "Tales", "rightToLeft": false})"));

    CHECK(titleForm(stored, json(R"({"title": " ", "direction": "leftToRight"})"))["ready"] == Json(false));
    CHECK(titleChanges(stored, json(R"({"title": " ", "direction": "leftToRight"})")).error().message == "Enter a title.");
    CHECK(titleChanges(stored, json(R"({"title": "Sample Tales"})")).error().message == "Nothing was changed.");
}

TEST_CASE("a file to review has its reason in words")
{
    Json review = json(R"({"issue": {"publication": {"title": "Orbit"}, "designation": {"date": "2027-01"}}, "copy": {"path": "orbit.pdf"}, "reason": "no_issue_in_name"})");
    describeReadingReview(review, {});
    CHECK(review["reasonText"] == Json("No issue in the file name"));
    CHECK(review["issue"]["issueLine"] == Json("January 2027"));

    const auto reason = [](const char *code) {
        Json one = Json::object({{"reason", code}});
        describeReadingReview(one, {});
        return one["reasonText"].string();
    };
    CHECK(reason("unsupported") == "This server cannot open files of this kind");
    CHECK(reason("incomplete") == "Some of the file could not be read");
}

TEST_CASE("a comic has its number and its story where a magazine has its date")
{
    Json row = json(R"({
        "publication": {"publicId": "tales", "title": "Sample Tales", "rightToLeft": false}, "kind": "comic", "fileType": "cbz",
        "designation": {"date": "2019-03-06", "week": null, "number": 12, "year": 2019, "name": "The Lighthouse"},
        "state": "readable", "pageCount": 24, "reading": {"page": 3, "readAt": null}
    })");
    describeIssue(row, {});
    CHECK(row["name"] == Json("No. 12, 2019"));
    CHECK(row["caption"] == Json("The Lighthouse"));
    CHECK(row["designationLine"] == Json("No. 12, 2019 · The Lighthouse"));
    CHECK(row["storyLine"] == Json("No. 12, 2019 · The Lighthouse"));
    CHECK(row["factsLine"] == Json("The Lighthouse · 24 pages · Page 3 of 24"));
    CHECK(row["fullName"] == Json("Sample Tales, No. 12, 2019"));
    CHECK(row["fileName"] == Json("Sample Tales, No. 12, 2019.cbz"));

    Json title = Json::object({{"title", "Sample Tales"}, {"issueCount", 3}, {"unreadCount", 3}, {"latestIssue", row}});
    describePublication(title, {});
    CHECK(title["kind"] == Json("comic"));
    CHECK(title["newestLine"] == Json("No. 12, 2019"));
    title.set("latestIssue", Json());
    describePublication(title, {});
    CHECK(title["kind"] == Json("magazine"));
}
