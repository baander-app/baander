#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <list>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** The widths that the server draws a page in. */
inline constexpr int kUsualPageWidth = 1600;
inline constexpr int kLargePageWidth = 2400;

/** What there is of a page. */
struct PagePicture
{
    bool usual = false;
    /** The sharper picture, for a page that is shown larger than the usual one can fill. */
    bool large = false;
    /** The IssueState that the server refused the page with, `failed` for any other failure, or empty. */
    std::string failure;

    friend bool operator==(const PagePicture &, const PagePicture &) = default;
};

/**
 * Holds the page pictures of one issue in memory, as the server sent them: the shown pages, two before them and four
 * after them. The server allows no cache for them, so what leaves this range is forgotten, and a request for it is
 * cancelled. A few requests run at once, in the order in which the reader will need the pages. While the server has
 * not drawn a page yet, it is asked for again for up to a minute.
 */
class PagePictures
{
public:
    struct Shown
    {
        std::vector<int> pages{};
        int pageCount = 0;
        /** The direction of the last turn, which the requests ahead follow. */
        bool forward = true;
        /** Whether the shown pages are wider than the usual picture can fill. */
        bool large = false;

        friend bool operator==(const Shown &, const Shown &) = default;
    };
    struct Picture
    {
        std::string bytes;
        /** Its media type. */
        std::string type;
    };

    /** The API client has to outlive it. */
    PagePictures(Loop &loop, ApiClient &api, std::string issueId) : loop_(loop), api_(api), issueId_(std::move(issueId)) {}
    ~PagePictures();
    PagePictures(const PagePictures &) = delete;
    PagePictures &operator=(const PagePictures &) = delete;

    void show(const Shown &shown);
    /** Asks for the page again after a failure. */
    void retry(int page);

    PagePicture state(int page) const;
    /** Null while it is not there. */
    const Picture *picture(int page, int width) const;

    /** There is another state of a page. */
    Signal<> changed;

private:
    enum class Progress { Waiting, Loading, Ready, Failed };

    struct Slot
    {
        int page = 0;
        int width = kUsualPageWidth;
        Progress progress = Progress::Waiting;
        ApiClient::RequestId request = 0;
        Picture picture{};
        std::string failure{};
        /** Not asked for before this time. */
        MonotonicTime askAt{};
        /** When a page that is not drawn yet counts as failed; set by its first request. */
        std::optional<MonotonicTime> giveUpAt{};
    };
    using Slots = std::list<Slot>;

    Slots::const_iterator find(int page, int width) const;
    /** Moves the slot, or a new one, to the end of `to`. */
    void take(Slots &to, int page, int width);
    void load();
    void ask(Slot &slot);
    void answered(int page, int width, const ApiAnswer &answer);

    Loop &loop_;
    ApiClient &api_;
    std::string issueId_;
    /** In the order of need. */
    Slots slots_;
    std::vector<int> shown_;
    Timer askAgain_{loop_, [this] { load(); }};
    Scope scope_;
};

} // namespace baander::client
