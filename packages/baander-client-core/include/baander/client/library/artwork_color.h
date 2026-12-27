#pragma once

#include <string>
#include <string_view>

namespace baander::client {

/**
 * The most saturated color of a picture, read from its BlurHash, as `#rrggbb`. Empty for a text that is no BlurHash, and
 * for a color that is nearly black, white or grey.
 */
std::string artworkColor(std::string_view blurhash);

} // namespace baander::client
