#include "baander/client/library/page_words.h"

#include "baander/client/api/failure.h"
#include "baander/client/api/fetch.h"
#include "baander/client/api/query.h"
#include "baander/client/base/url.h"

#include <chrono>
#include <utility>

namespace baander::client {

namespace {

/** The server waits up to 20 seconds for the words of a page. */
constexpr seconds kPatience{30};
/** How long a page may stay unread, on a server that is slow or reads for others first. */
constexpr seconds kReadWithin{60};

std::vector<PageWord> readWords(const Json &list)
{
    std::vector<PageWord> words;
    words.reserve(list.size());
    for (const Json &word : list.items()) {
        words.push_back({
            .text = word["text"].string(), .box = pageBoxOf(word["box"]), .line = intOf(word["line"]), .block = intOf(word["block"]),
            .continues = word["continues"].boolean(), .match = intOf(word["match"]),
        });
    }
    return words;
}

} // namespace

PageBox pageBoxOf(const Json &sides)
{
    return {.left = intOf(sides.at(0)), .top = intOf(sides.at(1)), .right = intOf(sides.at(2)), .bottom = intOf(sides.at(3))};
}

Json sidesOf(const PageBox &box)
{
    return Json::array({box.left, box.top, box.right, box.bottom});
}

Json shareBox(const PageBox &box)
{
    return Json::object({
        {"left", box.left / kWholePage},
        {"top", box.top / kWholePage},
        {"width", (box.right - box.left) / kWholePage},
        {"height", (box.bottom - box.top) / kWholePage},
    });
}

PageText pageText(std::vector<PageWord> words)
{
    PageText text{.words = std::move(words), .lines = {}};
    const PageWord *before = nullptr;
    int index = 0;
    for (const PageWord &word : text.words) {
        if (before == nullptr || before->line != word.line) text.lines.push_back({.range = {.first = index, .last = index}, .box = word.box});
        TextLine &line = text.lines.back();
        line.range.last = index++;
        line.box = around(line.box, word.box);
        before = &word;
    }
    return text;
}

PageWords::~PageWords()
{
    for (const auto &[page, slot] : slots_) api_.cancel(slot.request);
}

void PageWords::show(const std::vector<int> &pages, const std::string &searched)
{
    searched_ = searched;
    std::erase_if(slots_, [this, &pages](const auto &entry) {
        if (std::ranges::contains(pages, entry.first)) return false;
        api_.cancel(entry.second.request);
        return true;
    });
    for (const int page : pages) slots_.try_emplace(page);
    load();
}

void PageWords::retry(int page)
{
    const auto slot = slots_.find(page);
    if (slot == slots_.end() || slot->second.request != 0) return;
    const bool isEmpty = slot->second.state == State::Ready && slot->second.text.words.empty();
    if (slot->second.state != State::Failed && !isEmpty) return;
    slot->second = {};
    load();
    changed();
}

void PageWords::load()
{
    std::optional<MonotonicTime> next;
    for (auto &[page, slot] : slots_) {
        const bool isAsking = slot.request != 0 && slot.asked == searched_;
        // The words are there, and nobody looks for others among them.
        const bool isSettled = slot.state == State::Failed || (slot.state == State::Ready && slot.searched == searched_);
        if (isAsking || isSettled) continue;
        if (slot.askAt > loop_.now()) next = std::min(next.value_or(slot.askAt), slot.askAt);
        else ask(page, slot);
    }
    if (next) askAgain_.start(std::chrono::ceil<milliseconds>(*next - loop_.now()));
}

void PageWords::ask(int page, Slot &slot)
{
    api_.cancel(std::exchange(slot.request, 0));
    // The words are the same for every search, so without one there is nothing to ask for.
    if (slot.state == State::Ready && searched_.empty()) {
        slot.searched.clear();
        slot.finds = 0;
        for (PageWord &word : slot.text.words) word.match = 0;
        return;
    }
    const std::string path = "/api/reading/issues/" + percentEncoded(issueId_) + "/pages/" + std::to_string(page) + "/words";
    Json parameters = Json::object();
    if (!searched_.empty()) parameters.set("q", searched_);
    ApiRequest request = getRequest(withQuery(path, parameters));
    request.inactivityTimeout = kPatience;
    slot.asked = searched_;
    if (!slot.giveUpAt) slot.giveUpAt = loop_.now() + kReadWithin;
    slot.request = api_.send(std::move(request), scope_.callback([this, page](const ApiAnswer &answer) { answered(page, answer); }));
}

void PageWords::answered(int page, const ApiAnswer &answer)
{
    const auto found = slots_.find(page);
    if (found == slots_.end()) return;
    Slot &slot = found->second;
    slot.request = 0;
    if (answer.status == 503 && loop_.now() < slot.giveUpAt) {
        slot.askAt = loop_.now() + std::max(seconds(1), retryAfterOf(answer.headers, loop_.wallNow()));
        return load();
    }
    slot.giveUpAt.reset();
    if (answer.ok()) {
        const Json data = answer.json()["data"];
        slot.text = pageText(readWords(data["words"]));
        slot.finds = intOf(data["matches"]);
        slot.state = State::Ready;
        slot.searched = slot.asked;
    } else if (slot.state == State::Ready) {
        // The words stay. What was found among them is not worth a word.
        slot.searched = slot.asked;
        slot.finds = 0;
        for (PageWord &word : slot.text.words) word.match = 0;
    } else {
        slot.state = State::Failed;
    }
    load();
    changed();
}

PageWords::State PageWords::state(int page) const
{
    const auto slot = slots_.find(page);
    return slot == slots_.end() ? State::None : slot->second.state;
}

const PageText &PageWords::text(int page) const
{
    static const PageText none;
    const auto slot = slots_.find(page);
    return slot == slots_.end() ? none : slot->second.text;
}

std::optional<int> PageWords::finds(int page) const
{
    const auto slot = slots_.find(page);
    if (slot == slots_.end() || slot->second.state != State::Ready || slot->second.searched != searched_) return std::nullopt;
    return slot->second.finds;
}

} // namespace baander::client
