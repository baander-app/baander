#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/issue_label.h"
#include "baander/client/library/page_spreads.h"

#include <cstddef>
#include <cstdint>
#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What to say of a search for words on the pages when the server gives no reason. */
inline constexpr const char *kPagesNotSearched = "The pages could not be searched.";

/** What a person entered as the server takes it: without white space around it, and at most its first 200 characters. */
std::string searchedWords(std::string_view entered);
/** How many terms the server reads in a search: single words, and words in quotation marks as one. */
std::size_t searchTerms(std::string_view searched);
/** The words of a passage as somebody would enter them for a search: in one line. */
std::string searchedPassage(std::string_view passage);

/** How many pages were found, in how many `issues` if that is given, or how many of them are shown when there are more. */
std::string foundPagesText(std::int64_t total, std::int64_t shown, std::optional<std::int64_t> issues = {});

/** Adds to the pages found in all issues what a screen says of them; the package's README lists it. */
void describeFoundIssues(Json &found, const DateWords &words);

/** The words that are looked for on the pages of one issue, and the pages that have them. */
class IssueSearch
{
public:
    /** The first two have to outlive it. */
    IssueSearch(Loop &loop, ApiClient &api, std::string issueId);

    /** Without words nothing is looked for. The same words are asked for again, because the server may have recognized more pages. */
    void find(std::string_view entered);
    /** What was looked for last, as the server takes it. */
    const std::string &words() const { return words_; }
    /** The pages that have them, in the order of the issue. */
    std::vector<int> pages() const;
    /** What there is to draw, with the entries of the `shown` pages marked, and the `chosen` one or none for 0; the package's README describes it. */
    Json state(bool hasText, const Spread &shown, int chosen) const;
    Signal<> changed;

private:
    void answered(const ApiAnswer &answer);

    Loop &loop_;
    ApiClient &api_;
    std::string issueId_;
    std::string words_;
    bool asking_ = false;
    std::optional<Failure> failure_;
    /** `pages` and `message`, or null without an answer. */
    Json found_;
    Connection request_;
    Scope scope_;
};

} // namespace baander::client
