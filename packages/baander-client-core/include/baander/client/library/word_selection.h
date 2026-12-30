#pragma once

#include "baander/client/library/page_geometry.h"
#include "baander/client/library/page_words.h"

#include <optional>
#include <string>
#include <string_view>
#include <vector>

namespace baander::client {

/** What made a selection. Only keys have a word cursor, and only a finger needs handles to change what it selected. */
enum class SelectedBy { Mouse, Finger, Keys };

struct WordSelection
{
    int page = 0;
    /** The word that the selection began at, or nothing while the word cursor of the keyboard only stands on a word. */
    std::optional<int> anchor{};
    /** Where the selection ends, and where the word cursor stands. */
    int head = 0;
    SelectedBy by = SelectedBy::Keys;

    friend bool operator==(const WordSelection &, const WordSelection &) = default;
};

/**
 * The word at a point in the units of a PageBox, where a press can begin a selection. The gaps between the words of a line
 * belong to it. The boxes of large headlines overlap those of the lines around them, so of several lines the one whose
 * middle is nearest has the point.
 */
std::optional<int> wordAt(const PageText &text, const StagePoint &at);
/**
 * The word nearest to a point, which a selection reaches to while the hand moves anywhere on the page. `aspect` is the
 * width of the page divided by its height, since the shares of both are not equally long.
 */
std::optional<int> wordNear(const PageText &text, const StagePoint &at, double aspect);
/** The first word in reading order whose middle lies in the part of the page that is in sight. */
std::optional<int> firstWordIn(const PageText &text, const PageBox &area);

WordSelection putCursor(int page, int word);
/** What is selected, in reading order, or nothing while there is only a cursor. */
std::optional<WordRange> rangeOf(const WordSelection &selection);
/** Takes one end of a selection to another word. An end that passes the other one becomes that end. */
WordSelection moveHandle(const WordSelection &selection, bool isStart, int word);

enum class CursorKey { Right, Left, Down, Up, Home, End };

struct ShownText
{
    int page = 0;
    const PageText *text = nullptr;
};

/**
 * Moves the word cursor. With `selects` it takes the selection along, which stays on its page; without, nothing is
 * selected any more, and the cursor goes on to the other page that is shown. `shown` has the shown pages with words, in
 * their order.
 */
WordSelection moveCursor(const std::vector<ShownText> &shown, const WordSelection &selection, CursorKey key, bool selects);
/** What Escape leaves: it ends what is selected first, and the word cursor of the keyboard after it. */
std::optional<WordSelection> endSelection(const WordSelection &selection);

/** The words as one reads them: lines are closed, divided words are whole, and paragraphs begin on a new line. */
std::string passageText(const PageText &text, const WordRange &range);
/** A box for each line of a passage, around the words that belong to it. */
std::vector<PageBox> passageLines(const PageText &text, const WordRange &range);
/** Why a passage cannot be highlighted, or an empty text when it can. The server takes no more for one highlight. */
std::string passageProblem(const std::string &passage, const std::vector<PageBox> &lines);

struct Find
{
    /** Counted from 1 over the page. */
    int match = 0;
    /** One for each line that the find stands in. */
    std::vector<PageBox> boxes;

    friend bool operator==(const Find &, const Find &) = default;
};

/** The finds of a search. The words of a phrase that stand in one line have one box. */
std::vector<Find> findsOf(const PageText &text);

/** Which of these passages is at a point. Of several it is the smallest, because the larger one can be pressed beside it. */
std::optional<std::size_t> passageAt(const std::vector<std::vector<PageBox>> &passages, const StagePoint &at);

} // namespace baander::client
