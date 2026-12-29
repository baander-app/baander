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
constexpr std::ptrdiff_t kRequestsAtOnce = 3;
/** The server draws a page when it is first asked for. */
constexpr seconds kPatience{30};
/** How long a page may stay undrawn, on a server that is slow or draws for others first. */
constexpr seconds kDrawnWithin{60};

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
    for (const Slot &slot : slots_) {
        if (slot.progress == Progress::Loading) api_.cancel(slot.request);
    }
}

PagePictures::Slots::const_iterator PagePictures::find(int page, int width) const
{
    return std::ranges::find_if(slots_, [page, width](const Slot &slot) { return slot.page == page && slot.width == width; });
}

void PagePictures::take(Slots &to, int page, int width)
{
    const auto known = find(page, width);
    // A page that failed before it was shown is asked for again when the reader comes to it.
    if (known != slots_.end() && (known->progress != Progress::Failed || std::ranges::contains(shown_, page))) return to.splice(to.end(), slots_, known);
    to.push_back({.page = page, .width = width});
}

void PagePictures::show(const Shown &shown)
{
    if (shown.pages.empty()) return;
    Slots kept;
    for (const int page : shown.pages) take(kept, page, kUsualPageWidth);
    for (const int page : shown.pages) {
        if (shown.large || find(page, kLargePageWidth) != slots_.end()) take(kept, page, kLargePageWidth);
    }
    for (const int page : pagesAround(shown)) take(kept, page, kUsualPageWidth);
    for (const Slot &slot : slots_) {
        if (slot.progress == Progress::Loading) api_.cancel(slot.request);
    }
    slots_ = std::move(kept);
    shown_ = shown.pages;
    load();
}

void PagePictures::retry(int page)
{
    for (Slot &slot : slots_) {
        if (slot.page != page || slot.progress != Progress::Failed) continue;
        slot.progress = Progress::Waiting;
        slot.failure.clear();
        slot.giveUpAt.reset();
    }
    load();
    changed();
}

void PagePictures::load()
{
    auto free = kRequestsAtOnce - std::ranges::count(slots_, Progress::Loading, &Slot::progress);
    std::optional<MonotonicTime> next;
    for (Slot &slot : slots_) {
        if (free <= 0) break;
        if (slot.progress != Progress::Waiting) continue;
        if (slot.askAt > loop_.now()) {
            next = std::min(next.value_or(slot.askAt), slot.askAt);
            continue;
        }
        ask(slot);
        --free;
    }
    // With no request free the next answer comes here again.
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
    const auto slot = std::ranges::find_if(slots_, [page, width](const Slot &one) { return one.page == page && one.width == width; });
    if (slot == slots_.end()) return;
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
    changed();
}

PagePicture PagePictures::state(int page) const
{
    const auto usual = find(page, kUsualPageWidth);
    return {
        .usual = picture(page, kUsualPageWidth) != nullptr,
        .large = picture(page, kLargePageWidth) != nullptr,
        .failure = usual == slots_.end() ? std::string() : usual->failure,
    };
}

const PagePictures::Picture *PagePictures::picture(int page, int width) const
{
    const auto slot = find(page, width);
    return slot == slots_.end() || slot->progress != Progress::Ready ? nullptr : &slot->picture;
}

} // namespace baander::client
