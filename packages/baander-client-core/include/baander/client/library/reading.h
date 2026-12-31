#pragma once

#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/library/issue_label.h"

#include <expected>
#include <string>
#include <string_view>

namespace baander::client {

/** Why an issue with this IssueState cannot be read now, or an empty text when it can. */
std::string issueProblem(std::string_view state);
/** Whether the state can be another one soon, so that asking again makes sense. */
bool mayComeBack(std::string_view state);

/** Each adds what a page says about the row or the value to the server's members; the package's README lists them. */
void describeIssue(Json &issue, const DateWords &words);
void describePublication(Json &publication, const DateWords &words);
void describeReadingReview(Json &review, const DateWords &words);

/**
 * The issues under their years, `[{year, label, issues}]`, in the order they came. Those without a year come last, or first
 * where the list begins with the oldest.
 */
Json::Array issuesByYear(const Json::Array &issues, bool oldestFirst = false);

/**
 * The form that corrects the designation of an issue of this kind. `entered` has its fields as text; one that is missing is
 * as stored. The answer has the `inputs` in their order, each with `name`, `label` and `example`, the texts as `fields`, a
 * sentence for each wrong one in `problems`, in `changes` what differs from what is stored, null for a field that was
 * emptied, and whether it is `ready` to be saved.
 */
Json designationForm(IssueKind kind, const Json &stored, const Json &entered);
/** What a correction sends of that form, or what is wrong with it. */
std::expected<Json, Failure> designationChanges(IssueKind kind, const Json &stored, const Json &entered);

/**
 * The form that corrects a title. `entered` has its `title` as text and its `direction`; what is missing is as stored. The
 * answer has both as `fields`, the `directionChoices`, in `changes` what differs, and whether it is `ready` to be saved.
 */
Json titleForm(const Json &stored, const Json &entered);
std::expected<Json, Failure> titleChanges(const Json &stored, const Json &entered);

} // namespace baander::client
