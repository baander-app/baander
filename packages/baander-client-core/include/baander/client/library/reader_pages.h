#pragma once

#include "baander/client/library/page_geometry.h"
#include "baander/client/library/page_spreads.h"

#include <optional>
#include <string_view>
#include <vector>

namespace baander::client {

/** What a key does in the reader, whichever key an app gives it. */
enum class ReaderKey { Right, Left, Down, Up, PageDown, PageUp, Home, End, ZoomIn, ZoomOut, ZoomReset };

/** `right`, `pageDown` or `zoomReset` for example. */
std::optional<ReaderKey> readerKeyOf(std::string_view name);

/** Two pages stand side by side from this width of the stage. */
inline constexpr double kTwoPagesFrom = 900;
/** The gap between two sheets while a page turns. */
inline constexpr double kSheetGap = 16;

/**
 * The pages of an open issue: which of them are shown, how large and where, and what a turn, a key or a hand
 * changes. It keeps the page that the reader stands at and shows the spread that holds it, so the page outlasts
 * a new size of the stage.
 */
class ReaderPages
{
public:
    /** The spread before the shown one, the shown one and the one after it. A missing one is empty. */
    struct Around
    {
        Spread before;
        Spread shown;
        Spread after;
    };

    ReaderPages() = default;
    /** Opens at `page`, or at the first page without one. */
    ReaderPages(int pageCount, std::vector<PageSize> pageSizes, std::optional<int> page);

    int pageCount() const { return pageCount_; }
    int page() const { return page_; }
    const StageSize &stage() const { return stage_; }
    const PageView &view() const { return view_; }
    PageFit fit() const { return fit_; }
    bool isShifted() const { return shifted_; }
    bool showsTwoPages() const { return stage_.width >= kTwoPagesFrom; }
    /** How far a swipe that may turn the page has gone. */
    double swipe() const { return swipe_; }
    /** Whether the last change moves there, instead of following a hand or jumping. */
    bool settles() const { return settles_; }
    /** Whether the last turn went on in the issue. */
    bool isForward() const { return forward_; }
    /** Whether another page was chosen since the issue opened. */
    bool hasTurned() const { return turned_; }

    Around around() const;
    /** Where a spread stands beside the shown one: -1 before it, 1 after it. */
    SheetPlace place(const Spread &spread, int side) const;
    /** The share of its sheet's width that a page of the spread has. */
    double shareOf(const Spread &spread, int page) const;
    SheetRoom room() const;
    /** The page to remember: the first one shown, or the last of the issue as soon as it is in view. */
    int readPage() const;

    void resize(const StageSize &stage);
    /** Turns to the spread after the shown one, or with -1 to the one before. The zoom stays. */
    void turn(int step);
    void goTo(int page);
    void switchFit();
    void shiftPairs();
    /** Moves within a page that is larger than the stage first, and turns at its edge. */
    void press(ReaderKey key);

    void zoomBy(double factor, const StagePoint &at);
    /** Follows two fingers: `start` is the view that `zoom` and `from` were measured in. */
    void zoomTo(double zoom, const StagePoint &from, const StagePoint &to, const PageView &start);
    /** A double tap: into the page at the point, and back to the page that fits. */
    void zoomInOrOut(const StagePoint &at);
    void move(const StagePoint &by);
    /** Follows a finger that may turn the page. Past the ends of the issue the page stays where it is. */
    void swipeBy(double distance);
    /** Ends a swipe at this many points in a millisecond. A quick one turns the way it goes, a slow one after a fifth of the width. */
    void releaseSwipe(double speed);

private:
    std::vector<Spread> spreads() const;
    double aspectOf(const Spread &spread) const;
    StageSize fitted(const Spread &spread) const;
    StageSize shownSize() const { return fitted(around().shown); }
    void turnTo(const Spread &spread, bool forward, double across, double down);
    void turnBackTo(double down);
    void stepBy(double x, double y);
    void nextColumn(double x, double down);

    int pageCount_ = 0;
    std::vector<PageSize> pageSizes_;
    StageSize stage_;
    int page_ = 1;
    PageFit fit_ = PageFit::Page;
    bool shifted_ = false;
    PageView view_;
    double swipe_ = 0;
    bool settles_ = false;
    bool forward_ = true;
    bool turned_ = false;
};

} // namespace baander::client
