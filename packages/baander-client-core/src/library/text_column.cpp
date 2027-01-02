#include "baander/client/library/text_column.h"

#include <algorithm>
#include <cmath>
#include <cstddef>
#include <map>
#include <tuple>

namespace baander::client {

namespace {

/** How far apart the sides of two paragraphs of one column are, in parts of the page: an indent, or ragged lines. */
constexpr int kSameSide = 200;
/** A finger beside a line means that one. */
constexpr int kReach = 150;

bool isSame(int side, int other) { return std::abs(side - other) <= kSameSide; }


/** The line with the point, or the one that is nearest to it within the reach of a finger. */
const TextLine *lineAt(const PageText &text, const StagePoint &at)
{
    const auto beyond = [](double value, int low, int high) { return std::max({low - value, 0.0, value - high}); };
    const auto distance = [&](const TextLine &line) {
        // The boxes of large headlines overlap those of the lines around them, so the middle decides between these.
        return std::tuple(beyond(at.y, line.box.top, line.box.bottom), beyond(at.x, line.box.left, line.box.right),
                          std::abs(at.y - (line.box.top + line.box.bottom) / 2.0));
    };
    const TextLine *nearest = nullptr;
    for (const TextLine &line : text.lines) {
        const auto [above, beside, fromMiddle] = distance(line);
        if (above <= kReach && beside <= kReach && (nearest == nullptr || distance(line) < distance(*nearest))) nearest = &line;
    }
    return nearest;
}

} // namespace

bool isWithin(const PageBox &paragraph, const TextColumn &column)
{
    const bool isInside = paragraph.left >= column.left - kSameSide && paragraph.right <= column.right + kSameSide;
    return isInside && (isSame(paragraph.left, column.left) || isSame(paragraph.right, column.right));
}

std::optional<TextColumn> columnUnder(const PageText &text, const StagePoint &at)
{
    const TextLine *const line = lineAt(text, at);
    if (line == nullptr) return std::nullopt;
    const auto blockOf = [&text](const TextLine &one) { return text.words[static_cast<std::size_t>(one.range.first)].block; };
    const int block = blockOf(*line);
    std::map<int, PageBox> paragraphs;
    for (const PageWord &word : text.words) {
        const auto [paragraph, isNew] = paragraphs.try_emplace(word.block, word.box);
        if (!isNew) paragraph->second = around(paragraph->second, word.box);
    }
    const PageBox own = paragraphs.at(block);
    TextColumn column{.left = own.left, .right = own.right, .line = (line->box.top + line->box.bottom) / 2.0,
                      .lineHeight = static_cast<double>(line->box.bottom - line->box.top)};
    if (std::ranges::count_if(text.lines, [&](const TextLine &one) { return blockOf(one) == block; }) == 1) {
        const PageBox *wider = nullptr;
        for (const auto &[number, box] : paragraphs) {
            if (isSame(box.left, own.left) && box.right > own.right + kSameSide && (wider == nullptr || box.right < wider->right)) wider = &box;
        }
        if (wider != nullptr) {
            column.left = wider->left;
            column.right = wider->right;
        }
    }
    for (const auto &[number, box] : paragraphs) {
        if (!isWithin(box, column)) continue;
        column.left = std::min(column.left, box.left);
        column.right = std::max(column.right, box.right);
    }
    return column;
}

} // namespace baander::client
