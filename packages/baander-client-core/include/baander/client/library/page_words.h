#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/json.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <algorithm>
#include <map>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** A page has so many parts across and down. */
inline constexpr double kWholePage = 10'000;

/** A place on a page, in ten-thousandths of its width and its height. */
struct PageBox
{
    int left = 0;
    int top = 0;
    int right = 0;
    int bottom = 0;

    friend bool operator==(const PageBox &, const PageBox &) = default;
};

/** The smallest box around both. */
constexpr PageBox around(const PageBox &a, const PageBox &b)
{
    return {.left = std::min(a.left, b.left), .top = std::min(a.top, b.top), .right = std::max(a.right, b.right), .bottom = std::max(a.bottom, b.bottom)};
}

/** Out of `[left, top, right, bottom]`, as the server has a box, and back. */
PageBox pageBoxOf(const Json &sides);
Json sidesOf(const PageBox &box);
/** `left`, `top`, `width` and `height` as shares of the page, as an app draws a box. */
Json shareBox(const PageBox &box);

/** A word of a page, or a part of one that is divided at the end of a line. */
struct PageWord
{
    /** It comes from the file, so an app shows it as text and never as markup. */
    std::string text;
    PageBox box;
    /** Words with one number stand in one line of the page, and in one paragraph. Both count over the whole page. */
    int line = 0;
    int block = 0;
    /** The next word goes on without a space. */
    bool continues = false;
    /** The find that the word is a part of, 0 for none. */
    int match = 0;
};

/** The first and the last word of a passage, by their places among those of their page. */
struct WordRange
{
    int first = 0;
    int last = 0;

    friend bool operator==(const WordRange &, const WordRange &) = default;
};

struct TextLine
{
    WordRange range;
    PageBox box;
};

/** The words of a page in reading order, column by column, with the lines they stand in. */
struct PageText
{
    std::vector<PageWord> words;
    std::vector<TextLine> lines;
};

PageText pageText(std::vector<PageWord> words);

/**
 * Holds the words of the shown pages of one issue, with the finds of what is searched in it. A request for a page that
 * leaves the sight is cancelled. While the server has not read a page yet, it is asked again for up to a minute.
 */
class PageWords
{
public:
    enum class State { None, Loading, Ready, Failed };

    /** The API client has to outlive it. */
    PageWords(Loop &loop, ApiClient &api, std::string issueId) : loop_(loop), api_(api), issueId_(std::move(issueId)) {}
    ~PageWords();
    PageWords(const PageWords &) = delete;
    PageWords &operator=(const PageWords &) = delete;

    /** Has the words of these pages and of no others, and marks what the words of a search find. */
    void show(const std::vector<int> &pages, const std::string &searched);
    /** Asks again for a page that failed or has no words. The server recognizes those of a picture later, and does not tell. */
    void retry(int page);

    /** `None` for a page that show() did not name. */
    State state(int page) const;
    /** Without words while they are not there. */
    const PageText &text(int page) const;
    /** How many finds are on the page, nothing before the server has said so for the words that are searched now. */
    std::optional<int> finds(int page) const;

    /** There is another state of a page, or other finds. */
    Signal<> changed;

private:
    struct Slot
    {
        State state = State::Loading;
        PageText text{};
        /** What the finds belong to. */
        std::string searched{};
        int finds = 0;
        std::string asked{};
        ApiClient::RequestId request = 0;
        MonotonicTime askAt{};
        std::optional<MonotonicTime> giveUpAt{};
    };

    void load();
    void ask(int page, Slot &slot);
    void answered(int page, const ApiAnswer &answer);

    Loop &loop_;
    ApiClient &api_;
    std::string issueId_;
    std::string searched_;
    std::map<int, Slot> slots_;
    Timer askAgain_{loop_, [this] { load(); }};
    Scope scope_;
};

} // namespace baander::client
