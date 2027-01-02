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
/** A tap this near to the left or right edge means that side: a share of the width that one page has, and the least in points. */
constexpr double kEdgeShare = 0.125;
constexpr double kLeastEdge = 48;
/** The room around what is brought into sight, which the bars of the reader do not cover. */
constexpr double kSightMargin = 64;
/** A slow swipe turns after this share of the width. */
constexpr double kTurnShare = 0.2;
/** A faster swipe turns at once, in points per millisecond. */
constexpr double kFlickSpeed = 0.3;
/** The share of the stage's width that a fitted column has. */
constexpr double kColumnShare = 0.92;
/** A column that grows by less than this is fitted for nothing. */
constexpr double kWorthFitting = 1.15;
/** The lines of a find that are lower than this cannot be read. */
constexpr double kLeastLine = 9;
/** After so many turns nobody wants to go back to where a jump began. */
constexpr int kForgetsJumpsAfter = 5;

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

const PageStrip &ReaderPages::strip() const
{
    const double width = std::min(stage_.width, kWidestStripPage) * view_.zoom;
    if (strip_.tops.empty() || strip_.width != width) strip_ = pageStrip(pageSizes_, pageCount_, stage_.width, view_.zoom);
    return strip_;
}

StagePoint ReaderPages::scrollRoom() const
{
    return {.x = std::max(0.0, strip().width - stage_.width), .y = std::max(0.0, strip().height - stage_.height)};
}

StagePoint ReaderPages::withinRoom(const StagePoint &at) const
{
    const StagePoint room = scrollRoom();
    return {.x = std::clamp(at.x, 0.0, room.x), .y = std::clamp(at.y, 0.0, room.y)};
}

bool ReaderPages::isAtEnd() const
{
    if (!isScrolled()) return std::ranges::contains(around().shown, pageCount_);
    // Not every toolkit stops between two points.
    return stage_.height > 0 && scroll_.top >= scrollRoom().y - 1;
}

ReaderPages::Around ReaderPages::aroundInStrip() const
{
    if (stage_.height <= 0) return {.before = {}, .shown = {page_}, .after = {}};
    const int first = strip().pageAt(scroll_.top + kStripGap);
    const int last = strip().pageAt(scroll_.top + stage_.height);
    Spread shown;
    for (const int page : {page_ - 1, page_, page_ + 1}) {
        if (page == page_ || (page >= first && page <= last)) shown.push_back(page);
    }
    return {
        .before = scroll_.top > 0 ? Spread{std::max(1, page_ - 1)} : Spread(),
        .shown = std::move(shown),
        .after = isAtEnd() ? Spread() : Spread{std::min(pageCount_, page_ + 1)},
    };
}

ReaderPages::Around ReaderPages::around() const
{
    if (isScrolled()) return aroundInStrip();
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
    if (isScrolled()) {
        const double top = strip().tops[static_cast<std::size_t>(spread.front() - 1)];
        return {.left = std::max(0.0, (stage_.width - strip().width) / 2), .top = top, .width = strip().width, .height = strip().heightOf(spread.front())};
    }
    // The spread before shows its end and the one after its start, where a swipe goes on.
    const PageView beside{.zoom = view_.zoom, .across = across(side < 0 ? Edge::End : Edge::Start), .down = 0};
    return placeSheet(stage_, fitted(spread), side == 0 ? view_ : beside);
}

double ReaderPages::offsetOf(int side) const
{
    return isScrolled() ? 0 : (rightToLeft_ ? -side : side) * (stage_.width + kSheetGap) + swipe_;
}

double ReaderPages::shareOf(const Spread &spread, int page) const
{
    return pageAspect(pageSizes_, page) / aspectOf(spread);
}

double ReaderPages::leftOf(const Spread &spread, int page) const
{
    return std::accumulate(spread.begin(), spread.end(), 0.0, [&](double sum, int one) {
        return (rightToLeft_ ? one > page : one < page) ? sum + shareOf(spread, one) : sum;
    });
}

double ReaderPages::widthOf(int page) const
{
    const auto index = static_cast<std::size_t>(page - 1);
    return index < pageSizes_.size() ? pageSizes_[index].width : 0;
}

SheetRoom ReaderPages::room() const
{
    if (isScrolled()) {
        const StagePoint room = scrollRoom();
        return {.left = scroll_.left > 0, .right = scroll_.left < room.x, .up = scroll_.top > 0, .down = scroll_.top < room.y};
    }
    return sheetRoom(stage_, shownSize(), view_);
}

SheetPlace ReaderPages::placeOf(int page) const
{
    if (isScrolled()) {
        SheetPlace onStage = place({page}, 0);
        onStage.left -= scroll_.left;
        onStage.top -= scroll_.top;
        return onStage;
    }
    const Spread shown = around().shown;
    const SheetPlace sheet = place(shown, 0);
    return {
        .left = sheet.left + sheet.width * leftOf(shown, page), .top = sheet.top, .width = sheet.width * shareOf(shown, page), .height = sheet.height,
    };
}

SheetPlace ReaderPages::placeOf(int page, const PageBox &box) const
{
    const SheetPlace whole = placeOf(page);
    const auto along = [](double from, double length, int share) { return from + length * share / kWholePage; };
    const double left = along(whole.left, whole.width, box.left);
    const double top = along(whole.top, whole.height, box.top);
    return {.left = left, .top = top, .width = along(whole.left, whole.width, box.right) - left, .height = along(whole.top, whole.height, box.bottom) - top};
}

int ReaderPages::zoomPercent() const
{
    return static_cast<int>(std::lround(view_.zoom * 100));
}

std::optional<ReaderKey> ReaderPages::edgeAt(const StagePoint &at) const
{
    if (isScrolled()) return std::nullopt;
    const double edge = std::max(kLeastEdge, stage_.width / (showsTwoPages() ? 2 : 1) * kEdgeShare);
    if (at.x > stage_.width - edge) return ReaderKey::Right;
    return at.x < edge ? std::optional(ReaderKey::Left) : std::nullopt;
}

bool ReaderPages::turnAtEdge(const StagePoint &at)
{
    const auto edge = edgeAt(at);
    if (!edge) return false;
    const int step = (*edge == ReaderKey::Right) != rightToLeft_ ? 1 : -1;
    const Around spreads = around();
    if ((step > 0 ? spreads.after : spreads.before).empty()) return false;
    turn(step);
    return true;
}

std::optional<ReaderKey> ReaderPages::edgeKeyAt(const StagePoint &at) const
{
    const auto edge = edgeAt(at);
    if (!edge) return std::nullopt;
    const bool atRight = *edge == ReaderKey::Right;
    const SheetRoom free = room();
    const Around spreads = around();
    const bool follows = !(atRight != rightToLeft_ ? spreads.after : spreads.before).empty();
    return follows || (atRight ? free.right : free.left) ? edge : std::nullopt;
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

void ReaderPages::showFind(int page, const PageBox &find, const TextColumn &column)
{
    const double lineOnWholePage = placeOf(page).height / view_.zoom * column.lineHeight / kWholePage;
    if (lineOnWholePage >= kLeastLine) return reveal(page, find);
    if (view_.zoom > 1) endZoom();
    const SheetPlace place = placeOf(page, find);
    fitColumn(page, column, {.x = place.left + place.width / 2, .y = place.top + place.height / 2});
}

int ReaderPages::readPage() const
{
    if (isAtEnd()) return pageCount_;
    // A last page whose end was not in sight would call the issue read.
    if (isScrolled()) return std::clamp(page_, 1, std::max(1, pageCount_ - 1));
    const Spread shown = around().shown;
    return shown.empty() ? page_ : shown.front();
}

void ReaderPages::resize(const StageSize &stage)
{
    settles_ = false;
    if (!isScrolled() || stage == stage_) {
        stage_ = stage;
        return;
    }
    const bool isFirst = stage_.width <= 0;
    const PageStrip before = strip();
    stage_ = stage;
    if (isFirst) return showInStrip(page_);
    // What stood at the upper edge stays there.
    const int first = before.pageAt(scroll_.top);
    const auto index = static_cast<std::size_t>(first - 1);
    putStage({.x = scroll_.left, .y = strip().tops[index] + (scroll_.top - before.tops[index]) * strip().width / before.width}, page_);
}

void ReaderPages::putStage(const StagePoint &at, std::optional<int> page)
{
    const StagePoint to = withinRoom(at);
    page_ = page.value_or(strip().pageAt(to.y + stage_.height / 2));
    if (to.y != scroll_.top) forward_ = to.y > scroll_.top;
    scroll_.top = to.y;
    scroll_.left = to.x;
    scroll_.countedAt = to.y;
    ++scroll_.orders;
}

void ReaderPages::showInStrip(int page)
{
    putStage({.x = scroll_.left, .y = strip().tops[static_cast<std::size_t>(page - 1)]}, page);
}

void ReaderPages::countTurn()
{
    findRun_.reset();
    if (++turnsSinceJump_ >= kForgetsJumpsAfter) jumps_.clear();
}

void ReaderPages::scrolledTo(const StagePoint &at)
{
    if (!isScrolled() || (std::abs(at.y - scroll_.top) < 1 && std::abs(at.x - scroll_.left) < 1)) return;
    const ScrollPlace before = scroll_;
    putStage(at);
    scroll_.orders = before.orders;
    settles_ = false;
    read();
    if (std::abs(scroll_.top - before.countedAt) >= stage_.height) countTurn();
    else scroll_.countedAt = before.countedAt;
}

void ReaderPages::scrollBy(const StagePoint &by)
{
    const StagePoint to = withinRoom({.x = scroll_.left + by.x, .y = scroll_.top + by.y});
    if (to.x == scroll_.left && to.y == scroll_.top) return;
    scrolledTo(to);
    ++scroll_.orders;
}

void ReaderPages::scrollOn(double share)
{
    scrollBy({.x = 0, .y = share * stage_.height});
    settles_ = true;
}

void ReaderPages::look(PageView view)
{
    if (shownSize().width * view.zoom <= stage_.width) view.across = across(Edge::Start);
    view_ = view;
}

void ReaderPages::turnTo(const Spread &spread, bool forward, Edge edge, double down)
{
    swipe_ = 0;
    settles_ = true;
    if (spread.empty()) return;
    page_ = spread.front();
    view_ = {.zoom = view_.zoom, .across = across(edge), .down = down};
    forward_ = forward;
    cameByTurn_ = true;
    read();
    countTurn();
}

void ReaderPages::read()
{
    turned_ = true;
    isLook_ = false;
    hasRead_ = true;
}

void ReaderPages::turn(int step)
{
    if (isScrolled()) return scrollOn(step > 0 ? kPageStep : -kPageStep);
    turnTo(step > 0 ? around().after : around().before, step > 0, Edge::Start, 0);
}

void ReaderPages::turnBackTo(double down)
{
    turnTo(around().before, false, Edge::End, down);
}

void ReaderPages::openAt(int page)
{
    const int wanted = std::clamp(page, 1, std::max(1, pageCount_));
    if (wanted == page_) return;
    settles_ = false;
    cameByTurn_ = false;
    if (isScrolled()) return showInStrip(wanted);
    forward_ = wanted > page_;
    page_ = wanted;
    // Of an enlarged pair the edge of the wanted page comes into view.
    view_ = {.zoom = view_.zoom, .across = across(around().shown.front() == page_ ? Edge::Start : Edge::End)};
    swipe_ = 0;
}

void ReaderPages::jumpTo(int page)
{
    // The shown page of a strip can have its beginning out of sight.
    if (isScrolled() && page == page_) return showInStrip(page);
    const Left left{.page = page_, .isLook = isLook_, .wasScrolled = isScrolled(), .stage = stage_, .standing = standing()};
    const Spread shown = around().shown;
    openAt(page);
    if (std::ranges::contains(shown, page_)) return;
    jumps_.push_back(left);
    turned_ = false;
    isLook_ = true;
    turnsSinceJump_ = 0;
    findRun_.reset();
}

void ReaderPages::goToFind(int page)
{
    const bool hasWayBack = findRun_.value_or(false) && !jumps_.empty();
    const std::size_t jumps = jumps_.size();
    const bool isInSight = std::ranges::contains(around().shown, page);
    if (hasWayBack) {
        openAt(page);
        // Each find is a look of its own, also those that share one way back.
        turned_ = turned_ && isInSight;
        isLook_ = isLook_ || !isInSight;
    } else if (page != page_) {
        jumpTo(page);
    }
    findRun_ = hasWayBack || jumps_.size() > jumps;
}

void ReaderPages::goBack()
{
    if (jumps_.empty()) return;
    const Left left = jumps_.back();
    jumps_.pop_back();
    openAt(left.page);
    restore(left);
    isLook_ = left.isLook;
    turned_ = !isLook_ && hasRead_;
    turnsSinceJump_ = 0;
    findRun_.reset();
}

void ReaderPages::restore(const Left &left)
{
    if (left.wasScrolled != isScrolled()) return;
    if (!isScrolled()) return look(left.standing.view);
    // The stage can have another width by now.
    const StageSize now = std::exchange(stage_, left.stage);
    view_ = left.standing.view;
    putStage({.x = left.standing.scroll.left, .y = left.standing.scroll.top}, left.page);
    resize(now);
}

void ReaderPages::turnTo(int page)
{
    const int from = page_;
    openAt(page);
    if (page_ != from) read();
}

void ReaderPages::setLayout(PageLayout layout)
{
    if (layout_ == layout) return;
    const bool wasScrolled = isScrolled();
    layout_ = layout;
    settles_ = false;
    if (!wasScrolled && !isScrolled()) return;
    view_ = {};
    if (isScrolled()) showInStrip(page_);
    else look({});
}

void ReaderPages::setFit(PageFit fit)
{
    if (fit_ == fit) return;
    fit_ = fit;
    endZoom();
}

void ReaderPages::endZoom()
{
    if (!isScrolled()) look({});
    else if (view_.zoom > 1) zoomBy(1 / view_.zoom, {.x = stage_.width / 2, .y = stage_.height / 2});
    settles_ = true;
}

void ReaderPages::shiftPairs()
{
    shifted_ = !shifted_;
    settles_ = false;
}

void ReaderPages::setRightToLeft(bool rightToLeft)
{
    if (rightToLeft_ == rightToLeft) return;
    // The pages of a pair change places. Of an enlarged one the page in the middle stays in sight.
    const int page = pageAt({.x = stage_.width / 2, .y = stage_.height / 2});
    const double before = page > 0 ? placeOf(page).left : 0;
    rightToLeft_ = rightToLeft;
    move({.x = page > 0 ? before - placeOf(page).left : 0});
}

void ReaderPages::zoomStrip(double zoom, const StagePoint &from, const StagePoint &to, const Standing &start)
{
    if (stage_.width <= 0) return;
    view_ = start.view;
    const PageStrip before = strip();
    const double left = std::max(0.0, (stage_.width - before.width) / 2) - start.scroll.left;
    view_ = {.zoom = std::clamp(zoom, 1.0, kMostZoom)};
    // The gaps between the pages keep their size, so the place is reckoned from the page that it is on.
    const double height = start.scroll.top + from.y;
    const int page = before.pageAt(height);
    const auto index = static_cast<std::size_t>(page - 1);
    const double down = (height - before.tops[index]) / before.heightOf(page);
    putStage({.x = (from.x - left) * strip().width / before.width - to.x, .y = strip().tops[index] + down * strip().heightOf(page) - to.y});
}

void ReaderPages::zoomTo(double zoom, const StagePoint &from, const StagePoint &to, const Standing &start)
{
    if (isScrolled()) zoomStrip(zoom, from, to, start);
    else look(zoomSheet(stage_, shownSize(), start.view, zoom, from, to));
    swipe_ = 0;
    settles_ = false;
}

void ReaderPages::zoomBy(double factor, const StagePoint &at)
{
    zoomTo(view_.zoom * factor, at, at, standing());
}

void ReaderPages::zoomInOrOut(const StagePoint &at)
{
    zoomTo(view_.zoom > 1 ? 1 : kTapZoom, at, at, standing());
    settles_ = true;
}

void ReaderPages::fitColumn(int page, const TextColumn &column, const StagePoint &at)
{
    const SheetPlace whole = placeOf(page);
    const double width = whole.width * (column.right - column.left) / kWholePage;
    const double zoom = width > 0 ? std::min(kMostZoom, view_.zoom * stage_.width * kColumnShare / width) : 0;
    if (view_.zoom > 1 || zoom < kWorthFitting) return zoomInOrOut(at);
    const StagePoint from{.x = whole.left + whole.width * (column.left + column.right) / 2 / kWholePage, .y = whole.top + whole.height * column.line / kWholePage};
    zoomTo(zoom, from, {.x = stage_.width / 2, .y = stage_.height / 2}, standing());
    settles_ = true;
}

void ReaderPages::move(const StagePoint &by)
{
    if (isScrolled()) {
        const StagePoint to = withinRoom({.x = scroll_.left - by.x, .y = scroll_.top - by.y});
        if (to.x == scroll_.left && to.y == scroll_.top) return;
        putStage(to);
        settles_ = false;
        return;
    }
    look(moveSheet(stage_, shownSize(), view_, by));
    settles_ = false;
}

void ReaderPages::swipeBy(double distance)
{
    const Around spreads = around();
    swipe_ = ((distance < 0) != rightToLeft_ ? spreads.after : spreads.before).empty() ? 0 : distance;
    settles_ = false;
}

void ReaderPages::releaseSwipe(double speed)
{
    const double swiped = std::exchange(swipe_, 0);
    settles_ = true;
    const bool turns = std::abs(speed) > kFlickSpeed ? (speed < 0) == (swiped < 0) : std::abs(swiped) > stage_.width * kTurnShare;
    if (swiped == 0 || !turns) return;
    if ((swiped < 0) != rightToLeft_) turn(1);
    else turnBackTo(0);
}

void ReaderPages::stepBy(double x, double y)
{
    move({.x = x, .y = y});
    settles_ = true;
}

bool ReaderPages::changeColumn(int step)
{
    const bool toRight = (step > 0) != rightToLeft_;
    const SheetRoom free = room();
    if (!(toRight ? free.right : free.left)) return false;
    stepBy(stage_.width * (toRight ? -kPageStep : kPageStep), 0);
    view_.down = step > 0 ? 0 : 1;
    return true;
}

bool ReaderPages::pressInStrip(ReaderKey key)
{
    const SheetRoom free = room();
    switch (key) {
    case ReaderKey::Right:
    case ReaderKey::Left: {
        const bool toRight = key == ReaderKey::Right;
        if (toRight ? free.right : free.left) return false;
        turn(toRight != rightToLeft_ ? 1 : -1);
        return true;
    }
    case ReaderKey::Down: scrollOn(kArrowStep); return true;
    case ReaderKey::Up: scrollOn(-kArrowStep); return true;
    case ReaderKey::PageDown: turn(1); return true;
    case ReaderKey::PageUp: turn(-1); return true;
    case ReaderKey::Home:
    case ReaderKey::End:
    case ReaderKey::ZoomIn:
    case ReaderKey::ZoomOut:
    case ReaderKey::ZoomReset: return false;
    }
    return false;
}

void ReaderPages::press(ReaderKey key)
{
    if (isScrolled() && pressInStrip(key)) return;
    const SheetRoom free = room();
    const auto [width, height] = stage_;
    const auto zoom = [this, middle = StagePoint{.x = width / 2, .y = height / 2}](double factor) {
        zoomBy(factor, middle);
        settles_ = true;
    };
    switch (key) {
    case ReaderKey::Right:
        if (free.right) return stepBy(-width * kArrowStep, 0);
        return rightToLeft_ ? turnBackTo(0) : turn(1);
    case ReaderKey::Left:
        if (free.left) return stepBy(width * kArrowStep, 0);
        return rightToLeft_ ? turn(1) : turnBackTo(0);
    case ReaderKey::Down: return free.down ? stepBy(0, -height * kArrowStep) : turn(1);
    case ReaderKey::Up: return free.up ? stepBy(0, height * kArrowStep) : turnBackTo(1);
    case ReaderKey::PageDown:
        if (free.down) return stepBy(0, -height * kPageStep);
        if (!changeColumn(1)) turn(1);
        return;
    case ReaderKey::PageUp:
        if (free.up) return stepBy(0, height * kPageStep);
        if (!changeColumn(-1)) turnBackTo(1);
        return;
    case ReaderKey::Home: return jumpTo(1);
    case ReaderKey::End: return jumpTo(pageCount_);
    case ReaderKey::ZoomIn: return zoom(kKeyZoom);
    case ReaderKey::ZoomOut: return zoom(1 / kKeyZoom);
    case ReaderKey::ZoomReset: endZoom();
    }
}

} // namespace baander::client
