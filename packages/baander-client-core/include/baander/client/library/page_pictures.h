#pragma once

#include "baander/client/api/api_client.h"
#include "baander/client/base/loop.h"
#include "baander/client/base/scope.h"
#include "baander/client/base/signal.h"
#include "baander/client/base/timer.h"

#include <cstddef>
#include <list>
#include <optional>
#include <string>
#include <vector>

namespace baander::client {

/** The widths that the server draws a page in. */
inline constexpr int kUsualPageWidth = 1600;
inline constexpr int kLargePageWidth = 2400;
/** For the overview of all pages and the list of the marks, and for a shown one until its usual picture is there. */
inline constexpr int kSmallPageWidth = 240;

/** What there is of a page. */
struct PagePicture
{
    bool usual = false;
    /** The sharper picture, for a page that is shown larger than the usual one can fill. */
    bool large = false;
    /** The small picture, while the usual one is on its way. */
    bool small = false;
    /** A shown page has had none of them for so long that it says so. */
    bool waitsLong = false;
    /** The IssueState that the server refused the page with, `failed` for any other failure, or empty. */
    std::string failure;

    friend bool operator==(const PagePicture &, const PagePicture &) = default;
};

/**
 * Holds the page pictures of one issue in memory, as the server sent them: the shown pages, two before them and four
 * after them. The server allows no cache for them, so what leaves this range is forgotten, and a request for it is
 * cancelled. While the server has not drawn a page yet, it is asked for again for up to a minute.
 *
 * The server draws one page after the other, and every request counts there as a reader who waits. Until each shown page
 * is there or has failed, nothing else is asked for but its small picture, and what was on its way is given up. Then the
 * pages around follow in the order in which the reader will need them.
 *
 * The small pictures of the overview are asked for only while no page waits for a request: those in sight, then those
 * near them, and then those of the list of the marks. What goes out of sight on its way is given up. A small one that is
 * there stays, because it takes little room, the overview comes back, and so may the reader.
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
        /** Those of the shown pages that are wider than the usual picture can fill. */
        std::vector<int> large{};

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
    /** The overview shows the pages from `first` to `last` of so many, or none of them for 0. */
    void overlook(int first, int last, int pageCount);
    /** The list of the marks shows these pages, the most needed first. */
    void showMarked(std::vector<int> pages);
    /** Asks again for those of the pages that have failed. */
    void retry(const std::vector<int> &pages);

    PagePicture state(int page) const;
    /** Whether the overview has no picture of the page, and none is on its way. */
    bool hasFailedSmall(int page) const;
    /** Null while it is not there. */
    const Picture *picture(int page, int width) const;

    /** There is another state of a page. */
    Signal<> changed;
    /** The same of a small picture. */
    Signal<> smallChanged;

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
        /** It is of a shown page, or the small one that stands in for that. Nothing else is asked for before all of these are settled. */
        bool isFirst = false;
        /** When a shown page without any picture says that it is on its way. */
        MonotonicTime namedAt{};

        bool isSettled() const { return progress == Progress::Ready || progress == Progress::Failed; }
    };
    using Slots = std::list<Slot>;

    static Slots::const_iterator find(const Slots &slots, int page, int width);
    /** Those that a picture of this width belongs to. */
    const Slots &slotsOf(int width) const { return width == kSmallPageWidth ? small_ : slots_; }
    Slots &slotsOf(int width) { return width == kSmallPageWidth ? small_ : slots_; }
    void cancel(const Slots &slots);
    /** Puts `pages` in the place of `wanted`, which is one of the lists of pages whose small pictures are needed. */
    void need(std::vector<int> &wanted, std::vector<int> pages);
    /** Those that are not first wait again. */
    void holdBack(Slots &slots);
    /**
     * Puts the small ones in the order of need: those of the shown pages that have no usual picture yet, then those of the
     * overview and of the marks.
     */
    void arrangeSmall();
    void load();
    /** Asks for at most `free` of them, or of those that are first, and tells whether one is left that could be asked for now. */
    bool ask(Slots &slots, std::ptrdiff_t free, bool onlyFirst, std::optional<MonotonicTime> &next);
    void ask(Slot &slot);
    void answered(int page, int width, const ApiAnswer &answer);
    /** Starts the timer for the next shown page that will have waited long. */
    void nameWaits();

    Loop &loop_;
    ApiClient &api_;
    std::string issueId_;
    /** In the order of need. */
    Slots slots_;
    Slots small_;
    std::vector<int> shown_;
    /** The pages whose small pictures the overview needs, those in sight first. */
    std::vector<int> overlooked_;
    /** Those that the list of the marks needs. */
    std::vector<int> marked_;
    Timer askAgain_{loop_, [this] { load(); }};
    Timer waitIsLong_{loop_, [this] {
        nameWaits();
        changed();
    }};
    Scope scope_;
};

} // namespace baander::client
