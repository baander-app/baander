#include "baander/client/library/page_geometry.h"

#include <algorithm>

namespace baander::client {

namespace {

double beyond(double sheet, double stage)
{
    return std::max(0.0, sheet - stage);
}

/** The part of a sheet that lies outside the stage, in each direction. */
StageSize overflow(const StageSize &stage, const StageSize &fitted, double zoom)
{
    return {.width = beyond(fitted.width * zoom, stage.width), .height = beyond(fitted.height * zoom, stage.height)};
}

double shareOf(double moved, double over)
{
    return over > 0 ? std::clamp(moved / over, 0.0, 1.0) : 0;
}

} // namespace

StageSize fittedSize(const StageSize &stage, double aspect, PageFit fit)
{
    const double height = stage.width / aspect;
    if (fit == PageFit::Width || height <= stage.height) return {.width = stage.width, .height = height};
    return {.width = stage.height * aspect, .height = stage.height};
}

SheetPlace placeSheet(const StageSize &stage, const StageSize &fitted, const PageView &view)
{
    const double width = fitted.width * view.zoom;
    const double height = fitted.height * view.zoom;
    const StageSize over = overflow(stage, fitted, view.zoom);
    return {
        .left = over.width > 0 ? -over.width * view.across : (stage.width - width) / 2,
        .top = over.height > 0 ? -over.height * view.down : (stage.height - height) / 2,
        .width = width,
        .height = height,
    };
}

PageView zoomSheet(const StageSize &stage, const StageSize &fitted, const PageView &view, double wanted, const StagePoint &from, const StagePoint &to)
{
    const double zoom = std::clamp(wanted, 1.0, kMostZoom);
    const SheetPlace before = placeSheet(stage, fitted, view);
    const double grown = zoom / view.zoom;
    const StageSize over = overflow(stage, fitted, zoom);
    return {
        .zoom = zoom,
        .across = shareOf((from.x - before.left) * grown - to.x, over.width),
        .down = shareOf((from.y - before.top) * grown - to.y, over.height),
    };
}

PageView moveSheet(const StageSize &stage, const StageSize &fitted, const PageView &view, const StagePoint &by)
{
    const StageSize over = overflow(stage, fitted, view.zoom);
    return {
        .zoom = view.zoom,
        .across = shareOf(over.width * view.across - by.x, over.width),
        .down = shareOf(over.height * view.down - by.y, over.height),
    };
}

SheetRoom sheetRoom(const StageSize &stage, const StageSize &fitted, const PageView &view)
{
    // Less than this beyond the stage counts as nothing.
    constexpr double kRest = 0.5;
    const StageSize over = overflow(stage, fitted, view.zoom);
    return {
        .left = over.width * view.across > kRest,
        .right = over.width * (1 - view.across) > kRest,
        .up = over.height * view.down > kRest,
        .down = over.height * (1 - view.down) > kRest,
    };
}

} // namespace baander::client
