#pragma once

#include <string_view>

namespace baander::client {

/**
 * One code per language, for comparing: `en`, `eng` and `en-GB` all give `en`. Two-letter codes, both
 * three-letter forms of ISO 639-2 and any region after a hyphen are read; an unknown code gives nothing.
 */
std::string_view languageOf(std::string_view tag);

} // namespace baander::client
