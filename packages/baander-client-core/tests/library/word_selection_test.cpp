#include "baander/client/library/word_selection.h"

#include "support/print.h"

#include <doctest/doctest.h>

#include <algorithm>
#include <string>
#include <utility>
#include <vector>

using namespace baander::client;

namespace {

struct SampleLine
{
    std::vector<std::string> words;
    int left = 0;
    int top = 0;
    int block = 0;
    int height = 200;
};

/**
 * Sets each word 900 wide, with a gap of 100 after it. A word that ends in "~" is divided and goes on in the next one, and
 * one that begins with "1:" belongs to the first find.
 */
PageText sample(const std::vector<SampleLine> &lines)
{
    std::vector<PageWord> words;
    for (std::size_t line = 0; line < lines.size(); ++line) {
        int left = lines[line].left;
        for (std::string text : lines[line].words) {
            const bool isFound = text.size() > 2 && text[1] == ':';
            const int match = isFound ? text[0] - '0' : 0;
            if (isFound) text.erase(0, 2);
            const bool continues = text.ends_with('~');
            if (continues) text.pop_back();
            words.push_back({
                .text = text, .box = {.left = left, .top = lines[line].top, .right = left + 900, .bottom = lines[line].top + lines[line].height},
                .line = static_cast<int>(line), .block = lines[line].block, .continues = continues, .match = match,
            });
            left += 1000;
        }
    }
    return pageText(std::move(words));
}

/** Two columns of an upright page: a paragraph and the first line of another one, and one paragraph beside them. */
const PageText kColumns = sample({
    {.words = {"The", "harbour", "library"}, .left = 1000, .top = 1000, .block = 0},
    {.words = {"opens", "again", "after"}, .left = 1000, .top = 1300, .block = 0},
    {.words = {"the", "winter"}, .left = 1000, .top = 1600, .block = 0},
    {.words = {"Ghita", "was", "there"}, .left = 1000, .top = 2200, .block = 1},
    {.words = {"Ove", "cut", "the"}, .left = 5500, .top = 1000, .block = 2},
    {.words = {"ribbon", "at", "noon"}, .left = 5500, .top = 1300, .block = 2},
});
const PageText kNextPage = sample({{.words = {"Next", "page"}, .left = 1000, .top = 1000, .block = 0}});
const int kLast = static_cast<int>(kColumns.words.size()) - 1;
constexpr double kAspect = 210.0 / 297.0;

std::string word(const PageText &text, std::optional<int> index) { return index ? text.words[static_cast<std::size_t>(*index)].text : "none"; }

std::string said(const std::optional<WordRange> &range) { return range ? passageText(kColumns, *range) : "nothing"; }

WordSelection byHand(int anchor, int head, SelectedBy by = SelectedBy::Mouse) { return {.page = 12, .anchor = anchor, .head = head, .by = by}; }

int indexOf(const std::string &text)
{
    return static_cast<int>(std::ranges::find(kColumns.words, text, &PageWord::text) - kColumns.words.begin());
}

WordSelection press(WordSelection at, const std::vector<CursorKey> &keys, bool selects = false)
{
    for (const CursorKey key : keys) at = moveCursor({{.page = 12, .text = &kColumns}, {.page = 13, .text = &kNextPage}}, at, key, selects);
    return at;
}

WordSelection select(const WordSelection &at, const std::vector<CursorKey> &keys) { return press(at, keys, true); }

std::string under(const WordSelection &selection) { return word(selection.page == 12 ? kColumns : kNextPage, selection.head); }

PageBox box(int left, int top, int right, int bottom) { return {.left = left, .top = top, .right = right, .bottom = bottom}; }

} // namespace

TEST_CASE("the word at a point is the one whose box has it, and between two words of a line the nearer one")
{
    CHECK(word(kColumns, wordAt(kColumns, {.x = 2400, .y = 1100})) == "harbour");
    CHECK(word(kColumns, wordAt(kColumns, {.x = 2920, .y = 1100})) == "harbour");
    CHECK(word(kColumns, wordAt(kColumns, {.x = 2980, .y = 1100})) == "library");
}

TEST_CASE("the word at a point is none beside the lines, between them and on a page without words")
{
    CHECK_FALSE(wordAt(kColumns, {.x = 900, .y = 1100}));
    CHECK_FALSE(wordAt(kColumns, {.x = 4500, .y = 1100}));
    CHECK_FALSE(wordAt(kColumns, {.x = 2400, .y = 1250}));
    CHECK_FALSE(wordAt(pageText({}), {.x = 2400, .y = 1100}));
}

TEST_CASE("the word at a point stands in the line whose middle is nearest where the boxes of large lines overlap")
{
    const PageText headline = sample({
        {.words = {"The", "harbour"}, .left = 1000, .top = 1000, .block = 0, .height = 1000},
        {.words = {"reads", "again"}, .left = 1000, .top = 1600, .block = 0, .height = 1000},
    });
    CHECK(word(headline, wordAt(headline, {.x = 1400, .y = 1750})) == "The");
    CHECK(word(headline, wordAt(headline, {.x = 1400, .y = 1850})) == "reads");
    CHECK(word(headline, wordNear(headline, {.x = 1400, .y = 1750}, kAspect)) == "The");
    CHECK(word(headline, wordNear(headline, {.x = 1400, .y = 1850}, kAspect)) == "reads");
}

TEST_CASE("the word nearest to a hand that moves stands in the nearest line, also when the hand is beside the text or between two lines")
{
    CHECK(word(kColumns, wordNear(kColumns, {.x = 100, .y = 1400}, kAspect)) == "opens");
    CHECK(word(kColumns, wordNear(kColumns, {.x = 9900, .y = 1400}, kAspect)) == "noon");
    CHECK(word(kColumns, wordNear(kColumns, {.x = 1200, .y = 1280}, kAspect)) == "opens");
    CHECK(word(kColumns, wordNear(kColumns, {.x = 1200, .y = 9000}, kAspect)) == "Ghita");
}

TEST_CASE("the word nearest to a hand that moves counts the width and the height of the page alike")
{
    // 650 of the width of an upright page are shorter than 500 of its height.
    const PageText text = sample({
        {.words = {"left"}, .left = 1000, .top = 1000, .block = 0},
        {.words = {"below"}, .left = 2550, .top = 1700, .block = 1},
    });
    CHECK(word(text, wordNear(text, {.x = 2550, .y = 1200}, kAspect)) == "left");
    CHECK(word(text, wordNear(text, {.x = 2550, .y = 1200}, 1)) == "below");
}

TEST_CASE("the word nearest to a hand that moves is none on a page without words")
{
    CHECK_FALSE(wordNear(pageText({}), {.x = 100, .y = 100}, kAspect));
}

TEST_CASE("selecting with a hand takes the words from the first to the last, forwards and backwards")
{
    CHECK(said(rangeOf(byHand(indexOf("harbour"), indexOf("opens")))) == "harbour library opens");
    CHECK(said(rangeOf(byHand(indexOf("opens"), indexOf("harbour")))) == "harbour library opens");
    CHECK(said(rangeOf(byHand(indexOf("library"), indexOf("library")))) == "library");
}

TEST_CASE("selecting with a hand goes on through the columns in reading order")
{
    CHECK(said(rangeOf(byHand(indexOf("there"), indexOf("cut")))) == "there\nOve cut");
}

TEST_CASE("selecting with a hand moves either end with its handle, and an end that passes the other one becomes that end")
{
    const auto moved = [](const WordSelection &selection, bool isStart, int to) { return *rangeOf(moveHandle(selection, isStart, to)); };
    const WordSelection selection = byHand(2, 5, SelectedBy::Finger);
    CHECK(moved(selection, false, 7) == WordRange{.first = 2, .last = 7});
    CHECK(moved(selection, true, 0) == WordRange{.first = 0, .last = 5});
    CHECK(moved(selection, true, 8) == WordRange{.first = 5, .last = 8});
    CHECK(moved(selection, false, 1) == WordRange{.first = 1, .last = 2});
    CHECK(moved(byHand(5, 2, SelectedBy::Finger), false, 7) == WordRange{.first = 2, .last = 7});
}

TEST_CASE("the text of a passage closes lines, begins a new line for each paragraph, and has none after the last word")
{
    CHECK(passageText(kColumns, {.first = 5, .last = 10}) == "after the winter\nGhita was there");
}

TEST_CASE("the text of a passage has divided words whole, and numbers and names with the hyphen that they keep")
{
    const PageText divided = sample({
        {.words = {"about", "klima~"}, .left = 1000, .top = 1000, .block = 0},
        {.words = {"forandring", "in", "2025-~"}, .left = 1000, .top = 1300, .block = 0},
        {.words = {"2026", "on", "nord-", "og"}, .left = 1000, .top = 1600, .block = 0},
    });
    CHECK(passageText(divided, {.first = 0, .last = 8}) == "about klimaforandring in 2025-2026 on nord- og");
    CHECK(passageText(divided, {.first = 0, .last = 1}) == "about klima");
}

TEST_CASE("the boxes of a passage are one for each line, around the chosen words alone")
{
    CHECK(passageLines(kColumns, {.first = 1, .last = 7})
          == std::vector{box(2000, 1000, 3900, 1200), box(1000, 1300, 3900, 1500), box(1000, 1600, 2900, 1800)});
}

TEST_CASE("the limits of a highlight are 4,000 characters, spaces included, and 200 lines")
{
    const auto problem = [](int words, int letters) {
        std::string text;
        for (int i = 0; i < letters; ++i) text += "ø";
        std::vector<PageWord> list;
        for (int i = 0; i < words; ++i) list.push_back({.text = text, .box = box(0, i, 100, i + 1), .line = i, .block = 0});
        const PageText page = pageText(std::move(list));
        const WordRange all{.first = 0, .last = words - 1};
        return passageProblem(passageText(page, all), passageLines(page, all));
    };
    CHECK(problem(40, 99).empty());
    CHECK(problem(41, 99) == "A highlight has at most 4,000 characters. Select less.");
    CHECK(problem(200, 1).empty());
    CHECK(problem(201, 1) == "A highlight has at most 200 lines. Select less.");
}

TEST_CASE("the word cursor begins at the first word in sight, in reading order")
{
    CHECK(word(kColumns, firstWordIn(kColumns, box(0, 0, 10'000, 10'000))) == "The");
    CHECK(word(kColumns, firstWordIn(kColumns, box(0, 1350, 10'000, 10'000))) == "opens");
    CHECK(word(kColumns, firstWordIn(kColumns, box(5000, 0, 10'000, 10'000))) == "Ove");
    CHECK_FALSE(firstWordIn(kColumns, box(0, 5000, 10'000, 10'000)));
}

TEST_CASE("the word cursor goes from word to word through the lines, and to both ends of a line")
{
    CHECK(under(press(putCursor(12, 2), {CursorKey::Right})) == "opens");
    CHECK(under(press(putCursor(12, 3), {CursorKey::Left})) == "library");
    CHECK(under(press(putCursor(12, 4), {CursorKey::Home})) == "opens");
    CHECK(under(press(putCursor(12, 4), {CursorKey::End})) == "after");
}

TEST_CASE("the word cursor goes up and down to the nearest word of the line before and after in reading order")
{
    CHECK(under(press(putCursor(12, 1), {CursorKey::Down})) == "again");
    CHECK(under(press(putCursor(12, 5), {CursorKey::Down})) == "winter");
    CHECK(under(press(putCursor(12, 4), {CursorKey::Up})) == "harbour");
    // The line after the last one of a column is the first one of the next column.
    CHECK(under(press(putCursor(12, 10), {CursorKey::Down})) == "Ove");
}

TEST_CASE("the word cursor goes on to the other shown page, and stays at the ends of both")
{
    CHECK(press(putCursor(12, kLast), {CursorKey::Right}) == putCursor(13, 0));
    CHECK(press(putCursor(12, kLast), {CursorKey::Down}) == putCursor(13, 0));
    CHECK(press(putCursor(13, 0), {CursorKey::Left}) == putCursor(12, kLast));
    CHECK(press(putCursor(12, 0), {CursorKey::Left, CursorKey::Up}) == putCursor(12, 0));
    CHECK(press(putCursor(13, 1), {CursorKey::Right, CursorKey::Down}) == putCursor(13, 1));
}

TEST_CASE("the word cursor selects from the word that it stood on, forwards and backwards, and never over two pages")
{
    CHECK(said(rangeOf(select(putCursor(12, 1), {CursorKey::Right, CursorKey::Down}))) == "harbour library opens again after");
    CHECK(said(rangeOf(select(putCursor(12, 4), {CursorKey::Left, CursorKey::Left}))) == "library opens again");
    CHECK(select(putCursor(12, kLast), {CursorKey::Right}) == byHand(kLast, kLast, SelectedBy::Keys));
}

TEST_CASE("the word cursor goes on with what a hand selected, and moves away without a selection")
{
    CHECK(said(rangeOf(select(byHand(1, 2), {CursorKey::Right}))) == "harbour library opens");
    CHECK(press(byHand(1, 2), {CursorKey::Right}) == putCursor(12, 3));
}

TEST_CASE("the word cursor stays when its selection ends, and goes after that; a selection of a hand has none")
{
    CHECK(endSelection(select(putCursor(12, 1), {CursorKey::Right})) == putCursor(12, 2));
    CHECK_FALSE(endSelection(putCursor(12, 2)));
    CHECK_FALSE(endSelection(byHand(1, 2)));
}

TEST_CASE("the finds of a search have one box for the words of a phrase in one line, and one for each line that it goes over")
{
    const PageText text = sample({
        {.words = {"On", "1:climate", "1:change", "and"}, .left = 1000, .top = 1000, .block = 0},
        {.words = {"climate", "or", "2:climate"}, .left = 1000, .top = 1300, .block = 0},
        {.words = {"2:change", "again"}, .left = 1000, .top = 1600, .block = 0},
    });
    CHECK(findsOf(text) == std::vector<Find>{
        {.match = 1, .boxes = {box(2000, 1000, 3900, 1200)}},
        {.match = 2, .boxes = {box(3000, 1300, 3900, 1500), box(1000, 1600, 1900, 1800)}},
    });
    CHECK(findsOf(kColumns).empty());
}

TEST_CASE("the highlight at a point is the smallest of those that lie there, whichever came first")
{
    const std::vector large{box(1000, 1000, 3900, 1200), box(1000, 1300, 3900, 1500)};
    const std::vector small{box(2000, 1000, 2900, 1200)};
    CHECK(passageAt({large, small}, {.x = 2400, .y = 1100}) == 1);
    CHECK(passageAt({small, large}, {.x = 2400, .y = 1100}) == 0);
    CHECK(passageAt({large, small}, {.x = 1400, .y = 1100}) == 0);
}

TEST_CASE("the highlight at a point is none between its lines and beside them")
{
    const std::vector large{box(1000, 1000, 3900, 1200), box(1000, 1300, 3900, 1500)};
    CHECK_FALSE(passageAt({large}, {.x = 1400, .y = 1250}));
    CHECK_FALSE(passageAt({large}, {.x = 5000, .y = 1100}));
}
