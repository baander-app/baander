#pragma once

#include "baander/client/library/choices.h"
#include "baander/client/library/reader_view.h"

#include <array>

namespace baander::client {

/** The papers that pages can be shown on, those of an issue and those of a book. */
inline constexpr auto kPapers = std::to_array<Choice<ReaderPaper>>({
    {ReaderPaper::Printed, "printed", "As printed"},
    {ReaderPaper::Warm, "warm", "Warm"},
    {ReaderPaper::Dimmed, "dimmed", "Dimmed"},
    {ReaderPaper::Inverted, "inverted", "Inverted"},
});

} // namespace baander::client
