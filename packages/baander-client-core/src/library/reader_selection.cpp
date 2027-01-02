#include "baander/client/library/reader_selection.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <array>
#include <cmath>
#include <cstddef>

namespace baander::client {

namespace {

constexpr const char *kNoText = "No words on this page can be selected so far.";
constexpr const char *kNotRead = "The words of this page could not be read. Try again.";
/** A finger covers more than a line of small text, so it finds a word within so many points. */
constexpr double kFingerReach = 16;

constexpr auto kKeys = std::to_array<std::pair<std::string_view, WordKey>>({
    {"enter", WordKey::Enter}, {"escape", WordKey::Escape}, {"right", WordKey::Right}, {"left", WordKey::Left},
    {"down", WordKey::Down}, {"up", WordKey::Up}, {"home", WordKey::Home}, {"end", WordKey::End},
});

std::optional<CursorKey> cursorKeyOf(WordKey key)
{
    switch (key) {
    case WordKey::Right: return CursorKey::Right;
    case WordKey::Left: return CursorKey::Left;
    case WordKey::Down: return CursorKey::Down;
    case WordKey::Up: return CursorKey::Up;
    case WordKey::Home: return CursorKey::Home;
    case WordKey::End: return CursorKey::End;
    case WordKey::Enter:
    case WordKey::Escape: return std::nullopt;
    }
    return std::nullopt;
}

const PageWord &wordAtPlace(const PageText &text, int word) { return text.words[static_cast<std::size_t>(word)]; }

Json shareBoxes(const std::vector<PageBox> &boxes)
{
    Json list = Json::array();
    for (const PageBox &box : boxes) list.append(shareBox(box));
    return list;
}

/** Where a handle stands: at the left edge of a box, or at its right one. */
Json edgeOf(const PageBox &box, bool isStart)
{
    const Json shares = shareBox(box);
    const double left = shares["left"].number();
    return Json::object({{"x", isStart ? left : left + shares["width"].number()}, {"top", shares["top"]}, {"height", shares["height"]}});
}

PageBox aroundAll(const std::vector<PageBox> &boxes)
{
    PageBox all = boxes.front();
    for (const PageBox &box : boxes) all = around(all, box);
    return all;
}

std::vector<std::vector<PageBox>> boxesOf(const std::vector<ShownHighlight> &highlights)
{
    std::vector<std::vector<PageBox>> boxes;
    for (const ShownHighlight &highlight : highlights) boxes.push_back(highlight.boxes);
    return boxes;
}

const ShownHighlight *highlightIn(const std::vector<ShownHighlight> &highlights, const StagePoint &at)
{
    const auto index = passageAt(boxesOf(highlights), at);
    return index ? &highlights[*index] : nullptr;
}

/** The colour as a screen reader hears it. */
std::string colorText(const std::string &color)
{
    for (const Json &known : highlightColors().items()) {
        if (known["value"].string() == color) return lowered(known["label"].string());
    }
    return "highlight";
}

} // namespace

std::optional<WordKey> wordKeyOf(std::string_view name)
{
    const auto key = std::ranges::find(kKeys, name, &std::pair<std::string_view, WordKey>::first);
    return key == kKeys.end() ? std::nullopt : std::optional(key->second);
}

ReaderSelection::Text ReaderSelection::textOn(int page) const
{
    if (!hasText_) return Text::Missing;
    switch (words_.state(page)) {
    // They are asked for once the picture of the page is there.
    case PageWords::State::None:
    case PageWords::State::Loading: return Text::Coming;
    case PageWords::State::Failed: return Text::Failed;
    case PageWords::State::Ready: return words_.text(page).words.empty() ? Text::Missing : Text::There;
    }
    return Text::Missing;
}

void ReaderSelection::refuse(Text text, int page)
{
    notice_.say(text == Text::Failed ? kNotRead : kNoText);
    if (text == Text::Failed) words_.retry(page);
}

void ReaderSelection::askAgain()
{
    for (const int page : pages_.around().shown) {
        if (textOn(page) == Text::Missing) words_.retry(page);
    }
}

void ReaderSelection::select(const WordSelection &selection)
{
    selected_ = selection;
    open_.clear();
    refused_.reset();
    cursorAwaited_.clear();
    ++choice_;
}

void ReaderSelection::clear()
{
    selected_.reset();
    open_.clear();
    cursorAwaited_.clear();
    isMoving_ = false;
}

bool ReaderSelection::open(std::string_view which)
{
    const ShownHighlight *const highlight = marks_.highlight(which);
    if (highlight == nullptr) return false;
    // A cursor stays where it is, for the time after the bar.
    if (hasWords()) selected_.reset();
    refused_.reset();
    open_ = highlight->key;
    ++choice_;
    return true;
}

bool ReaderSelection::dragFrom(const StagePoint &at)
{
    const int page = pages_.pageAt(at);
    if (page == 0) return false;
    const Text text = textOn(page);
    if (text == Text::Missing) words_.retry(page);
    if (text != Text::There) return false;
    const auto word = wordAt(words_.text(page), pages_.onPage(page, at));
    if (!word) return false;
    select({.page = page, .anchor = word, .head = *word, .by = SelectedBy::Mouse});
    grip_ = {};
    isMoving_ = true;
    return true;
}

HandsOnWords::Hold ReaderSelection::holdAt(const StagePoint &at)
{
    const int page = pages_.pageAt(at);
    if (page == 0) return Hold::Nothing;
    const Text text = textOn(page);
    if (text == Text::Coming) return Hold::Nothing;
    if (text != Text::There) {
        refuse(text, page);
        if (text == Text::Missing) words_.retry(page);
        return Hold::Refused;
    }
    const auto word = wordNear(words_.text(page), pages_.onPage(page, at), pages_.aspectOf(page));
    if (!word) return Hold::Nothing;
    const SheetPlace place = pages_.placeOf(page, wordAtPlace(words_.text(page), *word).box);
    const double across = std::max({place.left - at.x, 0.0, at.x - place.left - place.width});
    const double down = std::max({place.top - at.y, 0.0, at.y - place.top - place.height});
    if (std::hypot(across, down) > kFingerReach) return Hold::Nothing;
    select({.page = page, .anchor = word, .head = *word, .by = SelectedBy::Finger});
    grip_ = {};
    isMoving_ = true;
    return Hold::Selects;
}

void ReaderSelection::selectTo(const StagePoint &at)
{
    if (!hasWords()) return;
    const int page = selected_->page;
    const StagePoint text{.x = at.x - grip_.x, .y = at.y - grip_.y};
    if (const auto word = wordNear(words_.text(page), pages_.onPage(page, text), pages_.aspectOf(page))) selected_->head = *word;
}

void ReaderSelection::endSelecting()
{
    isMoving_ = false;
}

void ReaderSelection::takeHandle(bool isStart, const StagePoint &at)
{
    if (!hasWords()) return;
    const WordRange range = *rangeOf(*selected_);
    const int word = isStart ? range.first : range.last;
    const SheetPlace place = pages_.placeOf(selected_->page, wordAtPlace(words_.text(selected_->page), word).box);
    WordSelection moved = moveHandle(*selected_, isStart, word);
    moved.by = SelectedBy::Finger;
    select(moved);
    grip_ = {.x = at.x - place.left - (isStart ? 0 : place.width), .y = at.y - place.top - place.height / 2};
    isMoving_ = true;
}

const ShownHighlight *ReaderSelection::highlightAt(const StagePoint &at) const
{
    const int page = pages_.pageAt(at);
    return page == 0 ? nullptr : highlightIn(marks_.highlights(page), pages_.onPage(page, at));
}

bool ReaderSelection::tapAt(const StagePoint &at)
{
    const bool wasOpen = hasWords() || !open_.empty();
    const ShownHighlight *const highlight = highlightAt(at);
    const std::string key = highlight == nullptr ? std::string() : highlight->key;
    clear();
    return key.empty() ? wasOpen : open(key);
}

std::optional<HandsOnWords::ColumnOnPage> ReaderSelection::columnAt(const StagePoint &at) const
{
    const int page = pages_.pageAt(at);
    if (page == 0 || textOn(page) != Text::There) return std::nullopt;
    return columnUnder(words_.text(page), pages_.onPage(page, at)).transform([page](const TextColumn &column) {
        return ColumnOnPage{.page = page, .column = column};
    });
}

bool ReaderSelection::press(WordKey key, bool selects)
{
    if (key == WordKey::Enter) {
        enter();
        return true;
    }
    if (key == WordKey::Escape) {
        const bool isUsed = !open_.empty() || selected_ || !cursorAwaited_.empty();
        cursorAwaited_.clear();
        // The bar goes first, and the cursor that it was opened from stays.
        if (!open_.empty()) open_.clear();
        else if (selected_) selected_ = endSelection(*selected_);
        return isUsed;
    }
    const auto step = cursorKeyOf(key);
    if (!selected_ || !step) return false;
    moveTo(*step, selects);
    return true;
}

void ReaderSelection::enter()
{
    if (!open_.empty() || hasWords()) {
        ++barAsked_;
        return;
    }
    if (!selected_) {
        // The cursor or the refusal follows the answer.
        if (shownTexts().empty()) askAgain();
        return putFirstCursor();
    }
    const WordSelection cursor = *selected_;
    const PageBox box = wordAtPlace(words_.text(cursor.page), cursor.head).box;
    const ShownHighlight *const under = highlightIn(marks_.highlights(cursor.page), {.x = (box.left + box.right) / 2.0, .y = (box.top + box.bottom) / 2.0});
    if (under != nullptr) {
        open(under->key);
    } else {
        select({.page = cursor.page, .anchor = cursor.head, .head = cursor.head, .by = SelectedBy::Keys});
        sayStep(cursor);
    }
    ++barAsked_;
}

std::vector<ShownText> ReaderSelection::shownTexts() const
{
    std::vector<ShownText> shown;
    for (const int page : pages_.around().shown) {
        if (textOn(page) == Text::There) shown.push_back({.page = page, .text = &words_.text(page)});
    }
    return shown;
}

void ReaderSelection::putFirstCursor()
{
    cursorAwaited_.clear();
    const Spread shown = pages_.around().shown;
    // The first page has to answer first, or the cursor would jump back to it.
    for (const int page : shown) {
        const Text text = textOn(page);
        if (text == Text::Coming) {
            cursorAwaited_ = shown;
            return;
        }
        if (text == Text::Failed) return refuse(text, page);
    }
    const std::vector<ShownText> texts = shownTexts();
    if (texts.empty()) return refuse(Text::Missing, shown.empty() ? 0 : shown.front());
    WordSelection cursor = putCursor(texts.front().page, 0);
    for (const ShownText &one : texts) {
        const auto word = firstWordIn(*one.text, pages_.sightOf(one.page));
        if (!word) continue;
        cursor = putCursor(one.page, *word);
        break;
    }
    select(cursor);
    pages_.reveal(cursor.page, wordAtPlace(words_.text(cursor.page), cursor.head).box);
    sayStep(std::nullopt);
}

void ReaderSelection::moveTo(CursorKey key, bool selects)
{
    const WordSelection before = *selected_;
    const WordSelection after = moveCursor(shownTexts(), before, key, selects);
    if (after == before && open_.empty()) return;
    select(after);
    pages_.reveal(after.page, wordAtPlace(words_.text(after.page), after.head).box);
    sayStep(before);
}

void ReaderSelection::sayStep(const std::optional<WordSelection> &before)
{
    const PageText &text = words_.text(selected_->page);
    const auto after = rangeOf(*selected_);
    if (!after) {
        const PageWord &word = wordAtPlace(text, selected_->head);
        const StagePoint middle{.x = (word.box.left + word.box.right) / 2.0, .y = (word.box.top + word.box.bottom) / 2.0};
        const ShownHighlight *const highlight = highlightIn(marks_.highlights(selected_->page), middle);
        return say(highlight == nullptr ? word.text : word.text + ", " + colorText(highlight->color));
    }
    const auto selectedBefore = before ? rangeOf(*before) : std::nullopt;
    if (!selectedBefore) return say(passageText(text, *after) + " selected");
    // What a key adds or gives up lies between the head before and the head now.
    const int from = std::min(before->head, selected_->head);
    const int to = std::max(before->head, selected_->head);
    const bool isMore = after->last - after->first > selectedBefore->last - selectedBefore->first;
    const bool wentForward = selected_->head > before->head;
    if (from == to) return;
    // The word that the head left stays selected when there are more, and the one that it came to when there are fewer.
    const WordRange changedWords{.first = from + (isMore == wentForward ? 1 : 0), .last = to - (isMore == wentForward ? 0 : 1)};
    say(passageText(text, changedWords) + (isMore ? " selected" : " not selected"));
}

void ReaderSelection::follow(const std::string &searched)
{
    const Spread shown = pages_.around().shown;
    // Its places count the words that are held for a shown page.
    if (selected_ && (!std::ranges::contains(shown, selected_->page) || textOn(selected_->page) != Text::There)) {
        selected_.reset();
        isMoving_ = false;
    }
    if (!open_.empty()) {
        const bool isShown = std::ranges::any_of(shown, [this](int page) { return std::ranges::contains(marks_.highlights(page), open_, &ShownHighlight::key); });
        if (!isShown) open_.clear();
    }
    if (searched_ != searched) saidFinds_.clear();
    searched_ = searched;
    std::erase_if(saidFinds_, [&shown](int page) { return !std::ranges::contains(shown, page); });
    sayFinds();
    if (cursorAwaited_.empty()) return;
    if (cursorAwaited_ == shown) putFirstCursor();
    else cursorAwaited_.clear();
}

void ReaderSelection::sayFinds()
{
    if (searched_.empty()) return;
    std::vector<std::string> finds;
    std::vector<int> pages;
    for (const int page : pages_.around().shown) {
        if (saidFinds_.contains(page)) continue;
        // Those of a pair are one sentence.
        if (textOn(page) == Text::Coming) return;
        const auto count = words_.finds(page);
        if (!count && textOn(page) != Text::Failed && hasText_) return;
        // Words that are recognized later can have finds.
        if (textOn(page) != Text::Missing) pages.push_back(page);
        if (count.value_or(0) > 0) finds.push_back(std::to_string(*count) + (*count == 1 ? " find" : " finds") + " on page " + std::to_string(page));
    }
    saidFinds_.insert(pages.begin(), pages.end());
    if (!finds.empty()) say(join(finds, ", "));
}

std::optional<PageBox> ReaderSelection::firstFindOn(int page) const
{
    if (textOn(page) != Text::There) return std::nullopt;
    const std::vector<Find> finds = findsOf(words_.text(page));
    return finds.empty() ? std::nullopt : std::optional(finds.front().boxes.front());
}

Passage ReaderSelection::passageOf(const WordSelection &selection) const
{
    const PageText &text = words_.text(selection.page);
    const WordRange range = *rangeOf(selection);
    return {.page = selection.page, .text = passageText(text, range), .lines = passageLines(text, range)};
}

std::string ReaderSelection::text() const
{
    if (const ShownHighlight *const highlight = open_.empty() ? nullptr : marks_.highlight(open_)) return highlight->text;
    return hasWords() ? passageOf(*selected_).text : std::string();
}

void ReaderSelection::highlight(const std::string &color, const std::string &note, PageMarks::Report report)
{
    if (!hasWords() && !refused_) return report(refused("nothing_selected", "Select some words first."));
    const std::optional<WordSelection> before = hasWords() ? selected_ : std::nullopt;
    const Passage passage = before ? passageOf(*before) : *refused_;
    if (before) selected_ = endSelection(*before);
    refused_.reset();
    isMoving_ = false;
    auto ended = scope_.callback([this, before, passage, color, choice = choice_](bool isMade) {
        if (isMade) {
            say("Highlighted in " + color);
        } else if (choice == choice_) {
            refused_ = passage;
            if (before && std::ranges::contains(pages_.around().shown, before->page)) selected_ = before;
        }
        changed();
    });
    marks_.addHighlight(passage, color, note, false, [ended, report = std::move(report)](std::expected<Json, Failure> outcome) mutable {
        ended(outcome.has_value());
        report(std::move(outcome));
    });
}

Json ReaderSelection::pointAt(const StagePoint &at) const
{
    const int page = pages_.pageAt(at);
    const auto answer = [](const char *over, const char *cursor) { return Json::object({{"over", over}, {"cursor", cursor}}); };
    if (isMoving_) return answer("word", "text");
    if (highlightAt(at) != nullptr) return answer("highlight", "pointer");
    if (page != 0 && textOn(page) == Text::There && wordAt(words_.text(page), pages_.onPage(page, at))) return answer("word", "text");
    return answer(page == 0 ? "none" : "page", pages_.room().any() ? "hand" : "arrow");
}

Json ReaderSelection::state() const
{
    const ShownHighlight *const highlight = open_.empty() ? nullptr : marks_.highlight(open_);
    if (highlight == nullptr && !hasWords()) return {};
    Json state = Json::object({{"moving", isMoving_}, {"handles", false}, {"count", 0}, {"problemText", ""}, {"issueId", marks_.issueId()}});
    std::vector<PageBox> boxes;
    if (highlight != nullptr) {
        boxes = highlight->boxes;
        state.set("kind", "highlight").set("page", marks_.find(open_)["page"]);
        state.set("key", highlight->key).set("markId", highlight->markId).set("color", highlight->color).set("note", highlight->note);
        state.set("noteLabel", highlight->note.empty() ? "Add a note" : "Edit the note").set("removable", true);
    } else {
        const Passage passage = passageOf(*selected_);
        const WordRange range = *rangeOf(*selected_);
        boxes = passage.lines;
        state.set("kind", "words").set("page", passage.page).set("handles", selected_->by == SelectedBy::Finger);
        state.set("count", range.last - range.first + 1).set("problemText", passageProblem(passage.text, passage.lines));
        for (const char *member : {"key", "markId", "color", "note"}) state.set(member, "");
        state.set("noteLabel", "Note").set("removable", false);
    }
    if (boxes.empty()) return {};
    state.set("box", shareBox(aroundAll(boxes)));
    state.set("start", edgeOf(boxes.front(), true));
    state.set("end", edgeOf(boxes.back(), false));
    return state;
}

void ReaderSelection::describePage(Json &page, bool isShown) const
{
    const int number = static_cast<int>(page["page"].integer());
    Json highlights = Json::array();
    for (const ShownHighlight &highlight : marks_.highlights(number)) {
        highlights.append(Json::object({
            {"key", highlight.key},
            {"markId", highlight.markId},
            {"color", highlight.color},
            {"boxes", shareBoxes(highlight.boxes)},
            {"chosen", highlight.key == open_},
            {"label", highlight.label},
        }));
    }
    page.set("highlights", std::move(highlights));
    Json finds = Json::array();
    Json selected = Json::array();
    Json cursor;
    if (isShown && textOn(number) == Text::There) {
        const PageText &text = words_.text(number);
        for (const Find &find : findsOf(text)) finds.append(Json::object({{"key", std::to_string(find.match)}, {"boxes", shareBoxes(find.boxes)}}));
        if (selected_ && selected_->page == number) {
            if (const auto range = rangeOf(*selected_)) selected = shareBoxes(passageLines(text, *range));
            if (selected_->by == SelectedBy::Keys) cursor = shareBox(wordAtPlace(text, selected_->head).box);
        }
    }
    page.set("finds", std::move(finds));
    page.set("selected", std::move(selected));
    page.set("cursor", std::move(cursor));
}

} // namespace baander::client
