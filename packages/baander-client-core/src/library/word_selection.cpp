#include "baander/client/library/word_selection.h"

#include "baander/client/base/text.h"

#include <algorithm>
#include <cmath>
#include <cstddef>
#include <iterator>
#include <limits>
#include <map>
#include <numeric>
#include <utility>

namespace baander::client {

namespace {

constexpr std::size_t kLongestPassage = 4000;
constexpr std::size_t kMostLines = 200;

const PageWord &wordOf(const PageText &text, int index) { return text.words[static_cast<std::size_t>(index)]; }

bool isBetween(double value, double low, double high) { return value >= low && value <= high; }

/** How far a value is outside of a span. */
double beyond(double value, double low, double high) { return std::max({low - value, 0.0, value - high}); }

bool contains(const PageBox &box, const StagePoint &at)
{
    return isBetween(at.x, box.left, box.right) && isBetween(at.y, box.top, box.bottom);
}

double centerOf(const PageBox &box) { return (box.left + box.right) / 2.0; }
double middleOf(const PageBox &box) { return (box.top + box.bottom) / 2.0; }

PageBox boxAround(const PageText &text, const WordRange &range)
{
    PageBox box = wordOf(text, range.first).box;
    for (int word = range.first + 1; word <= range.last; ++word) box = around(box, wordOf(text, word).box);
    return box;
}

/** The word of a line that is nearest to `x`. Between two words that is the nearer one. */
int wordInLine(const PageText &text, const WordRange &line, double x)
{
    const auto distance = [&](int word) { return beyond(x, wordOf(text, word).box.left, wordOf(text, word).box.right); };
    int nearest = line.first;
    for (int word = line.first + 1; word <= line.last; ++word) {
        if (distance(word) < distance(nearest)) nearest = word;
    }
    return nearest;
}

/** Up and down lead to the line before and after in reading order, to the word nearest to the one that was left. */
std::optional<int> wordFor(CursorKey key, const PageText &text, int head)
{
    const auto row = std::ranges::find_if(text.lines, [head](const TextLine &line) { return line.range.first <= head && head <= line.range.last; });
    if (row == text.lines.end()) return std::nullopt;
    const auto inLine = [&](const TextLine &line) { return wordInLine(text, line.range, centerOf(wordOf(text, head).box)); };
    switch (key) {
    case CursorKey::Right: return head + 1 < static_cast<int>(text.words.size()) ? std::optional(head + 1) : std::nullopt;
    case CursorKey::Left: return head > 0 ? std::optional(head - 1) : std::nullopt;
    case CursorKey::Down: return std::next(row) != text.lines.end() ? std::optional(inLine(*std::next(row))) : std::nullopt;
    case CursorKey::Up: return row != text.lines.begin() ? std::optional(inLine(*std::prev(row))) : std::nullopt;
    case CursorKey::Home: return row->range.first;
    case CursorKey::End: return row->range.last;
    }
    return std::nullopt;
}

} // namespace

std::optional<int> wordAt(const PageText &text, const StagePoint &at)
{
    const TextLine *nearest = nullptr;
    for (const TextLine &line : text.lines) {
        if (!contains(line.box, at)) continue;
        if (nearest == nullptr || std::abs(at.y - middleOf(line.box)) < std::abs(at.y - middleOf(nearest->box))) nearest = &line;
    }
    return nearest == nullptr ? std::nullopt : std::optional(wordInLine(text, nearest->range, at.x));
}

std::optional<int> wordNear(const PageText &text, const StagePoint &at, double aspect)
{
    if (text.lines.empty()) return std::nullopt;
    const TextLine &nearest = *std::ranges::min_element(text.lines, {}, [&](const TextLine &line) {
        const double distance = std::hypot(beyond(at.x, line.box.left, line.box.right) * aspect, beyond(at.y, line.box.top, line.box.bottom));
        return std::pair(distance, std::abs(at.y - middleOf(line.box)));
    });
    return wordInLine(text, nearest.range, at.x);
}

std::optional<int> firstWordIn(const PageText &text, const PageBox &area)
{
    const auto word = std::ranges::find_if(text.words, [&area](const PageWord &one) {
        return contains(area, {.x = centerOf(one.box), .y = middleOf(one.box)});
    });
    return word == text.words.end() ? std::nullopt : std::optional(static_cast<int>(word - text.words.begin()));
}

WordSelection putCursor(int page, int word)
{
    return {.page = page, .anchor = std::nullopt, .head = word, .by = SelectedBy::Keys};
}

std::optional<WordRange> rangeOf(const WordSelection &selection)
{
    return selection.anchor.transform([head = selection.head](int anchor) {
        return WordRange{.first = std::min(anchor, head), .last = std::max(anchor, head)};
    });
}

WordSelection moveHandle(const WordSelection &selection, bool isStart, int word)
{
    const auto range = rangeOf(selection);
    if (!range) return selection;
    WordSelection moved = selection;
    moved.anchor = isStart ? range->last : range->first;
    moved.head = word;
    return moved;
}

WordSelection moveCursor(const std::vector<ShownText> &shown, const WordSelection &selection, CursorKey key, bool selects)
{
    const auto place = std::ranges::find(shown, selection.page, &ShownText::page);
    if (place == shown.end()) return selection;
    const std::optional<int> word = wordFor(key, *place->text, selection.head);
    if (selects) {
        return {.page = selection.page, .anchor = selection.anchor.value_or(selection.head), .head = word.value_or(selection.head), .by = SelectedBy::Keys};
    }
    if (word) return putCursor(selection.page, *word);
    const bool isForward = key == CursorKey::Right || key == CursorKey::Down;
    if (isForward && std::next(place) != shown.end()) return putCursor(std::next(place)->page, 0);
    if (!isForward && place != shown.begin()) {
        const ShownText &before = *std::prev(place);
        return putCursor(before.page, static_cast<int>(before.text->words.size()) - 1);
    }
    return putCursor(selection.page, selection.head);
}

std::optional<WordSelection> endSelection(const WordSelection &selection)
{
    if (!selection.anchor || selection.by != SelectedBy::Keys) return std::nullopt;
    return putCursor(selection.page, selection.head);
}

std::string passageText(const PageText &text, const WordRange &range)
{
    std::string passage;
    for (int index = range.first; index <= range.last; ++index) {
        const PageWord &word = wordOf(text, index);
        passage += word.text;
        if (index == range.last || word.continues) continue;
        passage += wordOf(text, index + 1).block == word.block ? ' ' : '\n';
    }
    return passage;
}

std::vector<PageBox> passageLines(const PageText &text, const WordRange &range)
{
    std::vector<PageBox> boxes;
    for (const TextLine &line : text.lines) {
        if (line.range.last < range.first || line.range.first > range.last) continue;
        boxes.push_back(boxAround(text, {.first = std::max(line.range.first, range.first), .last = std::min(line.range.last, range.last)}));
    }
    return boxes;
}

std::string passageProblem(const std::string &passage, const std::vector<PageBox> &lines)
{
    if (characterCount(passage) > kLongestPassage) return "A highlight has at most 4,000 characters. Select less.";
    if (lines.size() > kMostLines) return "A highlight has at most 200 lines. Select less.";
    return {};
}

std::vector<Find> findsOf(const PageText &text)
{
    std::map<int, WordRange> ranges;
    for (int index = 0; index < static_cast<int>(text.words.size()); ++index) {
        const int match = wordOf(text, index).match;
        if (match != 0) ranges.try_emplace(match, WordRange{.first = index, .last = index}).first->second.last = index;
    }
    std::vector<Find> finds;
    for (const auto &[match, range] : ranges) finds.push_back({.match = match, .boxes = passageLines(text, range)});
    return finds;
}

std::optional<std::size_t> passageAt(const std::vector<std::vector<PageBox>> &passages, const StagePoint &at)
{
    const auto areaOf = [&](std::size_t index) {
        return std::accumulate(passages[index].begin(), passages[index].end(), 0.0, [](double sum, const PageBox &box) {
            return sum + static_cast<double>(box.right - box.left) * (box.bottom - box.top);
        });
    };
    std::optional<std::size_t> smallest;
    for (std::size_t index = 0; index < passages.size(); ++index) {
        if (std::ranges::none_of(passages[index], [&at](const PageBox &box) { return contains(box, at); })) continue;
        if (!smallest || areaOf(index) < areaOf(*smallest)) smallest = index;
    }
    return smallest;
}

} // namespace baander::client
