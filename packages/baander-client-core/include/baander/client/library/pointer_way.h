#pragma once

#include "baander/client/base/time.h"
#include "baander/client/library/page_geometry.h"

#include <optional>
#include <vector>

namespace baander::client {

/** A side of the pages. */
enum class PageSide { Left, Right };

/** The side whose button for the turn a pointer is near, or nothing in the middle. */
std::optional<PageSide> sideNear(const StagePoint &at, const StageSize &area);

/** Where a page takes a bookmark: the upper outer corner of what is in sight of it. */
struct PageCorner
{
    int page = 0;
    StagePoint at{};
};

/** The page whose corner a pointer is near, the nearer one of two. Its outline for a new bookmark shows then. */
std::optional<int> cornerNear(const StagePoint &at, const std::vector<PageCorner> &corners);

/** Tells a pointer that wants the controls of a reader from a hand that rests on the mouse. */
class PointerWay
{
public:
    /** `at` lies in the area of the pages, and `time` is that of the movement on any clock. Tells whether the movement asks for the controls. */
    bool move(const StagePoint &at, const StageSize &area, milliseconds time);
    /** The pointer has left the area. */
    void leave();

private:
    struct Step
    {
        milliseconds time{0};
        double length = 0;
    };

    std::optional<StagePoint> last_;
    std::vector<Step> steps_;
};

} // namespace baander::client
