#pragma once

#include <string>
#include <string_view>

namespace baander::client {

/** Whether an address from an answer is a picture that the server gives only for the member's credentials. */
bool isMemberImage(std::string_view address);

/**
 * The address of a cover, poster or photo in the smallest size of the server that has at least `pixels` in width, or
 * the picture as it is stored when none is large enough. A size that the address names already stays while it is
 * large enough. The address of another picture stays as it is.
 */
std::string sizedImage(std::string_view address, int pixels);

} // namespace baander::client
