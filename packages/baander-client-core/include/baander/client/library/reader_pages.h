#pragma once

#include "baander/client/library/page_geometry.h"
#include "baander/client/library/page_spreads.h"
#include "baander/client/library/page_strip.h"
#include "baander/client/library/page_words.h"
#include "baander/client/library/reader_view.h"
#include "baander/client/library/text_column.h"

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
 * In the layout `Scroll` all pages stand in a PageStrip, which the stage moves over with the physics of the app. The app tells
 * where the stage is, and follows when `ScrollPlace::orders` has grown. The page in the middle of the stage is the one that
 * the reader stands at.
 *
 * Pages and spreads keep the order of reading. In an issue that is read from right to left the next one stands at the
 * left, the first page of a pair at the right, and a page begins at its right edge.
 */
class ReaderPages
{
public:
    /**
     * The spread before the shown one, the shown one and the one after it. A missing one is empty. Of pages that scroll up to
     * three are shown: the one in the middle and its neighbours as far as they are in sight.
     */
    struct Around
    {
        Spread before;
        Spread shown;
        Spread after;
    };
    /** What the stage shows of the strip. */
    struct ScrollPlace
    {
        double top = 0;
        double left = 0;
        /** How often the reader went somewhere itself, where the stage has to follow. */
        int orders = 0;
        /** Where the last height of the stage was counted that somebody has read on. */
        double countedAt = 0;
    };
    /** What a zoom is measured from. */
    struct Standing
    {
        PageView view;
        ScrollPlace scroll;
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
    /** Whether the pages follow each other without a turn. */
    bool isScrolled() const { return layout_ == PageLayout::Scroll; }
    const ScrollPlace &scroll() const { return scroll_; }
    const PageStrip &strip() const;
    Standing standing() const { return {.view = view_, .scroll = scroll_}; }
    bool showsTwoPages() const { return layout_ == PageLayout::Automatic ? stage_.width >= kTwoPagesFrom : layout_ == PageLayout::Two; }
    /** How far a swipe that may turn the page has gone. */
    double swipe() const { return swipe_; }
    /** Whether the last change moves there, instead of following a hand or jumping. */
    bool settles() const { return settles_; }
    /** Whether the last turn went on in the issue. */
    bool isForward() const { return forward_; }
    /**
     * Whether the member turned to the shown pages or has stayed there, which are a place to remember then. A jump only looks at
     * pages. The way back makes the place before it that of the member again, when another one was remembered since.
     */
    bool hasTurned() const { return turned_; }
    /** Whether a jump or a link led to the shown pages, and nobody has read on or stayed there yet. The way back to such pages is a look again. */
    bool isLook() const { return isLook_; }
    /** Whether the last other pages came by a turn, and not by a jump or a choice. */
    bool cameByTurn() const { return cameByTurn_; }
    /** The page that goBack() leads to, 0 for none. */
    int returnPage() const { return jumps_.empty() ? 0 : jumps_.back().page; }
    /** Whether somebody goes from find to find, and has neither read on nor jumped elsewhere since the last one. */
    bool isStepping() const { return findRun_.has_value(); }
    /** Whether the last page is in sight, or its end where it is higher than the stage and the pages scroll. */
    bool isAtEnd() const;

    /** Every spread of the issue in order. Pages that scroll stand alone. */
    std::vector<Spread> spreads() const;
    Around around() const;
    /** A spread on the stage that it has beside the shown one: -1 before it, 1 after it. Of pages that scroll it is the place in the strip. */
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
    /** By how much the pages are larger than the chosen size makes them, in percent. */
    int zoomPercent() const;
    /**
     * The key of the side whose edge a tap was at. Nothing for one further in, and where neither the shown page goes on at that
     * side nor another page follows.
     */
    std::optional<ReaderKey> edgeKeyAt(const StagePoint &at) const;
    /** Turns to the pages beyond the edge that a tap was at, whatever is left of an enlarged one. False further in, and where none follow. */
    bool turnAtEdge(const StagePoint &at);
    /** The shown page at a point of the stage, or 0. */
    int pageAt(const StagePoint &at) const;
    /** A point of the stage in ten-thousandths of a shown page, which can lie beside the page. */
    StagePoint onPage(int page, const StagePoint &at) const;
    /** The place of a box of these on the stage. */
    SheetPlace placeOf(int page, const PageBox &box) const;
    /** The part of a shown page that is in sight. */
    PageBox sightOf(int page) const;
    /** Moves pages that are larger than the stage so far that the box is in sight, with some room around it. */
    void reveal(int page, const PageBox &box);
    /** The same for a find. Where a whole page would show its line too low to be read, its column fills the width, whatever was enlarged before. */
    void showFind(int page, const PageBox &find, const TextColumn &column);
    /** The page to remember: the first one shown, or the one in the middle of pages that scroll, and the last of the issue once isAtEnd(). */
    int readPage() const;

    void resize(const StageSize &stage);
    /** A hand has moved the stage to this place of the strip, which tells where somebody reads. */
    void scrolledTo(const StagePoint &at);
    /** The same for a hand whose movements the app passes on, so that the stage has to follow. */
    void scrollBy(const StagePoint &by);
    /** Turns to the spread after the shown one, or with -1 to the one before. The zoom stays. Pages that scroll go on by most of the stage. */
    void turn(int step);
    /** Jumps to a page. When it shows others than now, the page that was left waits for goBack(), until somebody has read on for a while. */
    void jumpTo(int page);
    /** Jumps to a page with a find. All such steps in a row are one jump, so that one way back leads to where the search began. */
    void goToFind(int page);
    /** Back to where the last jump began, as large as the page was then and at the same place, and then to where the one before it did. */
    void goBack();
    /** Goes to a page as a turn does. */
    void turnTo(int page);
    /** Somebody has looked at the shown pages for a while. */
    void stay() { read(); }
    /** A link has opened the issue at the shown page. */
    void beginWithLook() { isLook_ = true; }
    /** The next find has a way back of its own. */
    void endFindRun() { findRun_.reset(); }
    /** What comes next is no turn. */
    void forgetTurn() { cameByTurn_ = false; }
    void setLayout(PageLayout layout);
    void setFit(PageFit fit);
    /** Back to the size that was chosen. */
    void endZoom();
    void shiftPairs();
    void setRightToLeft(bool rightToLeft);
    /** Moves within a page that is larger than the stage first, and turns at its edge. */
    void press(ReaderKey key);

    void zoomBy(double factor, const StagePoint &at);
    /** Follows two fingers: `start` is what `zoom` and `from` were measured in. */
    void zoomTo(double zoom, const StagePoint &from, const StagePoint &to, const Standing &start);
    /** A double tap: into the page at the point, and back to the page that fits. */
    void zoomInOrOut(const StagePoint &at);
    /**
     * A double tap on a column of text of a shown page: it fills the width, with the line under the point in the middle, and
     * the next one leads back. A column that would hardly grow zooms as a picture does.
     */
    void fitColumn(int page, const TextColumn &column, const StagePoint &at);
    void move(const StagePoint &by);
    /** Follows a finger that may turn the page. Past the ends of the issue the page stays where it is. */
    void swipeBy(double distance);
    /** Ends a swipe at this many points in a millisecond. A quick one turns the way it goes, a slow one after a fifth of the width. */
    void releaseSwipe(double speed);

private:
    /** Where the reading of a page begins and where it ends. */
    enum class Edge { Start, End };

    /** The key of the side whose edge a tap was at. Nothing for one further in, and on pages that scroll. */
    std::optional<ReaderKey> edgeAt(const StagePoint &at) const;

    double aspectOf(const Spread &spread) const;
    StageSize fitted(const Spread &spread) const;
    StageSize shownSize() const { return fitted(around().shown); }
    double across(Edge edge) const { return (edge == Edge::End) != rightToLeft_ ? 1 : 0; }
    /** A sheet that is no wider than the stage waits at its start, for the time when it is. */
    void look(PageView view);
    void turnTo(const Spread &spread, bool forward, Edge edge, double down);
    void openAt(int page);
    /** The shown pages are the place of the member. */
    void read();
    /** Where a shown page lies on the stage. */
    SheetPlace placeOf(int page) const;
    void turnBackTo(double down);
    void stepBy(double x, double y);
    /** Moves a page that goes on in the column after this one, or before it, and tells whether it does. */
    bool changeColumn(int step);
    /** Somebody has read on by a spread or a height of the stage. After a few of these nobody wants to go back. */
    void countTurn();

    Around aroundInStrip() const;
    /** How far the stage can go in the strip at most. */
    StagePoint scrollRoom() const;
    StagePoint withinRoom(const StagePoint &at) const;
    /** Puts the stage elsewhere in the strip, as far as that goes. Without a `page` the one in its middle is the one that the reader stands at. */
    void putStage(const StagePoint &at, std::optional<int> page = {});
    void showInStrip(int page);
    /** Goes on by a share of the stage, as somebody who reads does. */
    void scrollOn(double share);
    void zoomStrip(double zoom, const StagePoint &from, const StagePoint &to, const Standing &start);
    /** Tells whether the key means something else here than on single pages. */
    bool pressInStrip(ReaderKey key);

    int pageCount_ = 0;
    std::vector<PageSize> pageSizes_;
    StageSize stage_;
    int page_ = 1;
    PageLayout layout_ = PageLayout::Automatic;
    PageFit fit_ = PageFit::Page;
    bool shifted_ = false;
    bool rightToLeft_ = false;
    PageView view_;
    ScrollPlace scroll_;
    /** The last one that was asked for. Its width changes only with the stage and the zoom. */
    mutable PageStrip strip_;
    double swipe_ = 0;
    bool settles_ = false;
    bool forward_ = true;
    bool turned_ = false;
    bool isLook_ = false;
    bool cameByTurn_ = false;
    /** Whether any pages were the place of the member since the issue opened. */
    bool hasRead_ = false;
    /** The page that a jump left, with the part of it that was in sight. */
    struct Left
    {
        int page = 1;
        bool isLook = false;
        bool wasScrolled = false;
        StageSize stage{};
        Standing standing{};
    };
    /** Shows the page again as the jump has left it. In another layout it begins where every page does. */
    void restore(const Left &left);
    /** Of each jump that was not taken back, the last one at the end. */
    std::vector<Left> jumps_;
    int turnsSinceJump_ = 0;
    /** While somebody goes from find to find: whether that has left a way back. */
    std::optional<bool> findRun_;
};

} // namespace baander::client
