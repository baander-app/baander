#pragma once

#include "baander/client/library/page_geometry.h"
#include "baander/client/library/page_spreads.h"
#include "baander/client/library/page_words.h"
#include "baander/client/library/reader_view.h"

#include <optional>
#include <string_view>
#include <vector>

namespace baander::client {

/** What a key does in the reader, whichever key an app gives it. */
enum class ReaderKey { Right, Left, Down, Up, PageDown, PageUp, Home, End, ZoomIn, ZoomOut, ZoomReset };

/** `right`, `pageDown` or `zoomReset` for example. */
std::optional<ReaderKey> readerKeyOf(std::string_view name);

/** Two pages stand side by side from this width of the stage, unless the member has chosen otherwise. */
inline constexpr double kTwoPagesFrom = 880;
/** The gap between two sheets while a page turns. */
inline constexpr double kSheetGap = 16;

/**
 * The pages of an open issue: which of them are shown, how large and where, and what a turn, a key or a hand
 * changes. It keeps the page that the reader stands at and shows the spread that holds it, so the page outlasts
 * a new size of the stage.
 *
 * Pages and spreads keep the order of reading. In an issue that is read from right to left the next one stands at the
 * left, the first page of a pair at the right, and a page begins at its right edge.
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
    bool isRightToLeft() const { return rightToLeft_; }
    bool showsTwoPages() const { return layout_ == PageLayout::Automatic ? stage_.width >= kTwoPagesFrom : layout_ == PageLayout::Two; }
    /** How far a swipe that may turn the page has gone. */
    double swipe() const { return swipe_; }
    /** Whether the last change moves there, instead of following a hand or jumping. */
    bool settles() const { return settles_; }
    /** Whether the last turn went on in the issue. */
    bool isForward() const { return forward_; }
    /**
     * Whether the member turned to the shown pages or has stayed there, which are a place to remember then. A jump only looks
     * at pages, and the way back returns to what was there, or to the place of a member who has turned pages since.
     */
    bool hasTurned() const { return turned_; }
    /** The page that goBack() leads to, 0 for none. */
    int returnPage() const { return jumps_.empty() ? 0 : jumps_.back().page; }

    Around around() const;
    /** A spread on the stage that it has beside the shown one: -1 before it, 1 after it. */
    SheetPlace place(const Spread &spread, int side) const;
    /** How far that stage lies to the right of the shown one, whose own follows a swipe. */
    double offsetOf(int side) const;
    /** Its width divided by its height. */
    double aspectOf(int page) const { return pageAspect(pageSizes_, page); }
    /** The share of its sheet's width that a page of the spread has. */
    double shareOf(const Spread &spread, int page) const;
    /** The share of its sheet's width that lies at the left of it. */
    double leftOf(const Spread &spread, int page) const;
    /** As the server gave it, 0 for one that nobody knows. */
    double widthOf(int page) const;
    SheetRoom room() const;
    /**
     * The key of the side whose edge a tap was at. Nothing for one further in, and where neither the shown page goes on at that
     * side nor another page follows.
     */
    std::optional<ReaderKey> edgeKeyAt(const StagePoint &at) const;
    /** The shown page at a point of the stage, or 0. */
    int pageAt(const StagePoint &at) const;
    /** A point of the stage in ten-thousandths of a shown page, which can lie beside the page. */
    StagePoint onPage(int page, const StagePoint &at) const;
    /** The place of a box of these on the stage. */
    SheetPlace placeOf(int page, const PageBox &box) const;
    /** The part of a shown page that is in sight. */
    PageBox sightOf(int page) const;
    /** Moves an enlarged page so far that the box is in sight, with some room around it. */
    void reveal(int page, const PageBox &box);
    /** The page to remember: the first one shown, or the last of the issue as soon as it is in view. */
    int readPage() const;

    void resize(const StageSize &stage);
    /** Turns to the spread after the shown one, or with -1 to the one before. The zoom stays. */
    void turn(int step);
    /** Jumps to a page. When it shows others than now, the page that was left waits for goBack(). */
    void jumpTo(int page);
    /** Back to where the last jump began, and then to where the one before it did. */
    void goBack();
    /** Goes to a page as a turn does. */
    void turnTo(int page);
    /** Somebody has looked at the shown pages for a while. */
    void stay() { turned_ = true; }
    void setLayout(PageLayout layout);
    void setFit(PageFit fit);
    void shiftPairs();
    void setRightToLeft(bool rightToLeft);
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
    /** Where the reading of a page begins and where it ends. */
    enum class Edge { Start, End };

    std::vector<Spread> spreads() const;
    double aspectOf(const Spread &spread) const;
    StageSize fitted(const Spread &spread) const;
    StageSize shownSize() const { return fitted(around().shown); }
    double across(Edge edge) const { return (edge == Edge::End) != rightToLeft_ ? 1 : 0; }
    /** A sheet that is no wider than the stage waits at its start, for the time when it is. */
    void look(PageView view);
    void turnTo(const Spread &spread, bool forward, Edge edge, double down);
    void openAt(int page);
    /** Where a shown page lies on the stage. */
    SheetPlace placeOf(int page) const;
    void turnBackTo(double down);
    void stepBy(double x, double y);
    /** Moves a page that goes on in the column after this one, or before it, and tells whether it does. */
    bool changeColumn(int step);

    int pageCount_ = 0;
    std::vector<PageSize> pageSizes_;
    StageSize stage_;
    int page_ = 1;
    PageLayout layout_ = PageLayout::Automatic;
    PageFit fit_ = PageFit::Page;
    bool shifted_ = false;
    bool rightToLeft_ = false;
    PageView view_;
    double swipe_ = 0;
    bool settles_ = false;
    bool forward_ = true;
    bool turned_ = false;
    /** The page that a jump left. */
    struct Left
    {
        int page = 1;
        bool turned = false;
    };
    /** Of each jump that was not taken back, the last one at the end. */
    std::vector<Left> jumps_;
};

} // namespace baander::client
