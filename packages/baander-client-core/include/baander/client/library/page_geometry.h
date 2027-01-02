#pragma once

namespace baander::client {

/** A place on the stage, the area that shows the pages, in the app's points from its upper left corner. */
struct StagePoint
{
    double x = 0;
    double y = 0;
};

struct StageSize
{
    double width = 0;
    double height = 0;

    friend bool operator==(const StageSize &, const StageSize &) = default;
};

enum class PageFit { Page, Width };

/**
 * How a sheet is shown, a sheet being the pages of one spread side by side. `across` and `down` say how far one that is
 * larger than the stage is moved: 0 shows its start and 1 its end. As shares they stay true when the stage changes.
 */
struct PageView
{
    /** As a multiple of the fitted size. */
    double zoom = 1;
    double across = 0;
    double down = 0;

    friend bool operator==(const PageView &, const PageView &) = default;
};

struct SheetPlace
{
    double left = 0;
    double top = 0;
    double width = 0;
    double height = 0;
};

/** On which sides more of the sheet lies outside the stage. */
struct SheetRoom
{
    bool left = false;
    bool right = false;
    bool up = false;
    bool down = false;

    bool any() const { return left || right || up || down; }
};

/** The largest zoom. */
inline constexpr double kMostZoom = 4;

/** The size at which a sheet of this aspect fits the stage. */
StageSize fittedSize(const StageSize &stage, double aspect, PageFit fit);
SheetPlace placeSheet(const StageSize &stage, const StageSize &fitted, const PageView &view);
/** Zooms so that what lay under `from` lies under `to`, as far as the sheet reaches. */
PageView zoomSheet(const StageSize &stage, const StageSize &fitted, const PageView &view, double wanted, const StagePoint &from, const StagePoint &to);
/** Moves the sheet with a hand that went this far, and stops at the edges. */
PageView moveSheet(const StageSize &stage, const StageSize &fitted, const PageView &view, const StagePoint &by);
SheetRoom sheetRoom(const StageSize &stage, const StageSize &fitted, const PageView &view);

} // namespace baander::client
