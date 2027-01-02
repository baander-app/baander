#include "baander/client/library/reading.h"

#include "baander/client/admin/figures.h"
#include "baander/client/base/text.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/reader_view.h"

#include <algorithm>
#include <array>
#include <optional>
#include <span>
#include <utility>
#include <vector>

namespace baander::client {

namespace {

using Sentences = std::pair<std::string_view, std::string_view>;

constexpr auto kProblems = std::to_array<Sentences>({
    {"damaged", "Damaged file"},
    {"encrypted", "Protected by a password"},
    {"unsupported", "Not readable on this server"},
    {"unavailable", "File not available"},
});

constexpr auto kReviewReasons = std::to_array<Sentences>({
    {"no_issue_in_name", "No issue in the file name"},
    {"damaged", "File is damaged or too large"},
    {"encrypted", "File is protected by a password"},
    {"unsupported", "This server cannot open files of this kind"},
    {"incomplete", "Some of the file could not be read"},
});

template<std::size_t Count>
std::string sentenceFor(const std::array<Sentences, Count> &sentences, std::string_view code)
{
    const auto known = std::ranges::find(sentences, code, &Sentences::first);
    return known == sentences.end() ? std::string() : std::string(known->second);
}

/** Where the member stopped, or an empty text for an issue that is not begun or is read. */
std::string progressText(const Json &reading, const Json &pageCount)
{
    const auto page = reading["page"].maybeInteger();
    if (!page || !reading["readAt"].isNull()) return {};
    const std::string at = "Page " + std::to_string(*page);
    return pageCount.isNull() ? at : at + " of " + std::to_string(pageCount.integer());
}

/** An issue in progress can be marked both ways: as read, or as one that was not begun. */
Json readMarks(bool isRead, bool isBegun)
{
    const auto mark = [](const char *label, bool read) { return Json::object({{"label", label}, {"read", read}}); };
    Json marks = Json::array();
    if (!isRead) marks.append(mark("Mark as read", true));
    if (isRead || isBegun) marks.append(mark("Mark as unread", false));
    return marks;
}

/** The choice that marks all issues as read, with the question that comes first, or null when there is nothing to mark. */
Json readAll(std::int64_t unread, std::int64_t started)
{
    if (unread <= 0) return {};
    std::string lost;
    if (started > 0) {
        const std::string places = started < unread ? std::to_string(started) + " of them" : unread > 1 ? "all of them" : "it";
        lost = "You lose your place in " + places + ".";
    }
    return Json::object({
        {"label", "Mark all as read"},
        {"title", "Mark " + countText(unread, "issue", "issues") + " as read?"},
        {"message", lost},
        {"confirm", "Mark as read"},
    });
}

std::string pagesText(const Json &pageCount)
{
    return pageCount.isNull() ? std::string() : countText(pageCount.integer(), "page", "pages");
}

void describeCopies(Json &issue)
{
    if (!issue["copies"].isArray()) return;
    Json &copies = issue.member("copies");
    for (Json &copy : copies.mutableItems()) {
        const std::string size = bytesText(copy["size"].number());
        copy.set("factsText", copy["available"].boolean(true) ? size : size + ", not available");
        copy.set("separable", copies.size() > 1);
    }
    issue.set("copiesTitle", issue["copies"].size() == 1 ? "File" : "Copies");
}

/** A day, or a month without a day, of a year in four digits. */
bool isDate(const std::string &text)
{
    const auto parts = split(text, '-');
    if ((text.size() != 7 || parts.size() != 2) && (text.size() != 10 || parts.size() != 3)) return false;
    if (parts[0].size() != 4 || parts[1].size() != 2 || !wholeNumber(parts[0])) return false;
    const auto within = [](std::string_view number, std::int64_t most) {
        const auto value = wholeNumber(number);
        return value && *value >= 1 && *value <= most;
    };
    return within(parts[1], 12) && (parts.size() == 2 || within(parts[2], 31));
}

struct DesignationField
{
    const char *name;
    const char *label;
    /** How a value is written, where the label does not say it. */
    const char *example = "";
    /** Whether a text that is not empty is a value of the field. */
    bool (*takes)(const std::string &text);
    const char *problem;
    bool isNumber = false;
};

constexpr DesignationField kDate{
    .name = "date", .label = "Date", .example = "2026-12-17", .takes = isDate, .problem = "Write the day as 2026-12-17, or the month as 2026-12.",
};
constexpr DesignationField kWeek{
    .name = "week", .label = "Week",
    .takes = [](const std::string &text) { return wholeNumber(text).value_or(0) >= 1 && wholeNumber(text).value_or(0) <= 53; },
    .problem = "A week is a number from 1 to 53.", .isNumber = true,
};
constexpr DesignationField kNumber{
    .name = "number", .label = "Number", .takes = [](const std::string &text) { return wholeNumber(text).has_value(); },
    .problem = "Write the number in digits.", .isNumber = true,
};
constexpr DesignationField kYear{
    .name = "year", .label = "Year", .takes = [](const std::string &text) { return text.size() == 4 && wholeNumber(text); },
    .problem = "Write the year in four digits.", .isNumber = true,
};
/** The server refuses a longer one. */
constexpr std::size_t kLongestName = 500;
constexpr DesignationField kName{
    .name = "name", .label = "Name", .takes = [](const std::string &text) { return characterCount(text) <= kLongestName; },
    .problem = "A name has at most 500 characters.",
};

constexpr auto kMagazineFields = std::to_array({kDate, kWeek, kNumber, kYear});
constexpr auto kComicFields = std::to_array({kName, kNumber, kYear, kDate});

/** In the order of the form. */
std::span<const DesignationField> fieldsOf(IssueKind kind)
{
    return kind == IssueKind::Comic ? std::span(kComicFields) : std::span(kMagazineFields);
}

Json valueOf(const DesignationField &field, const std::string &text)
{
    if (text.empty()) return {};
    return field.isNumber ? Json(wholeNumber(text)) : Json(text);
}

} // namespace

std::string issueProblem(std::string_view state)
{
    return sentenceFor(kProblems, state);
}

bool mayComeBack(std::string_view state)
{
    return state == "unavailable";
}

void describeIssue(Json &issue, const DateWords &words)
{
    const std::string title = issue["publication"]["title"].string();
    const IssueKind kind = issueKindOf(issue["kind"].string());
    const IssueLabel label = issueLabel(title, kind, readDesignation(issue["designation"]), words);
    const Json &reading = issue["reading"];
    const bool isRead = !reading["readAt"].isNull();
    const std::string progress = progressText(reading, issue["pageCount"]);
    Json marks = readMarks(isRead, !reading["page"].isNull());
    issue.set("name", label.name);
    issue.set("caption", label.caption);
    issue.set("language", issue["publication"]["language"].string());
    issue.set("fullName", issueFullName(title, label));
    // Under a title it would only say the same again.
    const std::string line = label.name == title ? std::string() : label.name;
    issue.set("issueLine", line);
    issue.set("designationLine", dotted({line, label.caption}));
    issue.set("storyLine", kind == IssueKind::Comic ? issue["designationLine"] : Json(line));
    issue.set("problemText", issueProblem(issue["state"].string()));
    issue.set("isRead", isRead);
    issue.set("progressText", progress);
    issue.set("openText", !progress.empty() ? "Continue" : isRead ? "Read again" : "Read");
    issue.set("factsLine", dotted({label.caption, pagesText(issue["pageCount"]), progress}));
    issue.set("readMarks", std::move(marks));
    if (const auto type = issue["fileType"].maybeString()) issue.set("fileName", issueFileName(issue["fullName"].string(), *type));
    describeCopies(issue);
}

void describePublication(Json &publication, const DateWords &words)
{
    const std::int64_t issues = publication["issueCount"].integer();
    const std::int64_t unread = publication["unreadCount"].integer();
    const std::string count = countText(issues, "issue", "issues");
    const std::string unreadText = std::to_string(unread) + " unread";
    if (!publication["latestIssue"].isNull()) describeIssue(publication.member("latestIssue"), words);
    const Json latest = publication["latestIssue"];
    publication.set("issueCountText", count);
    publication.set("countsText", unread > 0 ? count + ", " + unreadText : count);
    publication.set("unreadText", issues > 1 && unread > 0 ? unreadText : std::string());
    publication.set("isRead", !latest.isNull() && unread == 0);
    publication.set("newestLine", latest["issueLine"].string());
    publication.set("language", publication["language"].string());
    publication.set("kind", nameOf(issueKindOf(latest["kind"].string())));
    publication.set("readAll", readAll(unread, publication["startedCount"].integer()));
    // A love that was changed here comes as `favorite` alone, as for a song or a movie.
    const bool isLoved = publication["favorite"].boolean(publication["loved"].boolean());
    publication.set("favorite", isLoved).set("loved", isLoved);
    // A title with one issue opens that one.
    publication.set("opensIssueId", issues == 1 ? latest["publicId"].string() : std::string());
}

void describeReadingReview(Json &review, const DateWords &words)
{
    describeIssue(review.member("issue"), words);
    review.set("reasonText", sentenceFor(kReviewReasons, review["reason"].string()));
}

Json::Array issuesByYear(const Json::Array &issues, bool oldestFirst)
{
    Json::Array years;
    const auto yearOf = [](const Json &group) { return group["year"]; };
    for (const Json &issue : issues) {
        const Json &year = issue["designation"]["year"];
        auto group = std::ranges::find(years, year, yearOf);
        if (group == years.end()) {
            years.push_back(Json::object({{"year", year}, {"label", asText(year)}, {"issues", Json::array()}}));
            group = std::prev(years.end());
        }
        group->member("issues").append(issue);
    }
    const auto undated = std::ranges::find(years, Json(), yearOf);
    if (undated == years.end() || years.size() == 1) return years;
    undated->set("label", "Without a year");
    if (oldestFirst) std::rotate(years.begin(), undated, std::next(undated));
    else std::rotate(undated, std::next(undated), years.end());
    return years;
}

Json designationForm(IssueKind kind, const Json &stored, const Json &entered)
{
    Json inputs = Json::array();
    Json fields = Json::object();
    Json problems = Json::object();
    Json changes = Json::object();
    for (const DesignationField &field : fieldsOf(kind)) {
        inputs.append(Json::object({{"name", field.name}, {"label", field.label}, {"example", field.example}}));
        const std::string before = asText(stored[field.name]);
        const std::string text = entered.contains(field.name) ? std::string(trimmed(entered[field.name].string())) : before;
        fields.set(field.name, text);
        if (!text.empty() && !field.takes(text)) problems.set(field.name, field.problem);
        else if (text != before) changes.set(field.name, valueOf(field, text));
    }
    const bool ready = problems.empty() && !changes.empty();
    return Json::object({
        {"inputs", std::move(inputs)}, {"fields", std::move(fields)}, {"problems", std::move(problems)}, {"changes", std::move(changes)}, {"ready", ready}});
}

std::expected<Json, Failure> designationChanges(IssueKind kind, const Json &stored, const Json &entered)
{
    const Json form = designationForm(kind, stored, entered);
    for (const DesignationField &field : fieldsOf(kind)) {
        if (const auto problem = form["problems"][field.name].maybeString()) return refused("invalid_designation", *problem);
    }
    return form["changes"];
}

Json titleForm(const Json &stored, const Json &entered)
{
    const std::string title = entered.contains("title") ? std::string(trimmed(entered["title"].string())) : stored["title"].string();
    const ReadingDirection direction = readingDirectionOf(entered["direction"].string()).value_or(directionOf(stored));
    Json changes = Json::object();
    if (title != stored["title"].string()) changes.set("title", title);
    if (direction != directionOf(stored)) changes.set("rightToLeft", direction == ReadingDirection::RightToLeft);
    const bool ready = !title.empty() && !changes.empty();
    return Json::object({
        {"fields", Json::object({{"title", title}, {"direction", nameOf(direction)}})},
        {"directionChoices", directionChoices()},
        {"changes", std::move(changes)},
        {"ready", ready},
    });
}

std::expected<Json, Failure> titleChanges(const Json &stored, const Json &entered)
{
    const Json form = titleForm(stored, entered);
    if (form["fields"]["title"].string().empty()) return refused("title_missing", "Enter a title.");
    if (form["changes"].empty()) return refused("nothing_changed", "Nothing was changed.");
    return form["changes"];
}

} // namespace baander::client
