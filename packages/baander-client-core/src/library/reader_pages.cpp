#include "baander/client/library/reader_pages.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <iterator>
#include <numeric>
#include <utility>

namespace baander::client {

namespace {

/** The zoom of a double tap on a page that fits. */
constexpr double kTapZoom = 2.5;
constexpr double kKeyZoom = 1.25;
/** How far a key moves a page that is larger than the stage, as a share of the stage. */
constexpr double kArrowStep = 0.25;
constexpr double kPageStep = 0.85;
/** The room around what is brought into sight, which the bars of the reader do not cover. */
constexpr double kSightMargin = 64;
/** A slow swipe turns after this share of the width. */
constexpr double kTurnShare = 0.2;
/** A faster swipe turns at once, in points per millisecond. */
constexpr double kFlickSpeed = 0.3;

constexpr auto kKeys = std::to_array<std::pair<std::string_view, ReaderKey>>({
    {"right", ReaderKey::Right}, {"left", ReaderKey::Left}, {"down", ReaderKey::Down}, {"up", ReaderKey::Up},
    {"pageDown", ReaderKey::PageDown}, {"pageUp", ReaderKey::PageUp}, {"home", ReaderKey::Home}, {"end", ReaderKey::End},
    {"zoomIn", ReaderKey::ZoomIn}, {"zoomOut", ReaderKey::ZoomOut}, {"zoomReset", ReaderKey::ZoomReset},
});

} // namespace

std::optional<ReaderKey> readerKeyOf(std::string_view name)
{
    const auto key = std::ranges::find(kKeys, name, &std::pair<std::string_view, ReaderKey>::first);
    return key == kKeys.end() ? std::nullopt : std::optional(key->second);
}

ReaderPages::ReaderPages(int pageCount, std::vector<PageSize> pageSizes, std::optional<int> page)
    : pageCount_(pageCount), pageSizes_(std::move(pageSizes)), page_(std::clamp(page.value_or(1), 1, std::max(1, pageCount)))
{
}

std::vector<Spread> ReaderPages::spreads() const
{
    return pageSpreads({.pageCount = pageCount_, .pageSizes = pageSizes_, .twoPages = showsTwoPages(), .shifted = shifted_});
}

ReaderPages::Around ReaderPages::around() const
{
    const std::vector<Spread> all = spreads();
    const auto shown = std::ranges::find_if(all, [this](const Spread &spread) { return std::ranges::contains(spread, page_); });
    if (shown == all.end()) return {};
    const auto after = std::next(shown);
    return {
        .before = shown == all.begin() ? Spread() : *std::prev(shown),
        .shown = *shown,
        .after = after == all.end() ? Spread() : *after,
    };
}

double ReaderPages::aspectOf(const Spread &spread) const
{
    return std::accumulate(spread.begin(), spread.end(), 0.0, [this](double sum, int page) { return sum + pageAspect(pageSizes_, page); });
}

StageSize ReaderPages::fitted(const Spread &spread) const
{
    return spread.empty() ? StageSize() : fittedSize(stage_, aspectOf(spread), fit_);
}

SheetPlace ReaderPages::place(const Spread &spread, int side) const
{
    // The spread before shows its right edge and the one after its left, where a swipe goes on.
    const PageView beside{.zoom = view_.zoom, .across = side < 0 ? 1.0 : 0.0, .down = 0};
    return placeSheet(stage_, fitted(spread), side == 0 ? view_ : beside);
}

double ReaderPages::shareOf(const Spread &spread, int page) const
{
    return pageAspect(pageSizes_, page) / aspectOf(spread);
}

SheetRoom ReaderPages::room() const
{
    return sheetRoom(stage_, shownSize(), view_);
}

SheetPlace ReaderPages::placeOf(int page) const
{
    const Spread shown = around().shown;
    SheetPlace sheet = place(shown, 0);
    const double whole = sheet.width;
    for (const int one : shown) {
        sheet.width = whole * shareOf(shown, one);
        if (one == page) break;
        sheet.left += sheet.width;
    }
    return sheet;
}

SheetPlace ReaderPages::placeOf(int page, const PageBox &box) const
{
    const SheetPlace whole = placeOf(page);
    const auto along = [](double from, double length, int share) { return from + length * share / kWholePage; };
    const double left = along(whole.left, whole.width, box.left);
    const double top = along(whole.top, whole.height, box.top);
    return {.left = left, .top = top, .width = along(whole.left, whole.width, box.right) - left, .height = along(whole.top, whole.height, box.bottom) - top};
}

int ReaderPages::pageAt(const StagePoint &at) const
{
    const Spread shown = around().shown;
    const auto page = std::ranges::find_if(shown, [&](int one) {
        const SheetPlace place = placeOf(one);
        return at.x >= place.left && at.x <= place.left + place.width && at.y >= place.top && at.y <= place.top + place.height;
    });
    return page == shown.end() ? 0 : *page;
}

StagePoint ReaderPages::onPage(int page, const StagePoint &at) const
{
    const SheetPlace place = placeOf(page);
    if (place.width <= 0 || place.height <= 0) return {};
    return {.x = (at.x - place.left) / place.width * kWholePage, .y = (at.y - place.top) / place.height * kWholePage};
}

PageBox ReaderPages::sightOf(int page) const
{
    const StagePoint from = onPage(page, {});
    const StagePoint to = onPage(page, {.x = stage_.width, .y = stage_.height});
    const auto within = [](double share) { return static_cast<int>(std::clamp(share, 0.0, kWholePage)); };
    return {.left = within(from.x), .top = within(from.y), .right = within(to.x), .bottom = within(to.y)};
}

void ReaderPages::reveal(int page, const PageBox &box)
{
    const SheetPlace place = placeOf(page, box);
    // The start of a box that is larger than the stage counts.
    const auto toMove = [](double from, double length, double stage) {
        const double room = std::min(kSightMargin, std::max(0.0, (stage - length) / 2));
        if (from < room) return room - from;
        return std::min(0.0, std::max(stage - room - from - length, room - from));
    };
    move({.x = toMove(place.left, place.width, stage_.width), .y = toMove(place.top, place.height, stage_.height)});
}

int ReaderPages::readPage() const
{
    const Spread shown = around().shown;
    if (shown.empty()) return page_;
    return shown.back() == pageCount_ ? pageCount_ : shown.front();
}

void ReaderPages::resize(const StageSize &stage)
{
    stage_ = stage;
    settles_ = false;
}

void ReaderPages::turnTo(const Spread &spread, bool forward, double across, double down)
{
    swipe_ = 0;
    settles_ = true;
    if (spread.empty()) return;
    page_ = spread.front();
    view_ = {.zoom = view_.zoom, .across = across, .down = down};
    forward_ = forward;
    turned_ = true;
}

void ReaderPages::turn(int step)
{
    turnTo(step > 0 ? around().after : around().before, step > 0, 0, 0);
}

void ReaderPages::turnBackTo(double down)
{
    turnTo(around().before, false, 1, down);
}

void ReaderPages::openAt(int page)
{
    const int wanted = std::clamp(page, 1, std::max(1, pageCount_));
    if (wanted == page_) return;
    forward_ = wanted > page_;
    page_ = wanted;
    // Of an enlarged pair the edge of the wanted page comes into view.
    view_ = {.zoom = view_.zoom, .across = around().shown.front() == page_ ? 0.0 : 1.0};
    swipe_ = 0;
    settles_ = false;
}

void ReaderPages::jumpTo(int page)
{
    const Left left{.page = page_, .turned = turned_};
    const Spread shown = around().shown;
    openAt(page);
    if (std::ranges::contains(shown, page_)) return;
    jumps_.push_back(left);
    turned_ = false;
}

void ReaderPages::goBack()
{
    if (jumps_.empty()) return;
    const Left left = jumps_.back();
    jumps_.pop_back();
    openAt(left.page);
    turned_ = turned_ || left.turned;
}

void ReaderPages::turnTo(int page)
{
    const int from = page_;
    openAt(page);
    turned_ = turned_ || page_ != from;
}

void ReaderPages::setLayout(PageLayout layout)
{
    if (layout_ == layout) return;
    layout_ = layout;
    settles_ = false;
}

void ReaderPages::setFit(PageFit fit)
{
    if (fit_ == fit) return;
    fit_ = fit;
    view_ = {};
    settles_ = true;
}

void ReaderPages::shiftPairs()
{
    shifted_ = !shifted_;
    settles_ = false;
}

void ReaderPages::zoomTo(double zoom, const StagePoint &from, const StagePoint &to, const PageView &start)
{
    view_ = zoomSheet(stage_, shownSize(), start, zoom, from, to);
    swipe_ = 0;
    settles_ = false;
}

void ReaderPages::zoomBy(double factor, const StagePoint &at)
{
    zoomTo(view_.zoom * factor, at, at, view_);
}

void ReaderPages::zoomInOrOut(const StagePoint &at)
{
    zoomTo(view_.zoom > 1 ? 1 : kTapZoom, at, at, view_);
    settles_ = true;
}

void ReaderPages::move(const StagePoint &by)
{
    view_ = moveSheet(stage_, shownSize(), view_, by);
    settles_ = false;
}

void ReaderPages::swipeBy(double distance)
{
    const Around spreads = around();
    swipe_ = (distance < 0 ? spreads.after : spreads.before).empty() ? 0 : distance;
    settles_ = false;
}

void ReaderPages::releaseSwipe(double speed)
{
    const double swiped = std::exchange(swipe_, 0);
    settles_ = true;
    const bool turns = std::abs(speed) > kFlickSpeed ? (speed < 0) == (swiped < 0) : std::abs(swiped) > stage_.width * kTurnShare;
    if (swiped == 0 || !turns) return;
    if (swiped < 0) turn(1);
    else turnBackTo(0);
}

void ReaderPages::stepBy(double x, double y)
{
    move({.x = x, .y = y});
    settles_ = true;
}

void ReaderPages::nextColumn(double x, double down)
{
    stepBy(x, 0);
    view_.down = down;
}

void ReaderPages::press(ReaderKey key)
{
    const SheetRoom free = room();
    const auto [width, height] = stage_;
    const auto zoom = [this, middle = StagePoint{.x = width / 2, .y = height / 2}](double factor) {
        zoomBy(factor, middle);
        settles_ = true;
    };
    switch (key) {
    case ReaderKey::Right: return free.right ? stepBy(-width * kArrowStep, 0) : turn(1);
    case ReaderKey::Left: return free.left ? stepBy(width * kArrowStep, 0) : turnBackTo(0);
    case ReaderKey::Down: return free.down ? stepBy(0, -height * kArrowStep) : turn(1);
    case ReaderKey::Up: return free.up ? stepBy(0, height * kArrowStep) : turnBackTo(1);
    case ReaderKey::PageDown:
        if (free.down) return stepBy(0, -height * kPageStep);
        return free.right ? nextColumn(-width * kPageStep, 0) : turn(1);
    case ReaderKey::PageUp:
        if (free.up) return stepBy(0, height * kPageStep);
        return free.left ? nextColumn(width * kPageStep, 1) : turnBackTo(1);
    case ReaderKey::Home: return jumpTo(1);
    case ReaderKey::End: return jumpTo(pageCount_);
    case ReaderKey::ZoomIn: return zoom(kKeyZoom);
    case ReaderKey::ZoomOut: return zoom(1 / kKeyZoom);
    case ReaderKey::ZoomReset:
        view_ = {};
        settles_ = true;
    }
}

} // namespace baander::client
