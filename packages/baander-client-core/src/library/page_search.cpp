#include "baander/client/library/page_search.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/base/text.h"
#include "baander/client/base/url.h"
#include "baander/client/library/media_facts.h"
#include "baander/client/library/reading.h"

#include <algorithm>
#include <array>
#include <iterator>
#include <utility>

namespace baander::client {

namespace {

/** The server refuses a longer search. */
constexpr std::size_t kLongestSearch = 200;
constexpr std::size_t kLongestCharacter = 4;

/** The signs, spaces and punctuation between words, outside of ASCII. */
constexpr auto kBetweenWords = std::to_array<std::pair<char32_t, char32_t>>({
    {0x80, 0xA9}, {0xAB, 0xB1}, {0xB4, 0xB4}, {0xB6, 0xB8}, {0xBB, 0xBB}, {0xBF, 0xBF}, {0xD7, 0xD7}, {0xF7, 0xF7}, {0x2000, 0x206F},
    {0x20A0, 0x20CF}, {0x2190, 0x245F}, {0x2500, 0x2BFF}, {0x2E00, 0x2E7F}, {0x3000, 0x3004}, {0x3008, 0x3020}, {0x30FB, 0x30FB},
    {0xFF00, 0xFF0F}, {0xFF1A, 0xFF20}, {0xFF3B, 0xFF40}, {0xFF5B, 0xFF65}, {0xFFFD, 0xFFFD},
});
constexpr std::u32string_view kQuotationMarks = U"\"“”„‟«»";

bool isOfWord(char32_t code)
{
    if (code < 0x80) return (code >= U'0' && code <= U'9') || (code >= U'a' && code <= U'z') || (code >= U'A' && code <= U'Z');
    return std::ranges::none_of(kBetweenWords, [code](const auto &range) { return code >= range.first && code <= range.second; });
}

void describeFoundPages(Json &pages)
{
    if (!pages.isArray()) pages = Json::array();
    for (Json &page : pages.mutableItems()) page.set("pageText", "Page " + std::to_string(page["page"].integer()));
}

} // namespace

std::string searchedWords(std::string_view entered)
{
    std::string_view words = beginning(trimmed(entered), kLongestSearch * kLongestCharacter);
    while (characterCount(words) > kLongestSearch) words = beginning(words, words.size() - 1);
    return std::string(trimmed(words));
}

std::size_t searchTerms(std::string_view searched)
{
    const std::u32string text = codePointsOf(searched);
    std::size_t count = 0;
    for (auto at = text.begin(); at != text.end();) {
        if (kQuotationMarks.contains(*at)) {
            const auto end = std::find_if(std::next(at), text.end(), [](char32_t code) { return kQuotationMarks.contains(code); });
            if (end != text.end() && std::any_of(at, end, isOfWord)) {
                ++count;
                at = std::next(end);
                continue;
            }
        }
        const auto end = std::find_if_not(at, text.end(), isOfWord);
        if (end != at) ++count;
        at = end == at ? std::next(at) : end;
    }
    return count;
}

std::string searchedPassage(std::string_view passage)
{
    std::string line;
    for (const char character : passage) {
        const bool isSpace = std::string_view(" \t\r\n\f\v").contains(character);
        if (!isSpace) line += character;
        else if (!line.empty() && line.back() != ' ') line += ' ';
    }
    return searchedWords(line);
}

std::string foundPagesText(std::int64_t total, std::int64_t shown, std::optional<std::int64_t> issues)
{
    if (total > shown) return "The best " + std::to_string(shown) + " of " + std::to_string(total) + " pages. Add a word to find fewer.";
    const std::string pages = countText(total, "page", "pages");
    return issues ? pages + " in " + countText(*issues, "issue", "issues") : pages;
}

void describeFoundIssues(Json &found, const DateWords &words)
{
    if (!found["issues"].isArray()) found.set("issues", Json::array());
    std::int64_t shown = 0;
    for (Json &one : found.member("issues").mutableItems()) {
        describeIssue(one.member("issue"), words);
        describeFoundPages(one.member("pages"));
        shown += static_cast<std::int64_t>(one["pages"].size());
    }
    const auto issues = static_cast<std::int64_t>(found["issues"].size());
    found.set("message", issues == 0 ? "No page has these words. Scanned pages are found once the server has read them, and comics are not searched."
                                     : foundPagesText(found["total"].integer(), shown, issues));
}

IssueSearch::IssueSearch(Loop &loop, ApiClient &api, std::string issueId) : loop_(loop), api_(api), issueId_(std::move(issueId)) {}

void IssueSearch::find(std::string_view entered)
{
    std::string words = searchedWords(entered);
    if (words == words_ && (asking_ || words.empty())) return;
    words_ = std::move(words);
    failure_.reset();
    found_ = {};
    request_.disconnect();
    asking_ = !words_.empty();
    if (asking_) {
        const std::string path = "/api/reading/issues/" + percentEncoded(issueId_) + "/search";
        const auto id = api_.send(getRequest(withQuery(path, Json::object({{"q", words_}}))),
                                  scope_.callback([this](const ApiAnswer &answer) { answered(answer); }));
        request_ = api_.cancelAtEnd(id);
    }
    changed();
}

void IssueSearch::answered(const ApiAnswer &answer)
{
    asking_ = false;
    if (answer.ok()) {
        found_ = answer.json()["data"];
        describeFoundPages(found_.member("pages"));
        const auto shown = static_cast<std::int64_t>(found_["pages"].size());
        found_.set("message", shown == 0 ? "No page has these words so far." : foundPagesText(found_["total"].integer(), shown));
    } else {
        failure_ = withFallback(failureOf(answer, loop_.wallNow()), kPagesNotSearched);
    }
    changed();
}

std::vector<int> IssueSearch::pages() const
{
    std::vector<int> pages;
    for (const Json &page : found_["pages"].items()) pages.push_back(intOf(page["page"]));
    std::ranges::sort(pages);
    return pages;
}

Json IssueSearch::state(bool hasText, const Spread &shown, int chosen) const
{
    Json pages = found_["pages"].isArray() ? found_["pages"] : Json::array();
    for (Json &page : pages.mutableItems()) {
        const int number = intOf(page["page"]);
        page.set("shown", std::ranges::contains(shown, number)).set("chosen", number == chosen);
    }
    return Json::object({
        {"searchable", hasText},
        {"words", words_},
        {"loading", asking_},
        {"failed", failure_.has_value()},
        {"message", !hasText ? "No words of this issue can be searched so far." : failure_ ? failure_->message : found_["message"].string()},
        {"pages", std::move(pages)},
    });
}

} // namespace baander::client
