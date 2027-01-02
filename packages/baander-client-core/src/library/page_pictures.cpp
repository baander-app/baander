#include "baander/client/library/page_pictures.h"

#include "baander/client/api/failure.h"
#include "baander/client/api/fetch.h"
#include "baander/client/base/url.h"

#include <algorithm>
#include <utility>

namespace baander::client {

namespace {

constexpr int kPagesBefore = 2;
constexpr int kPagesAfter = 4;
/** The server draws one page after the other, for all readers together, so more requests would only wait. */
constexpr std::ptrdiff_t kRequestsAtOnce = 2;
/** The pages on each side of those in sight whose small pictures are loaded too. */
constexpr int kNearSight = 12;
constexpr std::ptrdiff_t kSmallAtOnce = 4;
/** A client of HTTP 1 has six connections to a server, and lets what is more than that wait. */
constexpr std::ptrdiff_t kAllAtOnce = 6;
/** The server draws a page when it is first asked for. */
constexpr seconds kPatience{30};
/** How long a page may stay undrawn, on a server that is slow or draws for others first. */
constexpr seconds kDrawnWithin{60};
/** A wait below this is over before anybody has read about it. */
constexpr seconds kNamedAfter{1};

/** The pages to have ready beside the shown ones, the next ones in the direction of reading first. */
std::vector<int> pagesAround(const PagePictures::Shown &shown)
{
    std::vector<int> before;
    std::vector<int> after;
    const int first = shown.pages.front();
    const int last = shown.pages.back();
    for (int page = first - 1; page >= std::max(1, first - kPagesBefore); --page) before.push_back(page);
    for (int page = last + 1; page <= std::min(shown.pageCount, last + kPagesAfter); ++page) after.push_back(page);
    std::vector<int> &next = shown.forward ? after : before;
    const std::vector<int> &others = shown.forward ? before : after;
    next.insert(next.end(), others.begin(), others.end());
    return next;
}

/** The pages of the overview in the order of need: those in sight, those after them and those before them. */
std::vector<int> pagesNear(int first, int last, int pageCount)
{
    std::vector<int> pages;
    for (int page = first; page <= std::min(pageCount, last + kNearSight); ++page) pages.push_back(page);
    for (int page = std::min(pageCount, first - 1); page >= std::max(1, first - kNearSight); --page) pages.push_back(page);
    return pages;
}

/** Why the server gives no picture of a page: the state of the issue, which stands beside the error or in it. */
std::string refusalOf(const ApiAnswer &answer, WallTime now)
{
    if (answer.status != 409) return "failed";
    const std::string reason = answer.json()["reason"].string(failureOf(answer, now).reason);
    return reason.empty() ? "failed" : reason;
}

} // namespace

PagePictures::~PagePictures()
{
    cancel(slots_);
    cancel(small_);
}

void PagePictures::cancel(const Slots &slots)
{
    for (const Slot &slot : slots) {
        if (slot.progress == Progress::Loading) api_.cancel(slot.request);
    }
}

PagePictures::Slots::const_iterator PagePictures::find(const Slots &slots, int page, int width)
{
    return std::ranges::find_if(slots, [page, width](const Slot &slot) { return slot.page == page && slot.width == width; });
}

void PagePictures::show(const Shown &shown)
{
    if (shown.pages.empty()) return;
    const auto comesIntoView = [&](int page) { return std::ranges::contains(shown.pages, page) && !std::ranges::contains(shown_, page); };
    Slots kept;
    const auto take = [&](int page, int width, bool isFirst) {
        const auto known = find(slots_, page, width);
        // A page that failed before it was shown is asked for again when the reader comes to it.
        if (known != slots_.end() && (known->progress != Progress::Failed || std::ranges::contains(shown_, page))) kept.splice(kept.end(), slots_, known);
        else kept.push_back({.page = page, .width = width});
        kept.back().isFirst = isFirst;
        if (comesIntoView(page)) kept.back().namedAt = loop_.now() + kNamedAfter;
    };
    for (const int page : shown.pages) take(page, kUsualPageWidth, true);
    for (const int page : shown.pages) {
        if (std::ranges::contains(shown.large, page) || find(slots_, page, kLargePageWidth) != slots_.end()) take(page, kLargePageWidth, true);
    }
    for (const int page : pagesAround(shown)) take(page, kUsualPageWidth, false);
    const auto isAskedAgain = [&](const Slot &slot) { return slot.progress == Progress::Failed && comesIntoView(slot.page); };
    const bool smallAskedAgain = std::erase_if(small_, isAskedAgain) > 0;
    cancel(slots_);
    slots_ = std::move(kept);
    shown_ = shown.pages;
    load();
    nameWaits();
    if (smallAskedAgain) smallChanged();
}

void PagePictures::overlook(int first, int last, int pageCount)
{
    need(overlooked_, first > 0 ? pagesNear(first, last, pageCount) : std::vector<int>());
}

void PagePictures::showMarked(std::vector<int> pages)
{
    need(marked_, std::move(pages));
}

void PagePictures::need(std::vector<int> &wanted, std::vector<int> pages)
{
    if (wanted == pages) return;
    const std::vector<int> before = std::exchange(wanted, std::move(pages));
    // One that failed out of sight is asked for again when it comes there.
    std::erase_if(small_, [&](const Slot &slot) {
        return slot.progress == Progress::Failed && std::ranges::contains(wanted, slot.page) && !std::ranges::contains(before, slot.page);
    });
    load();
    // A page that has failed and comes into sight again is on its way.
    smallChanged();
}

void PagePictures::retry(const std::vector<int> &pages)
{
    for (Slot &slot : slots_) {
        if (slot.progress != Progress::Failed || !std::ranges::contains(pages, slot.page)) continue;
        slot.progress = Progress::Waiting;
        slot.failure.clear();
        slot.giveUpAt.reset();
        slot.namedAt = loop_.now() + kNamedAfter;
    }
    load();
    nameWaits();
    changed();
}

void PagePictures::nameWaits()
{
    std::optional<MonotonicTime> next;
    for (const Slot &slot : slots_) {
        if (!slot.isFirst || slot.width != kUsualPageWidth || slot.isSettled() || slot.namedAt <= loop_.now()) continue;
        next = std::min(next.value_or(slot.namedAt), slot.namedAt);
    }
    if (next) waitIsLong_.start(std::chrono::ceil<milliseconds>(*next - loop_.now()));
}

void PagePictures::holdBack(Slots &slots)
{
    for (Slot &slot : slots) {
        if (slot.isFirst || slot.isSettled()) continue;
        if (slot.progress == Progress::Loading) api_.cancel(slot.request);
        slot.progress = Progress::Waiting;
        slot.giveUpAt.reset();
    }
}

void PagePictures::arrangeSmall()
{
    Slots kept;
    const auto take = [&](int page, bool isFirst) {
        if (find(kept, page, kSmallPageWidth) != kept.end()) return;
        const auto known = find(small_, page, kSmallPageWidth);
        if (known != small_.end()) kept.splice(kept.end(), small_, known);
        else kept.push_back({.page = page, .width = kSmallPageWidth});
        kept.back().isFirst = isFirst;
    };
    for (const Slot &slot : slots_) {
        if (slot.isFirst && slot.width == kUsualPageWidth && !slot.isSettled()) take(slot.page, true);
    }
    for (const int page : overlooked_) take(page, false);
    for (const int page : marked_) take(page, false);
    cancel(small_);
    std::erase_if(small_, [](const Slot &slot) { return slot.progress != Progress::Ready; });
    kept.splice(kept.end(), small_);
    small_ = std::move(kept);
}

bool PagePictures::ask(Slots &slots, std::ptrdiff_t free, bool onlyFirst, std::optional<MonotonicTime> &next)
{
    for (Slot &slot : slots) {
        if (slot.progress != Progress::Waiting || (onlyFirst && !slot.isFirst)) continue;
        if (slot.askAt > loop_.now()) {
            next = std::min(next.value_or(slot.askAt), slot.askAt);
            continue;
        }
        // The next answer comes here again.
        if (free-- <= 0) return true;
        ask(slot);
    }
    return false;
}

void PagePictures::load()
{
    arrangeSmall();
    const bool isShownMissing = std::ranges::any_of(slots_, [](const Slot &slot) { return slot.isFirst && !slot.isSettled(); });
    if (isShownMissing) {
        holdBack(slots_);
        holdBack(small_);
    }
    const auto loading = [](const Slots &slots) { return std::ranges::count(slots, Progress::Loading, &Slot::progress); };
    std::optional<MonotonicTime> next;
    const bool pageWaits = ask(slots_, kRequestsAtOnce - loading(slots_), isShownMissing, next);
    if (isShownMissing || !pageWaits) ask(small_, std::min(kSmallAtOnce, kAllAtOnce - loading(slots_)) - loading(small_), isShownMissing, next);
    if (next) askAgain_.start(std::chrono::ceil<milliseconds>(*next - loop_.now()));
}

void PagePictures::ask(Slot &slot)
{
    ApiRequest request = getRequest("/api/reading/issues/" + percentEncoded(issueId_) + "/pages/" + std::to_string(slot.page)
                                    + "?width=" + std::to_string(slot.width));
    request.headers = {{"Accept", "image/*"}};
    request.inactivityTimeout = kPatience;
    slot.progress = Progress::Loading;
    if (!slot.giveUpAt) slot.giveUpAt = loop_.now() + kDrawnWithin;
    slot.request = api_.send(std::move(request), scope_.callback([this, page = slot.page, width = slot.width](const ApiAnswer &answer) {
        answered(page, width, answer);
    }));
}

void PagePictures::answered(int page, int width, const ApiAnswer &answer)
{
    Slots &slots = slotsOf(width);
    const auto slot = std::ranges::find_if(slots, [page, width](const Slot &one) { return one.page == page && one.width == width; });
    if (slot == slots.end()) return;
    if (answer.status == 503 && loop_.now() < slot->giveUpAt) {
        slot->progress = Progress::Waiting;
        slot->askAt = loop_.now() + std::max(seconds(1), retryAfterOf(answer.headers, loop_.wallNow()));
        return load();
    }
    if (answer.ok()) {
        slot->progress = Progress::Ready;
        slot->picture = {.bytes = answer.body, .type = std::string(answer.header("Content-Type"))};
    } else {
        slot->progress = Progress::Failed;
        slot->failure = refusalOf(answer, loop_.wallNow());
    }
    load();
    const bool isSmall = width == kSmallPageWidth;
    if (isSmall) smallChanged();
    if (!isSmall || state(page).small) changed();
}

PagePicture PagePictures::state(int page) const
{
    const auto usual = find(slots_, page, kUsualPageWidth);
    const bool isOnItsWay = usual != slots_.end() && !usual->isSettled();
    const bool small = isOnItsWay && picture(page, kSmallPageWidth) != nullptr;
    return {
        .usual = picture(page, kUsualPageWidth) != nullptr,
        .large = picture(page, kLargePageWidth) != nullptr,
        .small = small,
        .waitsLong = isOnItsWay && !small && usual->isFirst && usual->namedAt <= loop_.now(),
        .failure = usual == slots_.end() ? std::string() : usual->failure,
    };
}

bool PagePictures::hasFailedSmall(int page) const
{
    const auto slot = find(small_, page, kSmallPageWidth);
    return slot != small_.end() && slot->progress == Progress::Failed;
}

const PagePictures::Picture *PagePictures::picture(int page, int width) const
{
    const Slots &slots = slotsOf(width);
    const auto slot = find(slots, page, width);
    return slot == slots.end() || slot->progress != Progress::Ready ? nullptr : &slot->picture;
}

} // namespace baander::client
