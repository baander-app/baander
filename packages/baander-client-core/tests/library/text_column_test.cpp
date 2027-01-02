#include "baander/client/library/text_column.h"

#include <doctest/doctest.h>

#include <vector>

using namespace baander::client;

namespace {

constexpr int kLine = 150;

struct Paragraph
{
    int left = 0;
    int right = 0;
    int top = 0;
    /** Each line has two words and reaches from side to side. */
    int lines = 1;
    /** Where the last line ends, when that is before `right`. */
    int lastRight = 0;
};

PageText page(const std::vector<Paragraph> &paragraphs)
{
    std::vector<PageWord> words;
    int line = 0;
    int block = 0;
    for (const Paragraph &one : paragraphs) {
        for (int row = 0; row < one.lines; ++row) {
            const int end = row == one.lines - 1 && one.lastRight > 0 ? one.lastRight : one.right;
            const int middle = (one.left + end) / 2;
            const int top = one.top + row * kLine;
            words.push_back({.text = "harbour", .box = {one.left, top, middle - 20, top + 100}, .line = line, .block = block});
            words.push_back({.text = "library", .box = {middle + 20, top, end, top + 100}, .line = line, .block = block});
            ++line;
        }
        ++block;
    }
    return pageText(std::move(words));
}

/** Three columns below a headline over all of them, as the web app tests them too. */
const PageText &columns()
{
    static const PageText text = page({
        {.left = 600, .right = 9200, .top = 500},
        {.left = 600, .right = 3200, .top = 1500, .lines = 10},
        // Indented, with ragged lines.
        {.left = 750, .right = 3100, .top = 3200, .lines = 8, .lastRight = 1500},
        {.left = 3600, .right = 6200, .top = 1500, .lines = 12},
        {.left = 3600, .right = 4600, .top = 3600},
        {.left = 3600, .right = 6200, .top = 3900, .lines = 6},
        {.left = 6600, .right = 9200, .top = 1500, .lines = 20},
    });
    return text;
}

void checkSides(const StagePoint &at, int left, int right)
{
    CAPTURE(at.x);
    CAPTURE(at.y);
    const auto column = columnUnder(columns(), at);
    REQUIRE(column);
    CHECK(column->left == left);
    CHECK(column->right == right);
}

} // namespace

TEST_CASE("a column is as wide as its paragraphs, whichever of them the finger is on")
{
    checkSides({.x = 1000, .y = 1550}, 600, 3200);
    checkSides({.x = 1000, .y = 3250}, 600, 3200);
    checkSides({.x = 4000, .y = 2150}, 3600, 6200);
    checkSides({.x = 9000, .y = 4000}, 6600, 9200);
    CHECK(columnUnder(columns(), {.x = 4000, .y = 2150})->line == doctest::Approx(2150));
}

TEST_CASE("the next wider paragraph tells the column under a heading of one line")
{
    checkSides({.x = 4000, .y = 3650}, 3600, 6200);
}

TEST_CASE("a headline over all columns does not reach into one of them")
{
    checkSides({.x = 1000, .y = 550}, 600, 9200);
    checkSides({.x = 700, .y = 1550}, 600, 3200);
}

TEST_CASE("there is no column beside all words")
{
    CHECK_FALSE(columnUnder(columns(), {.x = 1000, .y = 8000}));
    CHECK_FALSE(columnUnder(PageText(), {.x = 1000, .y = 1550}));
    // A finger beside a line means that one.
    checkSides({.x = 480, .y = 1550}, 600, 3200);
}
