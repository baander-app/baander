#include "baander/client/library/book_finds.h"

#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/base/url.h"
#include "baander/client/library/books.h"
#include "baander/client/library/page_search.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr int kInOnePart = 100;
constexpr std::size_t kMost = 500;

} // namespace

void BookFinds::find(std::string_view entered)
{
    std::string words = searchedWords(entered);
    if (words == words_ && !failure_) return;
    words_ = std::move(words);
    failure_.reset();
    finds_.clear();
    total_ = 0;
    request_.disconnect();
    loading_ = !words_.empty();
    if (loading_) ask(1);
    changed();
}

void BookFinds::ask(int page)
{
    const Json parameters = Json::object({{"q", words_}, {"page", page}, {"limit", kInOnePart}});
    const auto id = api_.send(getRequest(withQuery("/api/books/" + percentEncoded(bookId_) + "/search", parameters)),
                              scope_.callback([this, page](const ApiAnswer &answer) { answered(page, answer); }));
    request_ = api_.cancelAtEnd(id);
}

void BookFinds::answered(int page, const ApiAnswer &answer)
{
    loading_ = false;
    if (answer.ok()) {
        const Json rows = answer.json()["data"];
        for (Json find : rows.items()) {
            describeBookFind(find, words_);
            finds_.push_back(std::move(find));
        }
        total_ = answer.json()["meta"]["total"].integer(static_cast<std::int64_t>(finds_.size()));
        if (page < answer.json()["meta"]["last_page"].integer(1) && finds_.size() < kMost) ask(page + 1);
    } else if (finds_.empty()) {
        // With the finds of the parts before, the list says how many it has of how many.
        failure_ = withFallback(failureOf(answer, loop_.wallNow()), "The book could not be searched.");
    }
    changed();
}

BookPlace BookFinds::placeOf(int find) const
{
    return readBookPlace(finds_[static_cast<std::size_t>(find)]["place"]).value_or(BookPlace());
}

int BookFinds::firstFrom(const BookPlace &place) const
{
    int first = 0;
    while (first < count() && placeOf(first) < place) ++first;
    return first;
}

Json BookFinds::drawn(std::optional<int> chosen) const
{
    Json drawn = Json::array();
    int index = 0;
    for (const Json &find : finds_) {
        const bool isChosen = index++ == chosen;
        for (const Json &word : find["words"].items()) {
            Json passage = Json::object({{"section", find["section"]}, {"start", word.at(0)}, {"end", word.at(1)}});
            if (isChosen) passage.set("chosen", true);
            drawn.append(std::move(passage));
        }
    }
    return drawn;
}

int BookFinds::countIn(const std::function<bool(const BookPlace &place)> &isShown) const
{
    return static_cast<int>(std::ranges::count_if(finds_, [&isShown](const Json &find) {
        return std::ranges::any_of(find["words"].items(), [&](const Json &word) {
            return isShown({.section = intOf(find["section"]), .character = intOf(word.at(0))});
        });
    }));
}

Json BookFinds::state(const std::function<bool(const BookPlace &place)> &isShown, std::optional<int> chosen) const
{
    Json rows = Json::array();
    int index = 0;
    for (Json find : finds_) {
        const auto place = readBookPlace(find["place"]);
        rows.append(find.set("shown", place && isShown(*place)).set("index", index).set("chosen", index == chosen));
        ++index;
    }
    std::string message;
    if (failure_) message = failure_->message;
    else if (!words_.empty() && !loading_) message = foundInBookText(total_, static_cast<std::int64_t>(finds_.size()));
    return Json::object({
        {"searchable", true}, {"words", words_}, {"loading", loading_}, {"failed", failure_.has_value()}, {"message", message}, {"finds", std::move(rows)}});
}

} // namespace baander::client
