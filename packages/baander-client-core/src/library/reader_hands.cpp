#include "baander/client/library/reader_hands.h"

#include <algorithm>
#include <cmath>
#include <utility>

namespace baander::client {

namespace {

/** A press becomes a drag after this many points. */
constexpr double kDragFrom = 10;
/** Two taps within this time and this distance are a double tap. */
constexpr milliseconds kDoubleTap{300};
constexpr double kDoubleTapReach = 32;
/** A finger that stays this long selects. */
constexpr milliseconds kHold{500};
/** The part of a swipe that its speed is measured over. */
constexpr milliseconds kFlickWindow{80};
/** The exponent of the zoom for each point of the wheel, and the most points that one event counts for: a notch zooms by 28 %. */
constexpr double kWheelZoom = 0.01;
constexpr double kWheelNotch = 25;

double distance(const StagePoint &a, const StagePoint &b)
{
    return std::hypot(a.x - b.x, a.y - b.y);
}

StagePoint middle(const StagePoint &a, const StagePoint &b)
{
    return {.x = (a.x + b.x) / 2, .y = (a.y + b.y) / 2};
}

} // namespace

ReaderHands::ReaderHands(Loop &loop, std::function<ReaderPages &()> pages, std::function<HandsOnWords *()> words, std::function<bool()> isText)
    : loop_(loop)
    , pages_(std::move(pages))
    , words_(std::move(words))
    , isText_(std::move(isText))
    , tapWait_(loop, [this] { tapped(); })
    , holdWait_(loop, [this] { hold(); })
{
}

ReaderHands::Finger *ReaderHands::find(std::int64_t id)
{
    const auto finger = std::ranges::find(fingers_, id, &Finger::id);
    return finger == fingers_.end() ? nullptr : &*finger;
}

void ReaderHands::reset()
{
    fingers_.clear();
    gesture_ = {};
    lastTap_.reset();
    tapWait_.stop();
    holdWait_.stop();
}

void ReaderHands::down(std::int64_t id, const StagePoint &at, bool isMouse)
{
    if (find(id) != nullptr) return;
    fingers_.push_back({.id = id, .at = at});
    if (fingers_.size() == 1) {
        gesture_ = {.kind = Kind::Press, .start = at, .isMouse = isMouse};
        if (!isMouse) holdWait_.start(kHold);
    } else if (fingers_.size() == 2) {
        if (gesture_.kind == Kind::Select) words()->endSelecting();
        if (isText()) {
            gesture_ = {};
            return;
        }
        const StagePoint &first = fingers_[0].at;
        gesture_ = {
            .kind = Kind::Pinch,
            .start = middle(first, at),
            .spread = std::max(1.0, distance(first, at)),
            .begun = pages_().standing(),
        };
    }
}

void ReaderHands::hold()
{
    gesture_.hasRested = true;
    HandsOnWords *const onWords = words();
    if (gesture_.kind != Kind::Press || onWords == nullptr) return;
    switch (onWords->holdAt(gesture_.start)) {
    case HandsOnWords::Hold::Nothing: return;
    case HandsOnWords::Hold::Selects: gesture_ = {.kind = Kind::Select, .start = gesture_.start}; break;
    case HandsOnWords::Hold::Refused: gesture_ = {}; break;
    }
    held();
}

ReaderHands::Gesture ReaderHands::dragged(const Gesture &press, const StagePoint &at)
{
    if (press.isMouse && words() != nullptr && words()->dragFrom(press.start)) return {.kind = Kind::Select, .start = press.start};
    if (!press.isMouse && pages_().isScrolled()) return {};
    const SheetRoom room = pages_().room();
    const bool sideways = std::abs(at.x - press.start.x) > std::abs(at.y - press.start.y);
    if (isText()) return {.kind = sideways && !press.isMouse ? Kind::Swipe : Kind::None, .start = press.start};
    const bool roomAhead = at.x < press.start.x ? room.right : room.left;
    if (!press.isMouse && sideways && !roomAhead) return {.kind = Kind::Swipe, .start = press.start};
    return {.kind = room.any() ? Kind::Move : Kind::None, .start = press.start};
}

void ReaderHands::moved(std::int64_t id, const StagePoint &at, milliseconds time)
{
    Finger *const finger = find(id);
    if (finger == nullptr) return;
    finger->at = at;
    if (gesture_.kind == Kind::Press && distance(gesture_.start, at) > kDragFrom) gesture_ = dragged(gesture_, at);
    follow(at, time);
}

void ReaderHands::follow(const StagePoint &at, milliseconds time)
{
    ReaderPages &pages = pages_();
    switch (gesture_.kind) {
    case Kind::Pinch: {
        const StagePoint &first = fingers_[0].at;
        const StagePoint &second = fingers_[1].at;
        return pages.zoomTo(gesture_.begun.view.zoom * distance(first, second) / gesture_.spread, gesture_.start, middle(first, second), gesture_.begun);
    }
    case Kind::Move:
        if (pages.isScrolled()) pages.scrollBy({.x = gesture_.start.x - at.x, .y = gesture_.start.y - at.y});
        else pages.move({.x = at.x - gesture_.start.x, .y = at.y - gesture_.start.y});
        gesture_.start = at;
        return;
    case Kind::Swipe:
        std::erase_if(gesture_.trail, [time](const Moment &moment) { return time - moment.time >= kFlickWindow; });
        gesture_.trail.push_back({.at = at, .time = time});
        // Text stays where it is until the finger has left it.
        if (!isText()) pages.swipeBy(at.x - gesture_.start.x);
        return;
    case Kind::Select: return words()->selectTo(at);
    case Kind::None:
    case Kind::Press: return;
    }
}

void ReaderHands::remove(std::int64_t id)
{
    holdWait_.stop();
    std::erase_if(fingers_, [id](const Finger &finger) { return finger.id == id; });
    // The finger that stays after a pinch goes on moving the page.
    if (gesture_.kind == Kind::Pinch && !fingers_.empty()) gesture_ = {.kind = Kind::Move, .start = fingers_.front().at};
    else gesture_ = {};
}

void ReaderHands::up(std::int64_t id, const StagePoint &at, milliseconds time)
{
    if (find(id) == nullptr) return;
    const Gesture ended = gesture_;
    remove(id);
    if (ended.kind == Kind::Press) return tap(at, time, ended);
    if (ended.kind == Kind::Select) return words()->endSelecting();
    if (ended.kind != Kind::Swipe) return;
    const Moment &first = ended.trail.front();
    const auto took = static_cast<double>((time - first.time).count());
    pages_().swipeBy(at.x - ended.start.x);
    pages_().releaseSwipe(took > 0 ? (at.x - first.at.x) / took : 0);
}

void ReaderHands::cancelled(std::int64_t id)
{
    if (find(id) == nullptr) return;
    const Kind ended = gesture_.kind;
    remove(id);
    if (ended == Kind::Swipe) pages_().swipeBy(0);
    if (ended == Kind::Select) words()->endSelecting();
}

void ReaderHands::tap(const StagePoint &at, milliseconds time, const Gesture &press)
{
    tapWait_.stop();
    if (isText()) {
        if (press.isMouse || press.hasRested || !pages_().turnAtEdge(at)) tapped();
        return;
    }
    if (words() != nullptr && words()->tapAt(at)) {
        lastTap_.reset();
        return;
    }
    // At once, without the wait for a second tap, so that two of them turn twice.
    if (const auto key = press.isMouse || press.hasRested ? std::nullopt : pages_().edgeKeyAt(at)) {
        lastTap_.reset();
        return pages_().press(*key);
    }
    if (lastTap_ && time - lastTap_->time < kDoubleTap && distance(lastTap_->at, at) < kDoubleTapReach) {
        lastTap_.reset();
        const auto under = words() == nullptr ? std::nullopt : words()->columnAt(at);
        if (under) pages_().fitColumn(under->page, under->column, at);
        else pages_().zoomInOrOut(at);
        return;
    }
    lastTap_ = {.at = at, .time = time};
    if (!press.isMouse) tapWait_.start(kDoubleTap);
}

void ReaderHands::wheel(const StagePoint &at, double right, double down, bool zooms, std::optional<milliseconds> time)
{
    if (isText()) return;
    ReaderPages &pages = pages_();
    if (zooms) return pages.zoomBy(std::exp(-std::clamp(down, -kWheelNotch, kWheelNotch) * kWheelZoom), at);
    if (pages.isScrolled()) return pages.scrollBy({.x = right, .y = down});
    if (pages.room().any()) return pages.move({.x = -right, .y = -down});
    if (const auto step = wheelTurns_.stepOf(right, down, time.value_or(loop_.now().time_since_epoch()), pages.isRightToLeft())) pages.turn(*step);
}

} // namespace baander::client
