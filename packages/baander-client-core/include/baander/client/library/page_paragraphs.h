#pragma once

#include "baander/client/library/page_words.h"

#include <string>
#include <vector>

namespace baander::client {

/** Words that stand together, all of them in one find or in none. */
struct TextPiece
{
    std::string text;
    /** The number of the find on the page, 0 for none. */
    int match = 0;

    friend bool operator==(const TextPiece &, const TextPiece &) = default;
};

struct Paragraph
{
    bool isHeadline = false;
    std::vector<TextPiece> pieces;

    friend bool operator==(const Paragraph &, const Paragraph &) = default;
};

/**
 * The paragraphs of a page, without its columns, the breaks of its lines, its running head and its number. Those in plainly
 * larger letters are headlines. What is no line of the text, such as letters that are strewn over the page, stands at the
 * end. `aspect` is the width of the page divided by its height, since the shares of both are not equally long.
 */
std::vector<Paragraph> paragraphsOf(const PageText &text, double aspect);

} // namespace baander::client
