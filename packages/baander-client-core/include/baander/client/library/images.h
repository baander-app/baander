#pragma once

#include <string_view>

namespace baander::client {

/** Whether an address from an answer is a picture that the server gives only for the member's credentials. */
bool isMemberImage(std::string_view address);

} // namespace baander::client
