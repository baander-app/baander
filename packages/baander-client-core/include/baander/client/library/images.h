#pragma once

#include <string>
#include <string_view>

namespace baander::client {

/** Whether an address from an answer is a picture that the server gives only for the member's credentials. */
bool isMemberImage(std::string_view address);

/**
 * The address of a cover, poster or photo in the smallest size of the server that has at least `pixels` in width. The
 * address itself when none is large enough, for another picture, and when it already names a size.
 */
std::string sizedImage(std::string_view address, int pixels);

} // namespace baander::client
