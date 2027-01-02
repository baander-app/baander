#pragma once

#include "baander/client/library/page_geometry.h"
#include "baander/client/library/page_words.h"

#include <optional>

namespace baander::client {

/** A column of a page, in the units of a PageBox. */
struct TextColumn
{
    int left = 0;
    int right = 0;
    /** The middle of the line under the point. */
    double line = 0;
};

/**
 * The column of text under a point. It is as wide as the paragraph there, together with those above and below it that have
 * the same sides. A paragraph of one short line is narrower than its column, which the next wider one tells then. Nothing
 * where no words stand.
 */
std::optional<TextColumn> columnUnder(const PageText &text, const StagePoint &at);

} // namespace baander::client
