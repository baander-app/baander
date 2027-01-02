#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/api/failure.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/library/book_outline.h"

#include <cstdint>
#include <functional>
#include <optional>
#include <string>
#include <string_view>

namespace baander::client {

/**
 * The words that are looked for in one book, and where it has them. The pages mark the finds, so they are asked for one part
 * after the other, up to as many as somebody goes through.
 */
class BookFinds
{
public:
    /** The first two have to outlive it. */
    BookFinds(Loop &loop, ApiClient &api, std::string bookId) : loop_(loop), api_(api), bookId_(std::move(bookId)) {}

    /** Without words nothing is looked for. The same words are asked for again only after a failure. */
    void find(std::string_view entered);
    /** What was looked for last, as the server takes it. */
    const std::string &words() const { return words_; }
    /** How many are here, which is at most what somebody goes through. */
    int count() const { return static_cast<int>(finds_.size()); }
    /** How many the book has. */
    std::int64_t total() const { return total_; }
    /** Where the first word of a find stands. */
    BookPlace placeOf(int find) const;
    /** The first find that does not lie before the place, or count() when all of them do. */
    int firstFrom(const BookPlace &place) const;
    /** The characters that each find marks, as the engine draws them, with those of the `chosen` find marked. */
    Json drawn(std::optional<int> chosen) const;
    /** How many finds begin at a place that is in sight. */
    int countIn(const std::function<bool(const BookPlace &place)> &isShown) const;
    /** What there is to draw; the package's README describes it. */
    Json state(const std::function<bool(const BookPlace &place)> &isShown, std::optional<int> chosen) const;
    Signal<> changed;

private:
    void ask(int page);
    void answered(int page, const ApiAnswer &answer);

    Loop &loop_;
    ApiClient &api_;
    std::string bookId_;
    std::string words_;
    /** The first part is on its way. */
    bool loading_ = false;
    std::optional<Failure> failure_;
    Json::Array finds_;
    std::int64_t total_ = 0;
    Connection request_;
    Scope scope_;
};

} // namespace baander::client
