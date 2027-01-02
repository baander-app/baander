#include "baander/client/library/page_paragraphs.h"

#include "baander/client/base/text.h"
#include "baander/client/library/text_column.h"

#include <algorithm>
#include <cmath>
#include <cstddef>
#include <iterator>
#include <optional>
#include <string_view>
#include <utility>

namespace baander::client {

namespace {

/** So much higher than the ordinary lines of a page are those of a headline. */
constexpr double kHeadlineFrom = 1.4;
/** In characters. What is shorter is a number or a sign, and what is longer an introduction or a quotation. */
constexpr std::size_t kShortestHeadline = 3;
constexpr std::size_t kLongestHeadline = 160;
/** How much higher than the lines beside it the first letter of a paragraph is that stands over several of them. */
constexpr double kInitialFrom = 1.7;
/** A line whose height is so many times its width reads up or down the page. */
constexpr double kUprightFrom = 1.5;
/** Up to here and from here on a page has its running head and its number. */
constexpr int kTopMargin = 800;
constexpr int kBottomMargin = 9300;
/** More short lines than this at one end of a page are a list and no running head. */
constexpr std::size_t kMostInMargin = 3;
constexpr std::size_t kLongestInMargin = 40;
/** So many lines can be free between two paragraphs of one column that follow each other. */
constexpr int kLinesBetween = 3;

constexpr std::u32string_view kQuotationMarks = U"\"'“”‘’«»„";
/** Letters that are words of their own in some language. Before a capital or a number they are. */
constexpr std::u32string_view kWordsOfOneLetter = U"aiouyåæøöAIOUYÅÆØÖ";

using Words = std::vector<PageWord>;

struct Line
{
    Words words;
    PageBox box;
    /** Whether it is no line of the text: it reads up or down the page, as the name of a photographer does at its edge, or has one letter. */
    bool isStray = false;
};

/** The lines of one paragraph on the page. */
struct Block
{
    std::vector<Line> lines;
    PageBox box;
};

enum class PageEnd { Top, Bottom };

int heightOf(const PageBox &box) { return box.bottom - box.top; }

std::string textOf(const Words &words)
{
    std::string text;
    for (const PageWord &word : words) text += (text.empty() ? "" : " ") + word.text;
    return text;
}

Words wordsOf(const Block &block)
{
    Words words;
    for (const Line &line : block.lines) words.insert(words.end(), line.words.begin(), line.words.end());
    return words;
}

bool isStray(const Block &block) { return std::ranges::all_of(block.lines, &Line::isStray); }

/** The height of the line that the middle word stands in, so that initials and captions count for no more than they say. */
int usualHeight(const std::vector<Line> &lines)
{
    std::vector<int> heights;
    for (const Line &line : lines) heights.insert(heights.end(), line.words.size(), heightOf(line.box));
    if (heights.empty()) return 0;
    const auto middle = heights.begin() + static_cast<std::ptrdiff_t>(heights.size() / 2);
    std::ranges::nth_element(heights, middle);
    return *middle;
}

std::vector<Line> linesOf(const PageText &text, double aspect)
{
    std::vector<Line> lines;
    for (const TextLine &line : text.lines) {
        Words words(text.words.begin() + line.range.first, text.words.begin() + line.range.last + 1);
        std::size_t letters = 0;
        for (const PageWord &word : words) letters += characterCount(word.text);
        const bool isUpright = heightOf(line.box) > (line.box.right - line.box.left) * aspect * kUprightFrom;
        const bool isLine = letters < 2 ? std::ranges::any_of(codePointsOf(words.front().text), isNumeral) : letters == 2 || !isUpright;
        lines.push_back({.words = std::move(words), .box = line.box, .isStray = !isLine});
    }
    return lines;
}

bool isInitial(const std::string &text)
{
    const std::u32string letters = codePointsOf(text);
    return letters.size() == 1 ? isCapital(letters[0]) : letters.size() == 2 && kQuotationMarks.contains(letters[0]) && isCapital(letters[1]);
}

/** Gives an initial back to its word. A letter that is a word itself keeps its space, where that can be told. */
Words beginWith(const std::string &initial, Words words)
{
    const std::u32string word = codePointsOf(words.front().text);
    const bool isName = !word.empty() && isCapital(word[0]) && (word.size() == 1 || !isCapital(word[1]));
    const bool isApart = kWordsOfOneLetter.contains(codePointsOf(initial).back()) && ((!word.empty() && isNumeral(word[0])) || isName);
    words.front().text = initial + (isApart ? " " : "") + words.front().text;
    return words;
}

/** A file often has the initial of a paragraph as a line of its own, far from the one whose first word it begins. */
std::vector<Line> joinInitials(std::vector<Line> lines, int ordinary, double aspect)
{
    std::vector<bool> isBegun(lines.size());
    std::vector<bool> isJoined(lines.size());
    for (std::size_t at = 0; at < lines.size(); ++at) {
        // A copy, because the word itself can be changed here.
        const PageWord initial = lines[at].words.front();
        const int height = heightOf(initial.box);
        if (!isInitial(initial.text) || height < ordinary * kInitialFrom) continue;
        const auto isSmaller = [height](const PageBox &other) { return heightOf(other) * kInitialFrom <= height; };
        if (lines[at].words.size() > 1) {
            if (!isSmaller(lines[at].words[1].box)) continue;
            lines[at].words = beginWith(initial.text, Words(lines[at].words.begin() + 1, lines[at].words.end()));
            isBegun[at] = true;
            continue;
        }
        const auto above = [&](std::size_t other) { return std::abs(lines[other].box.top - initial.box.top); };
        std::optional<std::size_t> beside;
        for (std::size_t other = 0; other < lines.size(); ++other) {
            const Line &line = lines[other];
            if (line.isStray || isBegun[other] || !isSmaller(line.box)) continue;
            const double apart = (line.box.left - initial.box.right) * aspect;
            if (std::abs(apart - ordinary / 4.0) >= ordinary * 0.75 || above(other) >= ordinary) continue;
            if (!beside || above(other) < above(*beside)) beside = other;
        }
        if (!beside) continue;
        lines[*beside].words = beginWith(initial.text, std::move(lines[*beside].words));
        isBegun[*beside] = true;
        isJoined[at] = true;
    }
    std::vector<Line> kept;
    for (std::size_t at = 0; at < lines.size(); ++at) {
        if (!isJoined[at]) kept.push_back(std::move(lines[at]));
    }
    return kept;
}

std::vector<Block> blocksOf(std::vector<Line> lines)
{
    std::vector<Block> blocks;
    for (Line &line : lines) {
        const bool goesOn = !blocks.empty() && blocks.back().lines.front().words.front().block == line.words.front().block;
        if (!goesOn) blocks.push_back({.lines = {}, .box = line.box});
        blocks.back().box = around(blocks.back().box, line.box);
        blocks.back().lines.push_back(std::move(line));
    }
    return blocks;
}

/** A short line at one end of the page, such as its running head, its number or the caption of a picture there. */
bool isAside(const Block &block, int ordinary, PageEnd end)
{
    const bool isThere = end == PageEnd::Top ? block.box.bottom <= kTopMargin : block.box.top >= kBottomMargin;
    if (!isThere || isStray(block) || block.lines.size() > 1 || heightOf(block.box) >= ordinary * kHeadlineFrom) return false;
    const std::string text = textOf(block.lines.front().words);
    return characterCount(text) <= kLongestInMargin && !text.ends_with('.') && !text.ends_with('!') && !text.ends_with('?');
}

/** Takes the running head, the number of the page and the like at one end of it away: short lines above or below everything else. */
void dropMargin(std::vector<Block> &blocks, int ordinary, PageEnd end)
{
    std::vector<bool> isInMargin(blocks.size());
    bool saysPage = end == PageEnd::Top;
    for (std::size_t at = 0; at < blocks.size(); ++at) {
        const PageBox &box = blocks[at].box;
        if (!isAside(blocks[at], ordinary, end)) continue;
        isInMargin[at] = std::ranges::all_of(blocks, [&](const Block &other) {
            const bool isBeyond = end == PageEnd::Top ? box.bottom + ordinary <= other.box.top : box.top - ordinary >= other.box.bottom;
            return isBeyond || isStray(other) || isAside(other, ordinary, end);
        });
        // The caption of a picture stands at the foot of a page too, and has neither a number nor capitals alone.
        const std::u32string text = codePointsOf(textOf(blocks[at].lines.front().words));
        saysPage = saysPage || (isInMargin[at] && (std::ranges::any_of(text, isNumeral) || std::ranges::none_of(text, isSmall)));
    }
    if (!saysPage || static_cast<std::size_t>(std::ranges::count(isInMargin, true)) > kMostInMargin) return;
    std::vector<Block> kept;
    for (std::size_t at = 0; at < blocks.size(); ++at) {
        if (!isInMargin[at]) kept.push_back(std::move(blocks[at]));
    }
    blocks = std::move(kept);
}

bool areInOneColumn(const PageBox &one, const PageBox &other)
{
    const auto columnOf = [](const PageBox &box) { return TextColumn{.left = box.left, .right = box.right}; };
    return isWithin(one, columnOf(other)) || isWithin(other, columnOf(one));
}

/**
 * Puts the paragraphs that stand close below each other in one column behind each other. A file has its columns in the order
 * of reading, but now and then a part of one comes after all others.
 */
std::vector<Block> inColumns(std::vector<Block> blocks, int ordinary)
{
    using Index = std::optional<std::size_t>;
    /** How far `low` begins below the end of `high`, or nothing where it does not follow it in its column. */
    const auto gapBetween = [&](std::size_t high, std::size_t low) -> std::optional<int> {
        const PageBox &upper = blocks[high].box;
        const PageBox &lower = blocks[low].box;
        const int gap = lower.top - upper.bottom;
        const bool follows = lower.top > upper.top && gap * 2 > -ordinary && gap <= ordinary * kLinesBetween && areInOneColumn(upper, lower);
        return follows ? std::optional(gap) : std::nullopt;
    };
    const auto nearest = [&](const auto &gapTo) {
        Index found;
        for (std::size_t other = 0; other < blocks.size(); ++other) {
            if (const auto gap = gapTo(other); gap && (!found || *gap < *gapTo(*found))) found = other;
        }
        return found;
    };
    std::vector<Index> below;
    std::vector<Index> above;
    for (std::size_t at = 0; at < blocks.size(); ++at) {
        below.push_back(nearest([&](std::size_t other) { return gapBetween(at, other); }));
        above.push_back(nearest([&](std::size_t other) { return gapBetween(other, at); }));
    }
    // Each has to be the nearest of the other.
    const auto neighbour = [](const std::vector<Index> &way, const std::vector<Index> &back, std::size_t at) {
        return way[at] && back[*way[at]] == at ? way[at] : std::nullopt;
    };
    std::vector<bool> isOrdered(blocks.size());
    std::vector<Block> ordered;
    for (std::size_t at = 0; at < blocks.size(); ++at) {
        if (isOrdered[at]) continue;
        std::size_t first = at;
        while (const Index before = neighbour(above, below, first)) first = *before;
        for (Index next = first; next; next = neighbour(below, above, *next)) {
            isOrdered[*next] = true;
            ordered.push_back(std::move(blocks[*next]));
        }
    }
    return ordered;
}

/** Closes the lines and the divided words, and keeps apart what a search has found. */
std::vector<TextPiece> piecesOf(const Words &words)
{
    std::vector<TextPiece> pieces;
    const auto add = [&pieces](const std::string &text, int match) {
        if (!pieces.empty() && pieces.back().match == match) pieces.back().text += text;
        else pieces.push_back({.text = text, .match = match});
    };
    for (std::size_t at = 0; at < words.size(); ++at) {
        add(words[at].text, words[at].match);
        if (at + 1 < words.size() && !words[at].continues) add(" ", words[at].match == words[at + 1].match ? words[at].match : 0);
    }
    return pieces;
}

/** Whether a paragraph goes on in the next column, or behind a picture, without the end of its sentence. */
bool goesOn(const Words &words, const Words &next)
{
    const std::u32string last = codePointsOf(words.back().text);
    const std::u32string first = codePointsOf(next.front().text);
    return !last.empty() && !first.empty() && (last.back() == U',' || isSmall(last.back()) || isCapital(last.back())) && isSmall(first.front());
}

} // namespace

std::vector<Paragraph> paragraphsOf(const PageText &text, double aspect)
{
    std::vector<Line> lines = linesOf(text, aspect);
    std::vector<Line> ofText;
    std::ranges::copy_if(lines, std::back_inserter(ofText), [](const Line &line) { return !line.isStray; });
    const int ordinary = usualHeight(ofText);
    std::vector<Block> blocks = blocksOf(joinInitials(std::move(lines), ordinary, aspect));
    dropMargin(blocks, ordinary, PageEnd::Top);
    dropMargin(blocks, ordinary, PageEnd::Bottom);
    std::vector<Block> stray;
    std::ranges::copy_if(blocks, std::back_inserter(stray), isStray);
    std::erase_if(blocks, isStray);

    std::vector<std::pair<bool, Words>> read;
    for (const Block &block : inColumns(std::move(blocks), ordinary)) {
        Words words = wordsOf(block);
        const std::size_t length = characterCount(textOf(words));
        const bool isHeadline = length >= kShortestHeadline && length <= kLongestHeadline && usualHeight(block.lines) >= ordinary * kHeadlineFrom;
        if (!isHeadline && !read.empty() && !read.back().first && goesOn(read.back().second, words)) {
            read.back().second.insert(read.back().second.end(), words.begin(), words.end());
        } else {
            read.emplace_back(isHeadline, std::move(words));
        }
    }
    Words letters;
    for (const Block &block : stray) {
        Words words = wordsOf(block);
        if (characterCount(textOf(block.lines.front().words)) < 2) letters.insert(letters.end(), words.begin(), words.end());
        else read.emplace_back(false, std::move(words));
    }
    if (!letters.empty()) read.emplace_back(false, std::move(letters));

    std::vector<Paragraph> paragraphs;
    for (const auto &[isHeadline, words] : read) paragraphs.push_back({.isHeadline = isHeadline, .pieces = piecesOf(words)});
    return paragraphs;
}

} // namespace baander::client
